<?php

declare(strict_types=1);

namespace Porta\DiffPlugin\Widget;

use Porta\DiffPlugin\DiffDocument;
use Porta\DiffPlugin\DiffHighlights;
use Porta\DiffPlugin\DiffLine;
use Porta\DiffPlugin\DiffRowKind;
use Porta\DiffPlugin\Event\DiffContextCycleRequested;
use Porta\DiffPlugin\Event\DiffCopyRequested;
use Porta\DiffPlugin\Event\DiffLayoutToggled;
use Porta\DiffPlugin\Event\DiffOpenRequested;
use Porta\DiffPlugin\Event\DiffSettingsRequested;
use Porta\DiffPlugin\Event\DiffStagingRequested;
use Porta\DiffPlugin\Event\DiffWhitespaceToggleRequested;
use Porta\Editor\Document;
use Porta\Editor\TextMetrics;
use Porta\I18n\Translator;
use Porta\Layout\DiffLayout;
use Porta\Support\AnsiText;
use Porta\Support\IntMath;
use Porta\Ui\ClickZones;
use Porta\Ui\Glyphs;
use Porta\Ui\LtrPane;
use Porta\Ui\Role;
use Porta\Ui\Theme\Styles;
use Porta\Ui\ThemeRefreshable;
use Porta\Ui\Tooltip;
use Porta\Ui\TooltipProvider;
use Porta\Widget\PaneNavigationCallbacks;
use Porta\Widget\Render\FieldBox;
use Porta\Widget\Render\MenuOverlayHost;
use Porta\Widget\Render\MenuOverlayHostTrait;
use Porta\Widget\Render\Rule;
use Porta\Widget\Support\FillsPaneTrait;
use Porta\Widget\Support\InputHook;
use Porta\Widget\Support\OptionTagState;
use Porta\Widget\Support\StylesDefault;
use Psr\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\Tui\Ansi\AnsiUtils;
use Symfony\Component\Tui\Input\Key;
use Symfony\Component\Tui\Render\RenderContext;
use Symfony\Component\Tui\Widget\AbstractWidget;
use Symfony\Component\Tui\Widget\FocusableInterface;
use Symfony\Component\Tui\Widget\FocusableTrait;
use Symfony\Component\Tui\Widget\KeybindingsTrait;
use Symfony\Component\Tui\Widget\VerticallyExpandableInterface;
use Tempest\Highlight\TerminalTheme;

/**
 * A diff pane (the git view's right column, GitHub Desktop's): unified (dual
 * old/new gutters) or side-by-side rendering, cyan hunk headers, ± rows
 * colored over syntax highlighting (deleted lines stay plain red — the
 * pre-image no longer matches the file's highlight state). The title row is
 * a toolbar with clickable display toggles. Scrollable; read-only for history.
 *
 * What it asks of its host travels as the `Diff*` events in
 * {@see \Porta\DiffPlugin\Event} on the dispatcher it is handed: staging a
 * selection, cycling the context, the layout and whitespace toggles, a copy.
 * The host decides what each means — git stages, a read-only host ignores it.
 */
final class DiffViewWidget extends AbstractWidget implements FocusableInterface, LtrPane, MenuOverlayHost, ThemeRefreshable, TooltipProvider, VerticallyExpandableInterface
{
    use FillsPaneTrait;
    use FocusableTrait;
    use InputHook;
    use KeybindingsTrait;
    use MenuOverlayHostTrait;
    use PaneNavigationCallbacks;
    use StylesDefault;

    /** The diff settings control. Checked narrow: East Asian Neutral, no emoji presentation. */
    private const string SETTINGS = '⚙';

    /** The title row's way back to the list beside it. */
    private const string BACK = 'back';

    /** The columns of a hunk row the expand mark answers on: the space before it, it, and the one after. */
    private const int EXPAND_COLUMNS = 2;

    private ?DiffDocument $document = null;
    private ?string $path = null;
    private string $placeholder = 'No changes selected';
    /** @var list<array{kind: DiffRowKind, hunk: int, line?: int, left?: int, right?: int}> unified or split render rows */
    private array $rows = [];
    /** @var array<string, string> highlighted text per "hunk:line" key (context/add lines only) */
    private array $highlighted = [];
    /** Side-by-side rendering instead of unified. */
    private bool $split = false;
    /** Soft wrap: a long line continues on the rows below, and nothing scrolls sideways. */
    private bool $wrap = false;
    /** Screen rows per diff row, for {@see $heightsWidth}; null once the rows or the wrap change. */
    private ?DiffRowHeights $heights = null;
    private int $heightsWidth = -1;
    /** Mirror of the controller's hide-whitespace state, for the toolbar tag. */
    private bool $whitespaceHidden = false;
    /** Clickable toolbar tag spans from the last render. */
    private readonly ClickZones $buttonZones;
    /** Toolbar tag under the pointer ('split'|'whitespace'), or null. Visual only. */
    private ?string $hoveredButton = null;
    private int $scroll = 0;
    /** Screen rows of the top diff row scrolled away, under soft wrap. */
    private int $scrollSegment = 0;
    /** Horizontal scroll offset (display columns into the line texts). */
    private int $hScroll = 0;
    /** Widest line text in the shown document, to clamp the h-scroll. */
    private int $maxLineWidth = 0;
    private int $lastRows = 12;

    /** The toolbar's height in the last render: boxed toggles, their one-row tags, or the title alone. */
    private int $headerRows = 1;

    private bool $readOnly = false;
    /** Cursor row (index into $rows); staging operates at/around it. */
    private int $cursor = 0;
    /** Range-selection anchor row, armed with `v`; null when no range is active. */
    private ?int $anchor = null;
    /**
     * Char-level mouse selection (press seeds, drag extends): display columns
     * into the raw line texts, hScroll-independent. In split mode it binds to
     * the half the press landed in; null side = unified.
     */
    private ?DiffCharSelection $charSel = null;
    /** Last render width, for mapping click columns to split halves. */
    private int $lastWidth = 80;

    private readonly DiffHighlights $highlights;

    /** @var (\Closure(): ?string)|null the name of the list that has given way to this pane, or null while none has */
    private ?\Closure $wayBack = null;

    /** @var (\Closure(): void)|null back to it */
    private ?\Closure $goBack = null;

    public function __construct(
        private readonly Translator $translator,
        ?Styles $styles = null,
        ?TerminalTheme $syntaxTheme = null,
        private readonly ?EventDispatcherInterface $events = null,
    ) {
        $this->initStyles($styles);
        $this->buttonZones = new ClickZones();
        $this->highlights = new DiffHighlights($syntaxTheme);
    }

    /** Reflect the controller's hide-whitespace state on the toolbar tag. */
    public function hideWhitespace(): void
    {
        if (!$this->whitespaceHidden) {
            $this->whitespaceHidden = true;
            $this->invalidate();
        }
    }

    /** Reflect the controller's show-whitespace state on the toolbar tag. */
    public function showWhitespace(): void
    {
        if ($this->whitespaceHidden) {
            $this->whitespaceHidden = false;
            $this->invalidate();
        }
    }

    /** Apply a split preference without firing the persistence hook. */
    public function useSplitView(): void
    {
        if (!$this->split) {
            $this->split = true;
            $this->rebuildRows();
        }
    }

    /** Apply a unified preference without firing the persistence hook. */
    public function useUnifiedView(): void
    {
        if ($this->split) {
            $this->split = false;
            $this->rebuildRows();
        }
    }

    /**
     * The way back to the host's list for a pointer, first on the title row
     * while that has given way to the diff.
     *
     * @param \Closure(): ?string $caption the list's name, or null while it is on screen
     * @param \Closure(): void    $go
     */
    public function onWayBack(\Closure $caption, \Closure $go): void
    {
        $this->wayBack = $caption;
        $this->goBack = $go;
    }

    public function isSplit(): bool
    {
        return $this->split;
    }

    /**
     * Break long lines onto the rows below, as the editor's soft wrap does —
     * the horizontal scroll goes back to the start and stays there.
     */
    public function useSoftWrap(): void
    {
        if (!$this->wrap) {
            $this->wrap = true;
            $this->hScroll = 0;
            $this->heights = null;
            $this->revealCursor();
        }
    }

    /** Back to one row per line, a long one scrolled sideways. */
    public function useHorizontalScroll(): void
    {
        if ($this->wrap) {
            $this->wrap = false;
            $this->heights = null;
            $this->scrollSegment = 0; // every row is one again: nothing of the top one is scrolled away
            $this->revealCursor();
        }
    }

    /** The screen rows each diff row takes at the last width, memoised until the rows, the width or the wrap change. */
    private function heights(): DiffRowHeights
    {
        if (null === $this->heights || $this->heightsWidth !== $this->lastWidth) {
            $this->heights = DiffRowHeights::of($this->document, $this->rows, $this->lastWidth, $this->wrap);
            $this->heightsWidth = $this->lastWidth;
        }

        return $this->heights;
    }

    /**
     * Re-wrapped at a new width: keep the rows scrolled away inside the top
     * row — a wider pane gives it fewer, and the rest would run on into the
     * rows below it, skipping them — then hold the scroll where it still
     * fills the pane, the toolbar being as tall as last time.
     */
    private function settleScroll(int $rows): void
    {
        $heights = $this->heights();
        $this->scrollSegment = \min($this->scrollSegment, \max(0, $heights->height($this->scroll) - 1));
        [$this->scroll, $this->scrollSegment] = $heights->scrolled($this->scroll, $this->scrollSegment, by: 0, visible: $rows - $this->headerRows);
    }

    /** The body rows below the toolbar, from the last render. */
    private function visibleRows(): int
    {
        return \max(1, $this->lastRows - $this->headerRows);
    }

    /**
     * The diff row and its screen row under body row $relRow (widget-relative,
     * toolbar included); past the last row, the last row's first.
     *
     * @return array{int, int}
     */
    private function rowAt(int $relRow): array
    {
        return $this->heights()->at($this->scroll, $this->scrollSegment, \max(0, $relRow - $this->headerRows)) ?? [\count($this->rows) - 1, 0];
    }

    private function toggleLayout(): void
    {
        $this->split = !$this->split;
        $this->rebuildRows();
        $this->events?->dispatch(new DiffLayoutToggled());
    }

    /** Rebuild the render rows for the current mode, keeping cursor/scroll sane. */
    private function rebuildRows(): void
    {
        $this->rows = [];
        if (null !== $this->document) {
            $this->rows = $this->split ? $this->document->splitRows() : $this->document->rows();
        }
        $maxRow = \max(0, \count($this->rows) - 1);
        $this->cursor = \min($this->cursor, $maxRow);
        $this->scroll = \min($this->scroll, $maxRow);
        $this->scrollSegment = 0;
        $this->anchor = null;
        $this->charSel = null;
        $this->heights = null;
        $this->invalidate();
    }

    public function makeReadOnly(): void
    {
        $this->readOnly = true;
    }

    public function makeEditable(): void
    {
        $this->readOnly = false;
    }

    /**
     * Show $document for $path (null document = the placeholder message). A
     * reload of the SAME path (after staging part of it) keeps the cursor and
     * scroll clamped in place instead of jumping back to the top.
     */
    public function setDocument(?DiffDocument $document, ?string $path, string $placeholder = 'No changes selected'): void
    {
        $samePath = null !== $path && $path === $this->path;
        $this->document = $document;
        $this->path = $path;
        $this->placeholder = $placeholder;
        if (!$samePath) {
            $this->cursor = 0;
            $this->scroll = 0;
            $this->hScroll = 0;
        }
        $this->maxLineWidth = 0;
        foreach ($document->hunks ?? [] as $hunk) {
            foreach ($hunk->lines as $line) {
                $this->maxLineWidth = \max($this->maxLineWidth, DiffViewRenderer::columns($line->text));
            }
        }
        $this->rebuildRows();
        $this->highlightRows();
    }

    /** Syntax-highlight the shown diff (see {@see DiffHighlights}). */
    private function highlightRows(): void
    {
        $this->highlighted = null === $this->document || null === $this->path ? [] : $this->highlights->of($this->document, $this->path);
    }

    /**
     * Re-highlight the shown diff under the current theme, after a live theme
     * switch. The pre-highlighted lines cache by content (not theme), so they
     * must be rebuilt explicitly; the bumped version forces a fresh parse.
     */
    public function refreshTheme(): void
    {
        $this->highlights->refreshTheme();
        $this->highlightRows();
        $this->invalidate();
    }

    /** A page of diff rows, one kept in view: what the last render showed below the toolbar. */
    private function page(): int
    {
        // The top row's rows scrolled away are not on screen, so they do not take the page's room.
        return \max(1, $this->heights()->fitting($this->scroll, $this->visibleRows() + $this->scrollSegment) - 1);
    }

    public function scrollBy(int $lines): void
    {
        [$this->scroll, $this->scrollSegment] = $this->heights()->scrolled($this->scroll, $this->scrollSegment, $lines, $this->visibleRows());
        $this->invalidate();
    }

    /** Scroll the line texts horizontally; gutters and ± markers stay pinned. Wrapped, there is nothing to the side. */
    public function scrollHBy(int $cols): void
    {
        if ($this->wrap) {
            return;
        }
        $this->hScroll = IntMath::clamp($this->hScroll + $cols, lo: 0, hi: \max(0, $this->maxLineWidth - 20));
        $this->invalidate();
    }

    public function hScroll(): int
    {
        return $this->hScroll;
    }

    public function handleInput(string $data): void
    {
        if ($this->inputHookHandled($data)) {
            return;
        }
        $kb = $this->getKeybindings();

        match (true) {
            $kb->matches($data, action: 'exit_view') => $this->fire($this->onExit),
            $kb->matches($data, action: 'focus_next_pane') => $this->fire($this->onFocusNext),
            $kb->matches($data, action: 'cursor_up') => $this->moveCursor(-1),
            $kb->matches($data, action: 'cursor_down') => $this->moveCursor(1),
            $kb->matches($data, action: 'page_up') => $this->moveCursor(-$this->page()),
            $kb->matches($data, action: 'page_down') => $this->moveCursor($this->page()),
            $kb->matches($data, action: 'next_hunk') => $this->moveToHunk(1),
            $kb->matches($data, action: 'previous_hunk') => $this->moveToHunk(-1),
            $kb->matches($data, action: 'open') => $this->fireOpen(),
            $kb->matches($data, action: 'range_anchor') => $this->toggleRangeAnchor(),
            $kb->matches($data, action: 'copy') => $this->fireCopy(),
            $kb->matches($data, action: 'stage_selection') => $this->fireStageSelection(),
            $kb->matches($data, action: 'cycle_context') => $this->requestContextCycle(),
            $kb->matches($data, action: 'toggle_layout') => $this->toggleLayout(), // display-only: allowed in read-only mode too
            $kb->matches($data, action: 'toggle_whitespace') => $this->events?->dispatch(new DiffWhitespaceToggleRequested()), // allowed in read-only mode too
            $kb->matches($data, action: 'scroll_left') => $this->scrollHBy(-8),
            $kb->matches($data, action: 'scroll_right') => $this->scrollHBy(8),
            default => null,
        };
    }

    /**
     * Arm or drop the `v` range anchor. Allowed in read-only mode too: the
     * range doubles as a COPY selection there (staging stays blocked in
     * fireStageSelection).
     */
    private function toggleRangeAnchor(): void
    {
        if ([] !== $this->rows) {
            $this->anchor = null === $this->anchor ? $this->cursor : null;
            $this->invalidate();
        }
    }

    private function requestContextCycle(): void
    {
        if (!$this->readOnly && [] !== $this->rows) {
            $this->events?->dispatch(new DiffContextCycleRequested());
        }
    }

    /**
     * A click on the toolbar row toggles the button under it; a click on a
     * diff row moves the cursor there (so mouse users can stage where they
     * click). Focus is handled by the router.
     */
    public function handleClick(int $relRow, int $relCol): void
    {
        if ($relRow < $this->headerRows) {
            $name = 0 === $relRow ? $this->buttonZones->at($relCol) : null;
            if (null !== $name) {
                $this->fireButton($name);
            }

            return;
        }
        if ([] !== $this->rows) {
            [$index, $segment] = $this->rowAt($relRow);
            // A hunk row's expand mark (its first columns) shows more of the
            // file around the hunks: the context cycle `c` runs.
            if (!$this->readOnly && DiffRowKind::Hunk === $this->rows[$index]['kind'] && $relCol <= self::EXPAND_COLUMNS) {
                $this->requestContextCycle();

                return;
            }
            $this->anchor = null; // a fresh click starts a new selection
            $this->cursor = $index;
            // Seed a (zero-width) char selection at the press point; a drag
            // extends it, a plain click leaves it degenerate (row-copy rules).
            $side = $this->sideAt($relCol);
            $col = $this->pointCol($relCol, $side, $segment);
            $this->charSel = new DiffCharSelection($this->cursor, $col, $this->cursor, $col, $side);
            $this->invalidate();
        }
    }

    /**
     * Extend the char selection to the pointer: the press point stays the
     * origin, the cursor follows, and in split mode the pointer's column is
     * projected onto the half the selection started in.
     */
    public function dragSelectTo(int $relRow, int $relCol): void
    {
        $sel = $this->charSel;
        if ([] === $this->rows || null === $sel) {
            return;
        }
        [$row, $segment] = $this->rowAt($relRow);
        $this->charSel = new DiffCharSelection($sel->fromRow, $sel->fromCol, $row, $this->pointCol($relCol, $sel->side, $segment), $sel->side);
        $this->cursor = $row;
        $this->invalidate();
    }

    /** Which split column a widget column falls in (null in unified mode). */
    private function sideAt(int $relCol): ?DiffColumn
    {
        if (!$this->split) {
            return null;
        }

        return $relCol <= DiffGeometry::splitBoundary($this->lastWidth) ? DiffColumn::Old : DiffColumn::New;
    }

    /**
     * A widget column as a display column into the (side's) line text,
     * accounting for gutters, the ± marker and the horizontal scroll — or,
     * wrapped, for which segment of the line the row shows. A click on a
     * continuation row's blank gutter lands at that segment's start, never in
     * the tail of the one above.
     */
    private function pointCol(int $relCol, ?DiffColumn $side, int $segment): int
    {
        $offset = $this->wrap ? $segment * DiffGeometry::bodyWidth($side, $this->lastWidth) : $this->hScroll;

        return $offset + \max(0, $relCol - DiffGeometry::textStart($side, $this->lastWidth));
    }

    private function fireButton(string $name): void
    {
        if (self::BACK === $name) {
            $this->fire($this->goBack);
        }
        if ('settings' === $name) {
            $this->events?->dispatch(new DiffSettingsRequested());
        }
    }

    /** The settings menu's layout pick: a no-op for the layout already shown. */
    public function chooseLayout(DiffLayout $layout): void
    {
        if ((DiffLayout::Split === $layout) !== $this->split) {
            $this->toggleLayout();
        }
    }

    public function isWhitespaceHidden(): bool
    {
        return $this->whitespaceHidden;
    }

    /**
     * The ⚙'s first column and the toolbar's height, from the last render —
     * where its menu hangs; null when it was not drawn.
     *
     * @return array{int, int}|null
     */
    public function settingsAnchor(): ?array
    {
        $span = $this->buttonZones->span('settings');

        return null === $span ? null : [$span[0], $this->headerRows];
    }

    private function moveCursor(int $delta): void
    {
        if ([] === $this->rows) {
            return;
        }
        $this->cursor = IntMath::clamp($this->cursor + $delta, lo: 0, hi: \count($this->rows) - 1);
        $this->revealCursor();
    }

    /**
     * Onto the header of the hunk after the cursor (or before, with $step -1),
     * where `Space` means all of it; one off the screen comes to its top.
     */
    private function moveToHunk(int $step): void
    {
        $headers = \array_keys(\array_filter($this->rows, static fn (array $row): bool => DiffRowKind::Hunk === $row['kind']));
        $next = $step > 0
            ? \array_find($headers, fn (int $row): bool => $row > $this->cursor)
            : \array_find(\array_reverse($headers), fn (int $row): bool => $row < $this->cursor);
        if (null === $next) {
            return;
        }
        $this->cursor = $next;
        $shown = $this->scroll;
        $this->revealCursor();
        if ($shown !== $this->scroll) {
            $this->scroll = $next;
            $this->scrollSegment = 0;
        }
    }

    /**
     * `o`: the file, at the cursor's line as it is now. A line that is gone
     * stands for the one after it — before, at the end — a hunk's header for its first change.
     */
    private function fireOpen(): void
    {
        if (null !== $this->path) {
            $this->events?->dispatch(new DiffOpenRequested($this->path, $this->lineUnderCursor()));
        }
    }

    private function lineUnderCursor(): ?int
    {
        $row = $this->rows[$this->cursor] ?? null;
        $hunk = null === $row ? null : $this->document?->hunks[$row['hunk']] ?? null;
        if (null === $row || null === $hunk) {
            return null;
        }
        // -1 is no line: a header's, or the empty side's of a pair.
        $on = \array_find([$row['line'] ?? -1, $row['right'] ?? -1, $row['left'] ?? -1], static fn (int $line): bool => $line >= 0);
        $at = $on ?? \array_find_key($hunk->lines, static fn (DiffLine $line): bool => ' ' !== $line->origin);
        $lines = [...\array_slice($hunk->lines, (int) $at), ...\array_reverse(\array_slice($hunk->lines, offset: 0, length: (int) $at))];
        $kept = \array_find($lines, static fn (DiffLine $line): bool => null !== $line->newNo);

        // An emptied file's hunk starts at no line at all.
        return \max(1, $kept->newNo ?? $hunk->newStart);
    }

    /** Keep the cursor inside the visible window, below the header — after it moves, and after the rows change height under it. */
    private function revealCursor(): void
    {
        [$this->scroll, $this->scrollSegment] = $this->heights()->reveal($this->scroll, $this->scrollSegment, $this->cursor, $this->visibleRows());
        $this->invalidate();
    }

    /**
     * Space: on a hunk header the whole hunk, on a ± line that line, with an
     * armed `v` anchor the whole row range. The selection is handed to the
     * controller, which knows the staging direction for the shown diff.
     */
    private function fireStageSelection(): void
    {
        if ($this->readOnly || !\array_key_exists($this->cursor, $this->rows)) {
            return;
        }

        $this->events?->dispatch(new DiffStagingRequested($this->collectSelection()));
    }

    /**
     * ctrl+c: put the selected lines on the clipboard as plain code — the
     * line texts in document order, no ± markers or numbers. Works on
     * read-only history diffs too; clears the range like staging does.
     */
    private function fireCopy(): void
    {
        $document = $this->document;
        if (null === $document || !\array_key_exists($this->cursor, $this->rows)) {
            return;
        }

        // A real (non-degenerate) char selection wins; it copies the exact
        // span, no trailing newline — a literal text selection.
        $sel = $this->normalizedCharSel();
        if (null !== $sel) {
            $text = $this->charSelectionText($sel);
            $this->charSel = null;
            $this->invalidate();
            if ('' !== $text) {
                $this->events?->dispatch(new DiffCopyRequested($text));
            }

            return;
        }

        $selected = $this->collectSelection();
        $texts = [];
        foreach ($document->hunks as $h => $hunk) {
            foreach ($hunk->lines as $l => $line) {
                if (null === ($selected[$h][$l] ?? null) || '\\' === $line->origin) {
                    continue;
                }

                $texts[] = $line->text;
            }
        }
        if ([] !== $texts) {
            $this->events?->dispatch(new DiffCopyRequested(\implode("\n", $texts)."\n"));
        }
    }

    /**
     * The selection under the cursor: with an armed `v`/drag anchor the whole
     * row range (consumed), on a hunk header the whole hunk, else the single
     * row — as a hunk index => line-index set.
     *
     * @return array<int, array<int, true>>
     */
    private function collectSelection(): array
    {
        $row = $this->rows[$this->cursor];

        return match (true) {
            null !== $this->anchor => $this->consumeRange($this->anchor),
            DiffRowKind::Hunk === $row['kind'] => $this->wholeHunk($row['hunk']),
            default => $this->rowSelection($row),
        };
    }

    /**
     * Every line of the rows between $anchor and the cursor; the anchor is consumed.
     *
     * @return array<int, array<int, true>>
     */
    private function consumeRange(int $anchor): array
    {
        $selected = [];
        [$from, $to] = $anchor <= $this->cursor ? [$anchor, $this->cursor] : [$this->cursor, $anchor];
        for ($i = $from; $i <= $to; ++$i) {
            $this->selectRowLines($this->rows[$i], $selected);
        }
        $this->anchor = null;
        $this->invalidate();

        return $selected;
    }

    /** @return array<int, array<int, true>> */
    private function wholeHunk(int $hunk): array
    {
        \assert(null !== $this->document, description: 'document is loaded');
        $selected = [];
        foreach (\array_keys($this->document->hunks[$hunk]->lines) as $i) {
            $selected[$hunk][$i] = true;
        }

        return $selected;
    }

    /**
     * @param array{kind: DiffRowKind, hunk: int, line?: int, left?: int, right?: int} $row
     *
     * @return array<int, array<int, true>>
     */
    private function rowSelection(array $row): array
    {
        $selected = [];
        $this->selectRowLines($row, $selected);

        return $selected;
    }

    /**
     * Collect a render row's line indices: a unified row holds one, a split
     * row up to two (its old/new pair — Space stages both sides together).
     *
     * @param array{kind: DiffRowKind, hunk: int, line?: int, left?: int, right?: int} $row
     * @param array<int, array<int, true>>                                        $selected
     */
    private function selectRowLines(array $row, array &$selected): void
    {
        if (DiffRowKind::Line === $row['kind']) {
            $selected[$row['hunk']][$row['line'] ?? -1] = true;

            return;
        }
        if (DiffRowKind::Pair === $row['kind']) {
            foreach ([$row['left'] ?? -1, $row['right'] ?? -1] as $index) {
                if ($index < 0) {
                    continue;
                }

                $selected[$row['hunk']][$index] = true;
            }
        }
    }

    /** The char selection ordered top-left to bottom-right; null when degenerate. */
    private function normalizedCharSel(): ?DiffCharSelection
    {
        return $this->charSel?->normalized();
    }

    /**
     * The plain text under a normalized char selection: per covered row the
     * (side's) line text sliced by display column — first row from its start
     * column, last row to its end column, middles whole. Hunk headers, `\`
     * markers and blank split sides contribute nothing.
     */
    private function charSelectionText(DiffCharSelection $sel): string
    {
        \assert(null !== $this->document, description: 'document is loaded');
        $texts = [];
        for ($r = $sel->fromRow; $r <= \min($sel->toRow, \count($this->rows) - 1); ++$r) {
            $line = DiffViewRenderer::lineAtRow($this->document, $this->rows[$r], $sel->side);
            if (null === $line || '\\' === $line->origin) {
                continue;
            }
            $from = $r === $sel->fromRow ? $sel->fromCol : 0;
            $to = $r === $sel->toRow ? $sel->toCol : \PHP_INT_MAX;
            $start = TextMetrics::byteColForDisplayCol($line->text, $from, Document::TAB_SIZE);
            $end = \PHP_INT_MAX === $to ? \strlen($line->text) : TextMetrics::byteColForDisplayCol($line->text, $to, Document::TAB_SIZE);
            $texts[] = \substr($line->text, $start, \max(0, $end - $start));
        }

        return \implode("\n", $texts);
    }

    public function render(RenderContext $context): array
    {
        $width = $context->getColumns();
        $rows = \max(1, $context->getRows() > 0 ? $context->getRows() : 12);
        $this->lastRows = $rows;
        $this->lastWidth = $width;

        // Before anything asks for the heights, which re-measures them at this width.
        if ($this->heightsWidth !== $width && $this->wrap) {
            $this->settleScroll($rows);
        }
        // Screen rows above the view, as the wheel steps: a row per diff row unwrapped.
        $scrolled = null === $this->document ? 0 : $this->heights()->offset($this->scroll) + $this->scrollSegment;
        $title =
            ' '
            .(null === $this->path ? $this->translator->trans('Diff') : $this->pathTitle($this->path))
            .($scrolled > 0 ? '  '.$this->translator->trans('[scrolled +%count%]', ['%count%' => $scrolled]) : '')
            .($this->hScroll > 0 ? '  '.$this->translator->trans('[→%count%]', ['%count%' => $this->hScroll]) : '');
        $lines = $this->renderToolbar($title, $width);
        $this->headerRows = \count($lines);

        if (null === $this->document || [] === $this->rows) {
            $message = $this->styles->of(Role::Dim)->apply(' '.$this->translator->trans($this->placeholder));
            $lines[] = AnsiText::truncate($message, $width, pad: true);
            while (\count($lines) < $rows) {
                $lines[] = AnsiText::blank($width);
            }

            return $lines;
        }

        $renderer = new DiffViewRenderer(
            $this->document,
            $this->highlighted,
            $this->hScroll,
            $this->cursor,
            $this->anchor,
            $this->focused,
            $this->normalizedCharSel(),
            $this->styles,
            expandable: !$this->readOnly,
            wrap: $this->wrap,
        );
        $heights = $this->heights();
        for ($i = $this->scroll, $count = \count($this->rows); $i < $count && \count($lines) < $rows; ++$i) {
            // The top row from the screen rows not scrolled away; a row taller than what is left of the pane shows its first rows.
            $skip = $i === $this->scroll ? $this->scrollSegment : 0;
            foreach (\array_slice($renderer->segments($i, $this->rows[$i], $width, $heights->height($i)), offset: $skip, length: $rows - \count($lines)) as $segment) {
                $lines[] = $segment;
            }
        }
        while (\count($lines) < $rows) {
            $lines[] = AnsiText::blank($width);
        }

        return $lines;
    }

    /**
     * GitHub Desktop's file header: the path — its folder dim, its name not —
     * and the scroll hints, the ⚙ that drops the display settings at the far
     * end, on one bar row closed off below. Two rows at every density, level
     * with the files column's heading beside it in History.
     *
     * @return non-empty-list<string>
     */
    private function renderToolbar(string $title, int $width): array
    {
        $this->buttonZones->clear();
        // GitHub Desktop's gear: one control that drops the display settings,
        // where two toggle tags used to sit. Their keys, s and w, still work.
        $gear = ' '.self::SETTINGS.' '.Glyphs::SELECT_ARROW.' ';
        $gearWidth = AnsiUtils::visibleWidth($gear);
        $bar = $this->styles->of(Role::HeaderBar);
        $col = $width - $gearWidth;
        if ($col < 1) {
            // Too narrow to seat the gear: the title alone, and no click zone
            // recorded — a control drawn past the edge is neither visible nor
            // clickable.
            return [$bar->apply(AnsiText::truncate($title, $width, pad: true)), Rule::under($width, $this->styles, Role::HeaderBar)];
        }
        $this->buttonZones->add('settings', $col, $width);
        $title = $this->backButton().$title;
        $hover = 'settings' === $this->hoveredButton ? $this->styles->of(Role::BarHoverBg) : null;

        return [
            $bar->apply(AnsiText::truncate($title, $col, pad: true).($hover?->apply($gear) ?? $gear)),
            Rule::under($width, $this->styles, Role::HeaderBar),
        ];
    }

    /** ` ‹ Files `, seated first on the row; nothing while the list is on screen. */
    private function backButton(): string
    {
        $list = null === $this->wayBack ? null : ($this->wayBack)();
        if (null === $list) {
            return '';
        }
        $caption = Glyphs::NAV_BACK.' '.$list;
        $this->buttonZones->add(self::BACK, 0, FieldBox::toggleWidth($caption, rows: 1));

        return FieldBox::toggle($caption, OptionTagState::of(false, self::BACK === $this->hoveredButton), rows: 1, styles: $this->styles)[0];
    }

    /** ` dir/name`, the folder dim: a path reads by its file name first. */
    private function pathTitle(string $path): string
    {
        // Cleaned first: oneLine() can shorten it, and the cut is an offset into it.
        $path = AnsiText::oneLine($path);
        $cut = \strrpos($path, needle: '/');

        return false === $cut
            ? $this->styles->of(Role::Emphasis)->withBold()->apply($path)
            : $this->styles->of(Role::Dim)->apply(\substr($path, offset: 0, length: $cut + 1))
            .$this->styles
                ->of(Role::Emphasis)
                ->withBold()
                ->apply(\substr($path, $cut + 1));
    }

    /**
     * Tint the toolbar toggle under the pointer (widget-relative cell);
     * returns whether it changed. A toggle answers on every header row.
     */
    public function hoverHeader(int $relRow, int $relCol): bool
    {
        $hovered = 0 === $relRow ? $this->buttonZones->at($relCol) : null;
        if ($hovered === $this->hoveredButton) {
            return false;
        }
        $this->hoveredButton = $hovered;
        $this->invalidate();

        return true;
    }

    /**
     * A toolbar toggle says what it does — `hide-ws` is shorthand — and whether
     * it is on. It answers on every header row, as the hover does.
     */
    #[\Override]
    public function tooltipAt(int $row, int $col): ?Tooltip
    {
        return $this->expandTip($row, $col) ?? $this->buttonTip($row, $col);
    }

    /** A hunk row's expand mark says what a click on it does. */
    private function expandTip(int $row, int $col): ?Tooltip
    {
        $at = $row >= $this->headerRows ? $this->heights()->at($this->scroll, $this->scrollSegment, $row - $this->headerRows) : null;
        $onMark = !$this->readOnly && null !== $at && $col <= self::EXPAND_COLUMNS && DiffRowKind::Hunk === $this->rows[$at[0]]['kind'];

        return $onMark ? new Tooltip('diff:expand', $this->translator->trans('Show more of the file around the changes (c)'), $row, 1, 2) : null;
    }

    /** The gear says what the diff shows; it answers on every header row, as the hover does. */
    private function buttonTip(int $row, int $col): ?Tooltip
    {
        $name = 0 === $row ? $this->buttonZones->at($col) : null;
        $span = 'settings' === $name ? $this->buttonZones->span($name) : null;
        if (null === $name || null === $span) {
            return null;
        }
        $layout = $this->split ? $this->translator->trans('Side-by-side diff') : $this->translator->trans('Unified diff');
        $whitespace = $this->whitespaceHidden ? $this->translator->trans('whitespace changes hidden') : $this->translator->trans('whitespace changes shown');

        return new Tooltip(
            'diff:'.$name,
            $this->translator->trans('Diff settings: %layout%, %whitespace%', ['%layout%' => $layout, '%whitespace%' => $whitespace]),
            0,
            $span[0],
            $span[1],
        );
    }

    /** The pointer left the diff pane: drop the toolbar tint. Returns whether it changed. */
    public function clearHeaderHover(): bool
    {
        return $this->hoverHeader(-1, -1);
    }

    /** @return array<string, string[]> */
    protected static function getDefaultKeybindings(): array
    {
        return [
            'cursor_up' => [Key::UP],
            'cursor_down' => [Key::DOWN],
            'page_up' => [Key::PAGE_UP],
            'page_down' => [Key::PAGE_DOWN],
            'next_hunk' => [']', 'shift+j'],
            'previous_hunk' => ['[', 'shift+k'],
            'open' => ['o', Key::ENTER],
            'range_anchor' => ['v'],
            'stage_selection' => [Key::SPACE],
            'copy' => ['ctrl+c'],
            'cycle_context' => ['c'],
            'toggle_layout' => ['s'],
            'toggle_whitespace' => ['w'],
            'scroll_left' => [Key::LEFT],
            'scroll_right' => [Key::RIGHT],
            'focus_next_pane' => [Key::TAB],
            'exit_view' => [Key::ESCAPE],
        ];
    }
}
