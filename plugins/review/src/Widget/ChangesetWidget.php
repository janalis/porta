<?php

declare(strict_types=1);

namespace Porta\ReviewPlugin\Widget;

use Porta\DiffPlugin\Widget\DiffColumn;
use Porta\DiffPlugin\Widget\DiffGeometry;
use Porta\DiffPlugin\Widget\DiffViewRenderer;
use Porta\I18n\Translator;
use Porta\Layout\DiffLayout;
use Porta\ReviewPlugin\Model\Anchor;
use Porta\ReviewPlugin\Model\Thread;
use Porta\Support\AnsiText;
use Porta\Support\IntMath;
use Porta\Ui\ClickZones;
use Porta\Ui\Glyphs;
use Porta\Ui\KeyHints;
use Porta\Ui\ListNavigation;
use Porta\Ui\Role;
use Porta\Ui\Theme\Styles;
use Porta\Ui\ThemeRefreshable;
use Porta\Ui\Tooltip;
use Porta\Ui\TooltipProvider;
use Porta\Widget\PaneNavigationCallbacks;
use Porta\Widget\Render\FieldBox;
use Porta\Widget\Render\MenuOverlayHost;
use Porta\Widget\Render\MenuOverlayHostTrait;
use Porta\Widget\Support\FillsPaneTrait;
use Porta\Widget\Support\OptionTagState;
use Porta\Widget\Support\PanelRowStyle;
use Symfony\Component\Tui\Ansi\AnsiUtils;
use Symfony\Component\Tui\Input\Key;
use Symfony\Component\Tui\Input\Keybindings;
use Symfony\Component\Tui\Render\RenderContext;
use Symfony\Component\Tui\Widget\AbstractWidget;
use Symfony\Component\Tui\Widget\FocusableInterface;
use Symfony\Component\Tui\Widget\FocusableTrait;
use Symfony\Component\Tui\Widget\KeybindingsTrait;
use Symfony\Component\Tui\Widget\VerticallyExpandableInterface;
use Tempest\Highlight\TerminalTheme;

/**
 * The review view's right pane: every changed file in one scroll, each under
 * a header with its counts and its Viewed box, its threads under the lines
 * they are about, and the review's own conversation above them all.
 *
 * The caret walks the rows as they stand, so a key acts on what it is on: a
 * line, a thread, a file. Side by side a click also says which side, and only
 * that half is shaded; the keys go back to the new one.
 *
 * {@see ChangesetScroll} has the rows and the caret, {@see SectionPainter}
 * draws them; this has the keys, the pointer and the two rows of chrome.
 */
final class ChangesetWidget extends AbstractWidget implements FocusableInterface, VerticallyExpandableInterface, MenuOverlayHost, ThemeRefreshable, TooltipProvider
{
    use MenuOverlayHostTrait;
    use FillsPaneTrait;
    use FocusableTrait;
    use KeybindingsTrait;
    use PaneNavigationCallbacks;
    use PanelRowStyle;

    /** The title row's way back to the files; no key's action, `Tab` goes there. */
    private const string FILES = 'files';

    /** Under this many rows the pane has better to do with one than list its keys. */
    private const int ROWS_FOR_HINTS = 14;

    /** @var array<string, string> action => what the last row says of its key */
    private const array HINTS = [
        'next_file' => '%key% file',
        'next_hunk' => '%key% hunk',
        'comment' => '%key% comment',
        'reply' => '%key% reply',
        'resolve' => '%key% resolve',
        'viewed' => '%key% viewed',
        'collapse' => '%key% collapse',
        'open' => '%key% open',
    ];

    private readonly ChangesetScroll $scroll;
    private readonly SectionPainter $painter;
    private readonly ClickZones $zones;

    private string $title = '';

    /** What stands in for the files while there are none. */
    private string $message = '';

    private DiffLayout $layout = DiffLayout::Unified;
    private bool $wrap = false;
    private bool $showResolved = false;
    private int $hScroll = 0;

    /** The side a click picked, side by side. */
    private DiffColumn $column = DiffColumn::New;

    /** The columns the last render had. */
    private int $width = 80;

    private ?string $hovered = null;

    /** @var array<string, \Closure(string, ?Anchor, ?Thread): void> */
    private array $verbs = [];

    /** @var (\Closure(string): void)|null the caret came into another file */
    private ?\Closure $onSection = null;

    /** @var (\Closure(string, bool): bool)|null a file is to be marked as viewed, or no longer; whether it was */
    private ?\Closure $onViewed = null;

    /** @var array<string, \Closure(): void> a toggle's action => what flips it */
    private array $toggles = [];

    /** @var (\Closure(): bool)|null whether the files beside have given way to this pane */
    private ?\Closure $filesFolded = null;

    public function __construct(
        private readonly Translator $translator,
        ?Styles $styles = null,
        ?TerminalTheme $syntaxTheme = null,
    ) {
        $this->initStyles($styles);
        $this->addStyleClass('list'); // the theme's .list::selected(:focus) rules style the selection
        $this->zones = new ClickZones();
        $this->painter = new SectionPainter($translator, $this->styles, $syntaxTheme);
        $this->scroll = new ChangesetScroll($this->sectionLayout());
    }

    #[\Override]
    public function refreshTheme(): void
    {
        $this->painter->forget();
        $this->invalidate();
    }

    /**
     * What a key does with where the caret is, handed the file's path ('' in
     * the conversation), its line and its thread: `reply`, `resolve`,
     * `comment`, `open` and `refresh`.
     *
     * @param \Closure(string, ?Anchor, ?Thread): void $verb
     */
    public function bind(string $action, \Closure $verb): self
    {
        $this->verbs[$action] = $verb;

        return $this;
    }

    /**
     * What flips `toggle_split` or `toggle_resolved`, by its key or its tag.
     *
     * @param \Closure(): void $flip
     */
    public function onToggle(string $action, \Closure $flip): self
    {
        $this->toggles[$action] = $flip;

        return $this;
    }

    /**
     * The way back to the files for a pointer, first on the title row while they have given way.
     *
     * @param \Closure(): bool $folded
     * @param \Closure(): void $show
     */
    public function onFiles(\Closure $folded, \Closure $show): self
    {
        $this->filesFolded = $folded;

        return $this->onToggle(self::FILES, $show);
    }

    /** @param \Closure(string): void $listener handed the path of the file the reader moved into */
    public function onSection(\Closure $listener): self
    {
        $this->onSection = $listener;

        return $this;
    }

    /** @param \Closure(string, bool): bool $listener keeps the mark; false when it could not */
    public function onViewed(\Closure $listener): self
    {
        $this->onViewed = $listener;

        return $this;
    }

    /**
     * Show $sections under $title. A file already here stays as folded as the
     * reader left it, unless its mark changed: a viewed one arrives folded.
     *
     * @param list<ReviewSection> $sections
     * @param string              $message  said instead, when there are none
     */
    public function show(string $title, array $sections, string $message, bool $showResolved): void
    {
        $here = [];
        foreach ($this->scroll->sections() as $section) {
            $here[$section->path()] = $section;
        }
        $this->title = $title;
        $this->message = $message;
        $this->showResolved = $showResolved;
        $this->scroll->fill(\array_map(static function (ReviewSection $section) use ($here): ReviewSection {
            $old = $here[$section->path()] ?? null;

            return $section->fold(null !== $old && $section->viewed === $old->viewed ? $old->collapsed : $section->viewed);
        }, $sections));
        $this->invalidate();
    }

    /** One column, or the old text beside the new. */
    public function useLayout(DiffLayout $layout): void
    {
        if ($layout !== $this->layout) {
            $this->layout = $layout;
            $this->reshape();
        }
    }

    /** Break long code lines onto the rows below, as the editor's soft wrap does. */
    public function useSoftWrap(): void
    {
        if (!$this->wrap) {
            $this->wrap = true;
            $this->hScroll = 0;
            $this->reshape();
        }
    }

    /** Back to one row per code line, a long one cut at the pane's edge. */
    public function useOneRowPerLine(): void
    {
        if ($this->wrap) {
            $this->wrap = false;
            $this->reshape();
        }
    }

    private function sectionLayout(): SectionLayout
    {
        return new SectionLayout($this->translator, $this->width, $this->layout, $this->wrap);
    }

    private function reshape(): void
    {
        $this->scroll->shape($this->sectionLayout());
        $this->invalidate();
    }

    /** Put $path's header at the top — '' for the conversation; whether it is here. */
    public function showSection(string $path): bool
    {
        $index = $this->scroll->indexOf($path);
        if (null !== $index) {
            $this->column = DiffColumn::New;
            $this->scroll->toSection($index);
            $this->invalidate();
        }

        return null !== $index;
    }

    /** Put the caret on a thread; false when it is not here. */
    public function showThread(string $id): bool
    {
        $shown = $this->scroll->toThread($id);
        $this->invalidate();

        return $shown;
    }

    /** The path of the file the caret is in: '' in the conversation, null with nothing shown. */
    public function currentPath(): ?string
    {
        $index = $this->scroll->current();

        return null === $index ? null : $this->scroll->sections()[$index]->path();
    }

    /** Scroll the rows, and the caret with them once it would leave the screen. */
    public function scrollBy(int $rows): void
    {
        $this->moving(function () use ($rows): void {
            $this->scroll->by($rows);
        });
    }

    /** Scroll the code sideways, as far as the longest line on screen goes. Wrapped, there is nothing to the side. */
    public function scrollHBy(int $columns): void
    {
        if ($this->wrap) {
            return;
        }
        $widest = 0;
        $top = $this->scroll->list->scroll();
        for ($row = $top; $row < ($top + $this->scroll->page()); ++$row) {
            foreach (DiffColumn::cases() as $column) {
                $widest = \max($widest, DiffViewRenderer::columns($this->anchorAt($row, $column)->lineText ?? ''));
            }
        }
        $this->hScroll = IntMath::clamp($this->hScroll + $columns, lo: 0, hi: \max(0, $widest - 20));
        $this->invalidate();
    }

    private function anchorAt(int $row, DiffColumn $column): ?Anchor
    {
        $at = $this->scroll->at($row);
        $shown = $this->scroll->row($row);

        return null === $at || null === $shown ? null : $this->scroll->sections()[$at['section']]->anchor($shown, $column);
    }

    /** Run $move, and say so when it took the caret into another file. */
    private function moving(\Closure $move): void
    {
        $before = $this->currentPath();
        $move();
        $this->invalidate();
        $after = $this->currentPath();
        if (null !== $after && $before !== $after && null !== $this->onSection) {
            ($this->onSection)($after);
        }
    }

    #[\Override]
    public function handleInput(string $data): void
    {
        $kb = $this->getKeybindings();
        $column = $this->column;
        $this->column = DiffColumn::New;
        match (true) {
            $kb->matches($data, action: 'exit_view') => $this->fire($this->onExit),
            $kb->matches($data, action: 'focus_next_pane') => $this->fire($this->onFocusNext),
            $kb->matches($data, action: 'next_file') => $this->stepFile(1),
            $kb->matches($data, action: 'previous_file') => $this->stepFile(-1),
            $kb->matches($data, action: 'next_hunk') => $this->moving(fn () => $this->scroll->toHunk(1)),
            $kb->matches($data, action: 'previous_hunk') => $this->moving(fn () => $this->scroll->toHunk(-1)),
            $kb->matches($data, action: 'next_thread') => $this->moving(fn () => $this->scroll->toNextThread(1)),
            $kb->matches($data, action: 'previous_thread') => $this->moving(fn () => $this->scroll->toNextThread(-1)),
            $kb->matches($data, action: 'viewed') => $this->view(),
            $kb->matches($data, action: 'collapse') => $this->toggleFold($this->scroll->current()),
            $kb->matches($data, action: 'scroll_left') => $this->scrollHBy(-8),
            $kb->matches($data, action: 'scroll_right') => $this->scrollHBy(8),
            null !== ($toggle = \array_find($this->toggles, static fn (\Closure $flip, string $action): bool => $kb->matches($data, $action))) => $toggle(),
            default => $this->moveOrAct($data, $kb, $column),
        };
        $this->invalidate();
    }

    private function moveOrAct(string $data, Keybindings $kb, DiffColumn $column): void
    {
        $action = \array_find_key($this->verbs, static fn (\Closure $verb, string $action): bool => $kb->matches($data, $action));
        if (null === $action) {
            $this->moving(fn (): bool => ListNavigation::handleKey($data, $kb, $this->scroll->list, $this->scroll->count(), \max(1, $this->scroll->page() - 1)));

            return;
        }
        $this->column = $column;
        $row = $this->scroll->list->selected();
        // A file's header stands for the file.
        $thread = RowKind::Header === $this->scroll->row($row)?->kind ? $this->threadOfFile($action) : $this->scroll->row($row)?->thread;
        $this->verbs[$action]($this->currentPath() ?? '', $this->anchorAt($row, $column), $thread);
    }

    /**
     * A key pressed on this file in the list beside, where the caret does not
     * show: a verb is about the file, whatever line the caret was left on.
     * Whether it was for a place in the file, a hunk or a thread, and one is there:
     * something to look at here, where the next file is the list's to show.
     */
    public function handleFileKey(string $data): bool
    {
        $kb = $this->getKeybindings();
        $action = \array_find_key($this->verbs, static fn (\Closure $verb, string $action): bool => $kb->matches($data, $action));
        if (null === $action) {
            $before = $this->scroll->list->selected();
            $this->handleInput($data);
            $at = $this->scroll->list->selected();
            $row = $this->scroll->row($at);

            // Past the last it stays: on one, that is the place; on any other row, there was none.
            return match (true) {
                $kb->matches($data, action: 'next_hunk'), $kb->matches($data, action: 'previous_hunk') => $before !== $at || true === $row?->stop,
                $kb->matches($data, action: 'next_thread'), $kb->matches($data, action: 'previous_thread') => $before !== $at || null !== $row?->thread,
                default => false,
            };
        }
        // @mago-expect lint:literal-named-argument -- a closure's parameters have no names to pass it by
        $this->verbs[$action]($this->currentPath() ?? '', null, $this->threadOfFile($action));

        return false;
    }

    /** The thread of the caret's file a reply or a resolve asked of the file goes to: the one the caret is in, else its first open one. */
    private function threadOfFile(string $action): ?Thread
    {
        $index = $this->scroll->current();
        if (null === $index || !\in_array($action, ['reply', 'resolve'], strict: true)) {
            return null;
        }

        return $this->scroll->row($this->scroll->list->selected())->thread ?? \array_find($this->scroll->sections()[$index]->threads, static fn (Thread $thread): bool => !$thread->resolved);
    }

    private function stepFile(int $step): void
    {
        $this->moving(function () use ($step): void {
            $current = $this->scroll->current();
            $count = \count($this->scroll->sections());
            if (null !== $current) {
                $this->scroll->toSection(IntMath::clamp($current + $step, lo: 0, hi: $count - 1));
            }
        });
    }

    private function toggleFold(?int $index): void
    {
        if (null !== $index) {
            $section = $this->scroll->sections()[$index];
            $this->scroll->replace($index, $section->fold(!$section->collapsed));
            $this->invalidate();
        }
    }

    /** `v`: this file is read — on to the next that is not — or it is to be read again. */
    private function view(): void
    {
        $index = $this->scroll->current();
        if (null === $index || !$this->toggleViewed($index) || !$this->scroll->sections()[$index]->viewed) {
            return;
        }
        $sections = $this->scroll->sections();
        $unread = \array_keys(\array_filter($sections, static fn (ReviewSection $section): bool => $section->isChange() && !$section->viewed));
        $next = \array_find($unread, static fn (int $other): bool => $other > $index) ?? $unread[0] ?? $index;
        $this->moving(fn () => $this->scroll->toSection($next));
    }

    /** Whether the mark was kept. */
    private function toggleViewed(int $index): bool
    {
        $section = $this->scroll->sections()[$index];
        $kept = $section->isChange() && null !== $this->onViewed && ($this->onViewed)($section->path(), !$section->viewed);
        if ($kept) {
            $this->scroll->replace($index, $section->mark(!$section->viewed));
        }

        return $kept;
    }

    /**
     * A click on the title row flips the tag under it; on a file's `▾` folds
     * it, on its Viewed box marks it; anywhere else puts the caret there, on
     * the side clicked. Focus is the router's.
     */
    public function handleClick(int $relRow, int $relCol): void
    {
        $row = $this->scroll->list->scroll() + $relRow - 1;
        match (true) {
            0 === $relRow => $this->fire($this->toggles[$this->zones->at($relCol) ?? ''] ?? null),
            $relRow <= $this->scroll->page() => $this->clickRow($row, $relCol),
            default => null, // the keys, at the bottom
        };
    }

    private function clickRow(int $row, int $column): void
    {
        $at = $this->scroll->at($row);
        if (null === $at) {
            return;
        }
        $header = 0 === $at['row'];
        if ($header && $column >= ($this->width - $this->painter->viewedWidth($this->scroll->sections()[$at['section']], $this->width))) {
            $this->toggleViewed($at['section']);

            return;
        }
        $this->moving(function () use ($row, $column): void {
            $this->column = DiffLayout::Split === $this->layout && $column < DiffGeometry::splitBoundary($this->width) ? DiffColumn::Old : DiffColumn::New;
            $this->scroll->list->select($row);
        });
        if ($header && $column < SectionPainter::MARK_COLS) {
            $this->toggleFold($at['section']);
        }
    }

    /** Tint the tag under the pointer (widget-relative); whether it changed. */
    public function hoverHeader(int $relRow, int $relCol): bool
    {
        $hovered = 0 === $relRow ? $this->zones->at($relCol) : null;
        $changed = $hovered !== $this->hovered;
        $this->hovered = $hovered;
        if ($changed) {
            $this->invalidate();
        }

        return $changed;
    }

    /** The pointer left the pane. */
    public function clearHeaderHover(): bool
    {
        return $this->hoverHeader(-1, -1);
    }

    #[\Override]
    public function tooltipAt(int $row, int $col): ?Tooltip
    {
        $action = 0 === $row ? $this->zones->at($col) : null;
        $span = null === $action ? null : $this->zones->span($action);
        if (null === $action || null === $span) {
            return null;
        }
        $state = ' · '.($this->isOn($action) ? $this->translator->trans('on') : $this->translator->trans('off'));
        $says = match ($action) {
            'toggle_split' => $this->translator->trans('Old and new side by side').$state,
            'toggle_resolved' => $this->translator->trans('Show resolved conversations').$state,
            default => $this->translator->trans('Back to the files (Tab)'),
        };

        return new Tooltip('review:'.$action, $says, 0, $span[0], $span[1]);
    }

    private function isOn(string $action): bool
    {
        return 'toggle_split' === $action ? DiffLayout::Split === $this->layout : $this->showResolved;
    }

    #[\Override]
    public function render(RenderContext $context): array
    {
        $width = \max(1, $context->getColumns());
        $height = \max(2, $context->getRows() > 0 ? $context->getRows() : 20);
        if ($width !== $this->width) {
            $this->width = $width;
            $this->scroll->shape($this->sectionLayout());
        }
        $hints = $height >= self::ROWS_FOR_HINTS;
        $page = $height - ($hints ? 2 : 1);
        $lines = [$this->titleRow($width)];
        $top = $this->scroll->window($page);
        for ($row = $top; $row < ($top + $page); ++$row) {
            $lines[] = $this->bodyRow($row, $width);
        }
        $this->painter->settle();
        if ($hints) {
            $lines[] = $this->styles->of(Role::Dim)->apply(AnsiText::truncate(' '.$this->legend(), $width, pad: true));
        }

        return $lines;
    }

    private function bodyRow(int $row, int $width): string
    {
        $at = $this->scroll->at($row);
        $shown = $this->scroll->row($row);
        if (null === $at || null === $shown) {
            // With no file at all the first row says why.
            return 0 === $row ? $this->styles->of(Role::Dim)->apply(AnsiText::truncate(' '.$this->message, $width, pad: true)) : AnsiText::blank($width);
        }
        $text = $this->painter->draw($this->scroll->sections()[$at['section']], $shown, $width, $this->hScroll, $this->wrap);

        return $this->isFocused() && $this->scroll->list->isSelected($row) ? $this->shadeCaret($text, $shown, $width) : $text;
    }

    /** The caret's row; side by side, the half its line is in. */
    private function shadeCaret(string $text, ReviewRow $row, int $width): string
    {
        if (DiffLayout::Split !== $this->layout || null === $row->diff) {
            return $this->shadeRow($text, selected: true, hovered: false);
        }
        $divider = DiffGeometry::splitBoundary($width);
        $left = AnsiText::columnsFrom($text, startCol: 0, length: $divider);
        $right = AnsiText::columnsFrom($text, $divider + 1, $width - $divider - 1);
        $old = DiffColumn::Old === $row->column($this->column);

        return (
            ($old ? $this->shadeRow($left, selected: true, hovered: false) : $left)
            .AnsiText::columnsFrom($text, $divider, length: 1)
            .($old ? $right : $this->shadeRow($right, selected: true, hovered: false))
        );
    }

    /** The changeset's name, how much of it is read, and the two tags — each dropped where there is no room. */
    private function titleRow(int $width): string
    {
        $this->zones->clear();
        $changes = \array_filter($this->scroll->sections(), static fn (ReviewSection $section): bool => $section->isChange());
        $viewed = \count(\array_filter($changes, static fn (ReviewSection $section): bool => $section->viewed));
        $right = '';
        $room = $width - 1;
        foreach (['toggle_split' => 'S split', 'toggle_resolved' => 'T show-resolved'] as $action => $caption) {
            $caption = $this->translator->trans($caption);
            $columns = FieldBox::toggleWidth($caption, rows: 1);
            if ($columns > ($room - 12)) {
                continue;
            }
            $room -= $columns;
            $this->zones->add($action, $room, $room + $columns);
            $right = FieldBox::toggle($caption, OptionTagState::of($this->isOn($action), $action === $this->hovered), rows: 1, styles: $this->styles)[0].$right;
        }
        $progress = [] === $changes ? '' : '  '.$this->translator->trans('%count%/%total% viewed', ['%count%' => $viewed, '%total%' => \count($changes)]).'  ';
        if (AnsiUtils::visibleWidth($progress) > ($room - 12)) {
            $progress = '';
        }
        $sideways = $this->hScroll > 0 ? '  →'.$this->hScroll : '';
        $files = '';
        $filesColumns = 0;
        if (null !== $this->filesFolded && ($this->filesFolded)()) {
            $caption = Glyphs::NAV_BACK.' '.$this->translator->trans('Files');
            $filesColumns = FieldBox::toggleWidth($caption, rows: 1);
            $this->zones->add(self::FILES, 0, $filesColumns);
            $files = FieldBox::toggle($caption, OptionTagState::of(false, self::FILES === $this->hovered), rows: 1, styles: $this->styles)[0];
        }
        $title = AnsiText::truncate(' '.AnsiText::oneLine($this->title).$sideways, \max(0, $room - $filesColumns - AnsiUtils::visibleWidth($progress)), pad: true);

        return $this->styles
            ->of(Role::HeaderBar)
            ->withBold()
            ->apply(AnsiText::truncate($files.$title.$progress.$right, $width, pad: true));
    }

    private function legend(): string
    {
        return KeyHints::legend(self::HINTS, fn (string $hint, string $key): string => $this->translator->trans($hint, ['%key%' => $key]), separator: '  ', maps: $this->getKeybindings());
    }

    /** @return array<string, string[]> */
    protected static function getDefaultKeybindings(): array
    {
        return [
            'move_up' => [Key::UP],
            'move_down' => [Key::DOWN],
            'page_up' => [Key::PAGE_UP],
            'page_down' => [Key::PAGE_DOWN],
            'scroll_left' => [Key::LEFT],
            'scroll_right' => [Key::RIGHT],
            'next_file' => ['n'],
            'previous_file' => ['p'],
            'next_hunk' => [']', 'shift+j'],
            'previous_hunk' => ['[', 'shift+k'],
            'next_thread' => ['shift+n'],
            'previous_thread' => ['shift+p'],
            'reply' => ['r'],
            'resolve' => ['x'],
            'comment' => ['c'],
            'open' => ['o', Key::ENTER],
            'viewed' => ['v'],
            'collapse' => ['z'],
            'toggle_split' => ['s'],
            'toggle_resolved' => ['t'],
            'refresh' => ['f5', 'shift+r'],
            'focus_next_pane' => [Key::TAB],
            'exit_view' => [Key::ESCAPE],
        ];
    }
}
