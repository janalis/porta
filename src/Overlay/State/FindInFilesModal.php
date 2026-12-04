<?php

declare(strict_types=1);

namespace Porta\Overlay\State;

use Porta\I18n\Translator;
use Porta\Overlay\Region\CloseButton;
use Porta\Overlay\Region\ModalBox;
use Porta\Overlay\Region\WindowPlacement;
use Porta\Overlay\Region\WindowZone;
use Porta\Search\CaseMode;
use Porta\Search\MatchMode;
use Porta\Search\ProjectSearch;
use Porta\Search\SearchOption;
use Porta\Search\SearchPattern;
use Porta\Search\TokenScope;
use Porta\Search\WordMode;
use Porta\Support\AnsiText;
use Porta\Ui\CaretVisibility;
use Porta\Ui\ClickZones;
use Porta\Ui\CursorStyle;
use Porta\Ui\Density;
use Porta\Ui\PastedNewlines;
use Porta\Ui\Role;
use Porta\Ui\TextField;
use Porta\Ui\Theme\Styles;
use Porta\Ui\Tooltip;
use Porta\Widget\Render\FieldBox;
use Porta\Widget\Render\FieldSpec;
use Porta\Widget\Render\FieldState;
use Porta\Widget\Render\FindModalRows;
use Porta\Widget\Render\ModalFrame;
use Porta\Widget\Render\PopupMetrics;
use Porta\Widget\ResultsView;
use Porta\Widget\Support\OptionTagState;
use Porta\Widget\Support\ResultGrouping;
use Porta\Widget\Support\ResultLayout;
use Porta\Widget\Support\RowSelection;
use Porta\Widget\Support\StylesDefault;
use Symfony\Component\Tui\Ansi\AnsiUtils;
use Symfony\Component\Tui\Input\Key;
use Symfony\Component\Tui\Input\Keybindings;

/**
 * The PhpStorm-style Find-in-Files search dialog: a centered modal composited
 * over the editor pane (like {@see OverlayHost}'s Search Everywhere box) holding
 * the query field, scope + mask + option toggles, and a **live grouped results
 * preview** that updates as you type. Enter opens the selected result; Alt+Enter
 * promotes the whole set to the results tool window; Esc cancels.
 *
 * It owns UI state only; the {@see \Porta\Search\ProjectSearchController} wires
 * the callbacks and feeds it results.
 *
 * @phpstan-import-type ResultRow from \Porta\Support\ResultRowShape
 */
final class FindInFilesModal
{
    use StylesDefault;

    /** @var array<string, list<string>> the modal's own action bindings (matched with the editor's parser) */
    /** The scope field's key hint — measured by the width and drawn by the row, so one spelling. */
    private const string SCOPE_KEY = '(Alt+S)';

    /**
     * The footer's Find-window key hint.
     *
     * Alt+Enter appeared NOWHERE in this modal. Its two footer siblings both
     * said their key — `⏎ open` names Enter, and `Scope` has `(Alt+S)` on the
     * options row above — so it was the one action here you could only find by
     * reading the source.
     */
    private const string FIND_WINDOW_KEY = '(Alt+⏎)';

    private const array KEYS = [
        'select_cancel' => [Key::ESCAPE],
        'accept_completion' => [Key::ENTER],
        'open_in_find_window' => ['alt+enter'],
        'cursor_up' => [Key::UP],
        'cursor_down' => [Key::DOWN],
        'delete_char_backward' => [Key::BACKSPACE],
        'switch_field' => [Key::TAB],
        'insert_newline' => ['shift+enter'],
        'cycle_scope' => ['alt+s'],
        'toggle_regex' => ['alt+r'],
        'toggle_case' => ['alt+c'],
        'toggle_word' => ['alt+w'],
        'toggle_preserve' => ['alt+v'], // alt+p's legacy encoding (\x1bp) collides with alt+up (history recall)
        'toggle_tokens' => ['alt+t'],
        'replace_all' => ['alt+a'],
        'toggle_exclude' => [Key::DELETE],
        'history_prev' => ['alt+up'],
        'history_next' => ['alt+down'],
    ];

    private bool $open = false;
    private string $title = '';
    private readonly TextField $query;
    private readonly TextField $replace;
    private readonly TextField $mask;
    /** @var array<int, bool> matchIndex => excluded from replace (preview mode only) */
    private array $excluded = [];
    /**
     * The Alt+S scope carousel: translated choice labels + which one is active.
     *
     * @var list<string>
     */
    private array $scopeLabels;

    private int $scopeIndex = 0;
    /** @var array{regex: bool, case: bool, word: bool, preserve: bool, tokens: string} */
    private array $options = ['regex' => false, 'case' => false, 'word' => false, 'preserve' => false, 'tokens' => 'any'];
    /** @var list<ResultRow> */
    private array $results = [];
    /** @var list<\Porta\Widget\Support\DisplayRow> */
    private array $displayRows = [];
    private int $selected = 0;
    /** first visible display-row index; sticky so hover-selection never scrolls the list */
    private int $windowStart = 0;
    /** Which field typing edits (Tab cycles) */
    private FindModalField $activeField = FindModalField::Query;
    private bool $searching = false;
    /** @var list<string> recent queries, most-recent-first (Alt+↑/↓ recall on the query field) */
    private array $history = [];
    /** cursor into $history while browsing it, or -1 when not */
    private int $historyCursor = -1;

    /** last-rendered geometry, for hit-testing (`windowTop()` is the first preview row) */
    private ?ModalBox $box = null;
    /** Option-tag click zones (columns) on the options row. */
    private readonly ClickZones $optionZones;
    /**
     * The side column's zone (columns) beside the fields: the Find window
     * button on the Find band, the scope select on the Mask band — which
     * control is which, the band says.
     */
    private readonly ClickZones $sideZones;
    /** hovered zone name ('regex'|'case'|'word'|'preserve'|'tokens'|'find_window') or null */
    private ?string $hovered = null;

    /** Where the user moved the box and how big they made it (session-only, reset on open). */
    private readonly WindowFrame $frame;

    /** display-row index tinted under the pointer; visual only, never the selection — you type into the query field while it rests. */
    private ?int $hoveredRow = null;

    /** Outbound hooks into the search controller; replaced wholesale by wiring/tests. */
    private FindModalCallbacks $callbacks;

    private readonly Translator $translator;

    public function __construct(
        private readonly \Closure $invalidate,
        ?Styles $styles = null,
        ?CursorStyle $cursorStyle = null,
        ?Translator $translator = null,
        /** Which end of the title bar the ✖ sits at: the platform's. */
        private readonly CloseButton $closeButton = CloseButton::Standard,
    ) {
        $this->initStyles($styles);
        $this->frame = new WindowFrame();
        $this->translator = $translator ?? new Translator('en');
        $this->optionZones = new ClickZones();
        $this->sideZones = new ClickZones();
        $this->callbacks = new FindModalCallbacks(); // a bare modal fires nothing
        $this->scopeLabels = [$this->translator->trans('Whole Project')];
        // Query and replacement already take a literal newline (Alt+Enter), so
        // a pasted one lands as that same ⏎; the mask is one glob pattern.
        $this->query = new TextField(style: $cursorStyle, pastedNewlines: PastedNewlines::Keep);
        $this->replace = new TextField(style: $cursorStyle, pastedNewlines: PastedNewlines::Keep);
        $this->mask = new TextField(style: $cursorStyle);
    }

    /** Install the controller's outbound hooks (see {@see FindModalCallbacks}). */
    public function setCallbacks(FindModalCallbacks $callbacks): void
    {
        $this->callbacks = $callbacks;
    }

    public function open(string $title): void
    {
        // Session-only, like the Welcome modal's: a reopen re-derives the size
        // from content.
        $this->frame->reset();
        $this->open = true;
        $this->title = $title;
        $this->query->clear();
        $this->replace->clear();
        $this->mask->clear();
        $this->activeField = FindModalField::Query;
        $this->results = [];
        $this->displayRows = [];
        $this->excluded = [];
        $this->selected = 0;
        $this->windowStart = 0;
        $this->searching = false;
        $this->hovered = null;
        $this->hoveredRow = null;
        ($this->invalidate)();
    }

    public function close(): void
    {
        $this->open = false;
        ($this->invalidate)();
    }

    public function isOpen(): bool
    {
        return $this->open;
    }

    /**
     * Seed the recent-query list recalled with Alt+↑/↓ on the query field.
     *
     * @param list<string> $history most-recent-first
     */
    public function setHistory(array $history): void
    {
        $this->history = $history;
        $this->historyCursor = -1;
    }

    /** @param list<string> $labels */
    public function setScopes(array $labels, int $index): void
    {
        $this->scopeLabels = [] === $labels ? [$this->translator->trans('Whole Project')] : $labels;
        $this->scopeIndex = $index;
        ($this->invalidate)();
    }

    /** @param array{regex: bool, case: bool, word: bool, preserve: bool, tokens: string} $options */
    public function setOptions(array $options): void
    {
        $this->options = $options;
        ($this->invalidate)();
    }

    public function setMaskValue(string $mask): void
    {
        $this->mask->setValue($mask);
        ($this->invalidate)();
    }

    public function setSearching(): void
    {
        $this->searching = true;
        ($this->invalidate)();
    }

    /** @param list<ResultRow> $results */
    public function setPreview(array $results): void
    {
        $this->results = $results;
        $this->displayRows = ResultsView::build($results, [], ResultLayout::Grouped, filter: '', grouping: ResultGrouping::File);
        $this->excluded = [];
        $this->searching = false;
        $this->hoveredRow = null; // the rows move under a pointer that has not

        // Land on the first match row so Enter opens it.
        $this->selected = 0;
        $this->windowStart = 0;
        foreach ($this->displayRows as $i => $row) {
            if (null !== $row->filePath) {
                continue;
            }

            $this->selected = $i;

            break;
        }
        ($this->invalidate)();
    }

    /**
     * Handle one key. The editor's keybindings are passed only for their
     * kitty-aware parser; the modal matches against its own action map. The
     * handler map's KEYS drive both membership and dispatch (the
     * EditorActionRouter doctrine); only the two history recalls stay
     * sequential — their query-field condition gates the match itself — and
     * the printable-insert fallback stays last.
     */
    public function handleInput(string $data, Keybindings $editorKb): void
    {
        $kb = new Keybindings(self::KEYS, $editorKb->getParser());
        $inQuery = FindModalField::Query === $this->activeField;
        $handlers = self::keyHandlers();

        match (true) {
            $inQuery && $kb->matches($data, action: 'history_prev') => $this->recallHistory(1),
            $inQuery && $kb->matches($data, action: 'history_next') => $this->recallHistory(-1),
            null !== ($action = \array_find(\array_keys($handlers), static fn (string $action): bool => $kb->matches($data, $action))) => $handlers[$action]($this),
            $this->activeTextField()->editKey($data, $kb) || $this->activeTextField()->insert($data) => $this->notifyField(),
            default => null,
        };
    }

    /**
     * The action table: one closure per bindable key, taking the modal as its
     * parameter so the closures stay static. Kept in the original guard order
     * (binding-disjoint, so only legibility depends on it).
     *
     * @return array<string, \Closure(self): void>
     */
    private static function keyHandlers(): array
    {
        return [
            'select_cancel' => static fn (self $modal) => $modal->fireClose(),
            'open_in_find_window' => static fn (self $modal) => $modal->fireOpenInFindWindow(),
            'accept_completion' => static fn (self $modal) => $modal->jumpSelected(),
            'cursor_up' => static fn (self $modal) => $modal->step(-1),
            'cursor_down' => static fn (self $modal) => $modal->step(1),
            'switch_field' => static function (self $modal): void {
                $modal->activeField = $modal->activeField->next();
                ($modal->invalidate)();
            },
            'replace_all' => static function (self $modal): void {
                // Not while the results are still the last query's — the field
                // already says the new one, and "searching…" says why nothing
                // happened: a replace now rewrote what the old query matched.
                if (!$modal->searching && null !== $modal->callbacks->onReplaceAll) {
                    ($modal->callbacks->onReplaceAll)($modal->replace->value(), $modal->excludedIndices());
                }
            },
            'toggle_exclude' => static function (self $modal): void {
                if ($modal->inPreview()) {
                    $modal->toggleExcludeSelected();
                }
            },
            'insert_newline' => static function (self $modal): void {
                $modal->activeTextField()->insertNewline();
                $modal->notifyField();
            },
            'cycle_scope' => static fn (self $modal) => $modal->openScopeMenu(),
            'toggle_regex' => static fn (self $modal) => $modal->fireToggle(SearchOption::Regex),
            'toggle_case' => static fn (self $modal) => $modal->fireToggle(SearchOption::CaseSensitive),
            'toggle_word' => static fn (self $modal) => $modal->fireToggle(SearchOption::WholeWord),
            'toggle_preserve' => static fn (self $modal) => $modal->fireToggle(SearchOption::PreserveCase),
            'toggle_tokens' => static fn (self $modal) => $modal->fireToggle(SearchOption::Tokens),
            'delete_char_backward' => static function (self $modal): void {
                if ($modal->activeTextField()->backspace()) {
                    $modal->notifyField();
                }
            },
        ];
    }

    /** Esc, the title-bar ✖ and an outside click all leave through here. */
    private function fireClose(): void
    {
        if (null !== $this->callbacks->onClose) {
            ($this->callbacks->onClose)();
        }
    }

    /** Alt+Enter and the footer's "Find window" zone both promote through here. */
    private function fireOpenInFindWindow(): void
    {
        if (null !== $this->callbacks->onOpenInFindWindow) {
            ($this->callbacks->onOpenInFindWindow)();
        }
    }

    private function activeTextField(): TextField
    {
        return match ($this->activeField) {
            FindModalField::Query => $this->query,
            FindModalField::Replace => $this->replace,
            FindModalField::Mask => $this->mask,
        };
    }

    /**
     * Drop the scope select's list (Alt+S, or a click on the select) under
     * the select, in screen space; the pick comes back through
     * {@see chooseScope()}. With no host to show a list — or before the
     * modal has been drawn — the scope steps to the next, so the key still
     * moves it.
     */
    private function openScopeMenu(): void
    {
        $box = $this->box;
        $menu = $this->callbacks->onScopeMenu;
        if (null === $box || null === $menu) {
            $this->chooseScope(($this->scopeIndex + 1) % \max(1, \count($this->scopeLabels)));

            return;
        }
        $top = $box->optionsRow + self::fieldHeight($box); // the mask band, below the options'
        $side = $this->sideWidthFor($box->width - ModalFrame::CHROME_COLS);
        $col = $box->col + $box->width - (ModalFrame::CHROME_COLS / 2) - $side;
        $menu($this->scopeLabels, $this->scopeIndex, $top + self::fieldHeight($box), $col, $top, $side);
    }

    /** Search the scope at $index (a pick from the scope list, or a step). */
    public function chooseScope(int $index): void
    {
        $this->scopeIndex = $index;
        if (null !== $this->callbacks->onScopeChosen) {
            ($this->callbacks->onScopeChosen)($this->scopeIndex);
        }
        ($this->invalidate)();
    }

    /** Focus a field (a click on its row) and re-render. */
    private function setActiveField(FindModalField $field): void
    {
        $this->activeField = $field;
        ($this->invalidate)();
    }

    private function notifyField(): void
    {
        if (FindModalField::Mask === $this->activeField && null !== $this->callbacks->onMaskChanged) {
            ($this->callbacks->onMaskChanged)($this->mask->value());
        }
        if (FindModalField::Query === $this->activeField) {
            $this->historyCursor = -1; // typing leaves history-browsing
            if (null !== $this->callbacks->onQuery) {
                ($this->callbacks->onQuery)($this->query->value());
            }
        }
        // Replace edits only re-render the old → new preview; they don't re-search.
        ($this->invalidate)();
    }

    /** Walk the recent-query history into the query field: $step +1 = older, -1 = newer. */
    private function recallHistory(int $step): void
    {
        $next = $this->historyCursor + $step;
        if ($next < -1 || $next >= \count($this->history)) {
            return; // past either end
        }
        $this->historyCursor = $next;
        $this->query->setValue(-1 === $next ? '' : $this->history[$next]);
        if (null !== $this->callbacks->onQuery) {
            ($this->callbacks->onQuery)($this->query->value());
        }
        ($this->invalidate)();
    }

    /** Preview shows the match lines as `old → new` with exclude checkboxes once a replacement is typed. */
    private function inPreview(): bool
    {
        return '' !== $this->replace->value();
    }

    /** @return list<int> the match indices currently excluded from replace-all */
    private function excludedIndices(): array
    {
        $indices = [];
        foreach ($this->excluded as $matchIndex => $isExcluded) {
            if (!$isExcluded) {
                continue;
            }

            $indices[] = $matchIndex;
        }

        return $indices;
    }

    private function toggleExcludeSelected(): void
    {
        $row = $this->displayRows[$this->selected] ?? null;
        // A snapshot's row is never replaced: there is nothing to leave out of it.
        if (null !== $row && null === $row->filePath && !ProjectSearch::inHistory($this->results[$row->matchIndex]['path'])) {
            $this->excluded[$row->matchIndex] = !($this->excluded[$row->matchIndex] ?? false);
            ($this->invalidate)();
        }
    }

    private function fireToggle(SearchOption $option): void
    {
        if (null !== $this->callbacks->onToggleOption) {
            ($this->callbacks->onToggleOption)($option);
        }
    }

    /** Scroll the preview by $delta match rows (mouse wheel); like arrow keys, skips headers. */
    public function scrollPreview(int $delta): void
    {
        $dir = $delta <=> 0;
        for ($i = 0, $n = \abs($delta); $i < $n; ++$i) {
            $this->step($dir);
        }
    }

    /** Move the selection $dir match rows, skipping headers, clamped to the list. */
    private function step(int $dir): void
    {
        $count = \count($this->displayRows);
        for ($s = 1; $s <= $count; ++$s) {
            $i = $this->selected + ($dir * $s);
            if ($i < 0 || $i >= $count) {
                break;
            }
            if (null === $this->displayRows[$i]->filePath) {
                $this->selected = $i;
                ($this->invalidate)();

                return;
            }
        }
    }

    private function jumpSelected(): void
    {
        $row = $this->displayRows[$this->selected] ?? null;
        if (null !== $row && null === $row->filePath && null !== $this->callbacks->onJump) {
            $result = $this->results[$row->matchIndex];
            ($this->callbacks->onJump)($result['path'], $result['line']);
        }
    }

    /**
     * Lay the modal out inside the paintable screen bounds `[top, left,
     * bottom, right)` — the pane-rect union its presenter computed. Builds the
     * framed panel, positions it (centered until a title-bar drag froze an
     * absolute position), clamps into the bounds, and records the SCREEN-space
     * geometry every hit-test reads. Null while closed. Compositing (the span
     * push, shadow and backdrop) belongs to the presenter — the modal floats
     * over the whole workspace, not inside one pane's lines.
     *
     * @param array{int, int, int, int} $bounds
     *
     * @return array{rows: list<string>, top: int, col: int}|null
     */
    public function layout(array $bounds, CaretVisibility $focused, Density $density): ?array
    {
        $this->box = null;
        if (!$this->open) {
            return null;
        }
        [$boundTop, $boundLeft, $boundBottom, $boundRight] = $bounds;
        $columns = $boundRight - $boundLeft;

        // On a compact screen the three boxed fields would eat the preview:
        // each takes its one-row form ({@see FieldBox::rowsFor()}). Hit-testing
        // recovers the height drawn from the box's own geometry
        // ({@see fieldHeight()}).
        $fieldRows = FieldBox::rowsFor($density);
        // Everything but the preview: the frame (4), its two tees, the footer,
        // and the three fields and the options band, each $fieldRows.
        $chrome = ModalFrame::CHROME_ROWS + 3 + (4 * $fieldRows);
        // The content decides the box until the user sizes it: the preview
        // shows what there is, up to its comfortable height and two rows
        // short of the bounds; a resized box keeps its size and pads.
        $preview = \max(1, \min(\count($this->displayRows), $boundBottom - $boundTop - 2 - $chrome, PopupMetrics::FIND_PREVIEW_ROWS));
        $visible = \array_slice($this->displayRows, $this->windowStart($preview), $preview);
        $place = $this->frame->place(
            $bounds,
            $this->boxWidth($columns, $visible, $fieldRows) + ModalFrame::CHROME_COLS,
            $chrome + $preview,
            WindowPlacement::UpperThird,
            PopupMetrics::FIND_MIN_WIDTH + ModalFrame::CHROME_COLS,
            $chrome + 1,
        );
        $maxPreview = $place->rows - $chrome;
        $windowStart = $this->windowStart($maxPreview);
        $visible = \array_slice($this->displayRows, $windowStart, $maxPreview);
        $width = $place->width - ModalFrame::CHROME_COLS;

        $fields = $this->headerRows($width, $focused, $fieldRows);
        // Box rows: title bar, pad, find, replace, options, mask, tee, then
        // the preview — each field $fieldRows tall (the sectioned-frame layout).
        $optionsIndex = ModalFrame::CHROME_ROWS_TOP + (2 * $fieldRows);
        $previewRows = [];
        foreach ($visible as $i => $row) {
            $selected = match ($windowStart + $i) {
                $this->selected => RowSelection::Selected,
                $this->hoveredRow => RowSelection::Hovered,
                default => RowSelection::Unselected,
            };
            if (null !== $row->filePath) {
                $previewRows[] = FindModalRows::fileHeader($row->filePath, $row->count, $width, $this->styles);

                continue;
            }
            $result = $this->results[$row->matchIndex];
            if ($this->inPreview()) {
                $excluded = $this->excluded[$row->matchIndex] ?? false;
                // A snapshot is never rewritten: shown as what the replace will do with it.
                $kept = ProjectSearch::inHistory($result['path']);
                $previewRows[] = FindModalRows::previewMatch(
                    $result,
                    $selected,
                    $excluded || $kept ? null : $this->replacementFor($result['text']),
                    $kept ? $this->translator->trans('(kept as saved)') : $this->translator->trans('(excluded)'),
                    $width,
                    $this->styles,
                    self::BOX_ZONE === $this->hovered && ($windowStart + $i) === $this->hoveredRow,
                );

                continue;
            }
            $previewRows[] = FindModalRows::match($result, $selected, $width, $this->styles);
        }
        if ([] === $visible) {
            $previewRows[] = FindModalRows::empty(
                match (true) {
                    '' === $this->query->value() => $this->translator->trans('type to search…'),
                    $this->patternInvalid() => $this->translator->trans('bad regex'),
                    default => $this->translator->trans('no results'),
                },
                $width,
                $this->styles,
            );
        }
        // A box the user made taller than the list pads it, rather than
        // shrinking back under the pointer.
        $previewRows = [...$previewRows, ...\array_fill(0, \max(0, $maxPreview - \count($previewRows)), value: '')];
        $previewIndex = ModalFrame::CHROME_ROWS_TOP + \count($fields) + 1; // + the tee above the preview
        $footerIndex = $previewIndex + \count($previewRows) + 1; // + the tee above the footer

        $hot = $this->frame->hot();
        $popup = [
            ModalFrame::titleBar($this->title.'  '.$this->statusText(), $place->width, $this->styles, $hot, closeButton: $this->closeButton),
            ...ModalFrame::wrapSections([$fields, $previewRows, [$this->footerRow($width)]], $width, $this->styles, $hot),
        ];
        $boxWidth = $place->width;
        [$startRow, $col] = [$place->top, $place->col];

        $this->box = new ModalBox(
            $startRow,
            $col,
            $boxWidth,
            \count($popup),
            headerRows: $previewIndex,
            windowStart: $windowStart,
            count: \count($visible),
            optionsRow: $startRow + $optionsIndex,
            footerRow: $startRow + $footerIndex,
            closeButton: $this->closeButton,
        );

        return ['rows' => $popup, 'top' => $startRow, 'col' => $col];
    }

    /**
     * The scrolling window's first display-row index. Sticky: it only moves as far
     * as needed to keep $selected visible (no recentering), so hovering a visible
     * row never shifts the list under the pointer.
     */
    private function windowStart(int $maxPreview): int
    {
        $count = \count($this->displayRows);
        if ($count <= $maxPreview) {
            return $this->windowStart = 0;
        }
        // Scrolling up onto a group's first match also reveals its file-header row.
        $top = $this->selected - (null !== ($this->displayRows[$this->selected - 1] ?? null)?->filePath ? 1 : 0);
        $start = \min($this->windowStart, $count - $maxPreview, $top);

        return $this->windowStart = \max($start, $this->selected - $maxPreview + 1, 0);
    }

    /**
     * @param list<\Porta\Widget\Support\DisplayRow> $visible
     */
    private function boxWidth(int $columns, array $visible, int $fieldRows): int
    {
        $status = $this->statusText();
        $width = \max(
            AnsiUtils::visibleWidth($this->title) + AnsiUtils::visibleWidth($status) + 10,
            AnsiUtils::visibleWidth($this->query->value()) + 9 + FieldBox::CHROME_COLS,
            PopupMetrics::FIND_MIN_WIDTH,
        ); // + 10: the frame's title-bar chrome
        // Room for the Replace hint beside a usable compact value: it carries
        // the replace count, so the box grows to seat it rather than drop it.
        $label = \max(\array_map(AnsiUtils::visibleWidth(...), $this->labels(1)));
        // The side column (Find window, scope) sits beside every field band,
        // and a query needs room to be read, not just to exist: twice a
        // box's minimum, beside the padded hint column of the compact form.
        $width = \max(
            $width,
            $this->optionsRowWidth($fieldRows),
            $this->footerRowWidth(),
            $label + 1 + (2 * FieldBox::MIN_BOXED) + 1 + AnsiUtils::visibleWidth($this->replaceHint()) + 1 + $this->sideWidth(),
        );
        foreach ($visible as $row) {
            $text = $row->filePath ?? $this->results[$row->matchIndex]['text'] ?? '';
            $width = \max($width, AnsiUtils::visibleWidth($text) + 8);
        }

        // Inner width; the frame adds a rail and a padding column each side.
        // A resized box replaces it ({@see WindowFrame}) — user intent wins
        // over the comfort cap, FIND_MAX_INNER.
        return \min($width, $columns - PopupMetrics::CENTERED_MARGIN, PopupMetrics::FIND_MAX_INNER);
    }

    /**
     * The fixed header rows below the frame's title bar, laid out as a form:
     * the query, replace, options and mask rows — each field boxed or compact
     * per $fieldRows — with a side column beside the fields: the Find window
     * button next to Find and the scope select next to Mask, a blank beside
     * Replace so the fields' rails stand in one column.
     *
     * @param positive-int $fieldRows
     *
     * @return list<string>
     */
    private function headerRows(int $width, CaretVisibility $focused, int $fieldRows): array
    {
        [$find, $replace, $mask] = $this->labels($fieldRows);
        [$findHint, $replaceHint, $maskHint] = $this->hints($fieldRows);
        $side = $this->sideWidthFor($width);
        $fieldWidth = \max(0, $width - $side - 1);
        $this->sideZones->clear();
        $this->sideZones->add('side', $fieldWidth + 1, $width);
        $toolbar = $this->styles->of(Role::Toolbar);
        $boxed = FieldBox::ROWS === $fieldRows;

        $findWindow = \array_map(
            $toolbar->apply(...),
            FieldBox::button($this->translator->trans('Find window'), FieldState::Idle, 'find_window' === $this->hovered, $side, $fieldRows, $this->styles, $boxed ? self::FIND_WINDOW_KEY : ''),
        );
        $scope = FieldBox::select(
            new FieldSpec($boxed ? $this->translator->trans('Scope') : '', trailing: $boxed ? self::SCOPE_KEY : '', surface: Role::Toolbar),
            $this->scopeLabel(),
            FieldState::Idle,
            $side,
            $fieldRows,
            $this->styles,
        );

        return [
            ...$this->beside($this->fieldRows(new FieldSpec($find, trailing: $findHint, surface: Role::Toolbar), $this->query, FindModalField::Query, $focused, $fieldWidth, $fieldRows), $findWindow),
            ...$this->beside(
                $this->fieldRows(new FieldSpec($replace, trailing: $replaceHint, surface: Role::Toolbar), $this->replace, FindModalField::Replace, $focused, $fieldWidth, $fieldRows),
                \array_fill(0, \max(1, $fieldRows), $toolbar->apply(AnsiText::blank($side))),
            ),
            ...$this->optionsRows($width, $fieldRows),
            ...$this->beside($this->fieldRows(new FieldSpec($mask, trailing: $maskHint, surface: Role::Toolbar), $this->mask, FindModalField::Mask, $focused, $fieldWidth, $fieldRows), $scope),
        ];
    }

    /**
     * A field band's rows with its side control beside them, a gutter between.
     *
     * @param list<string> $field
     * @param list<string> $side
     *
     * @return list<string>
     */
    private function beside(array $field, array $side): array
    {
        $gutter = $this->styles->of(Role::Toolbar)->apply(' ');

        return \array_map(static fn (string $left, string $right): string => $left.$gutter.$right, $field, $side);
    }

    /** The side column's natural width: the wider of the Find window button and the scope select, over every scope. */
    private function sideWidth(): int
    {
        return \max(FieldBox::controlWidth($this->translator->trans('Find window')), FieldBox::selectWidth($this->scopeLabels));
    }

    /**
     * The side column's width in a box $width wide: natural where it fits, and
     * never more than half the box beyond the button's own need — the
     * fields keep their room, and a long scope name elides inside its select
     * instead of squeezing the query to nothing.
     */
    private function sideWidthFor(int $width): int
    {
        return \min($this->sideWidth(), \max(FieldBox::controlWidth($this->translator->trans('Find window')), \intdiv($width, num2: 2)));
    }

    /**
     * The three fields' hints (Find has none). Compact, a hint follows its
     * field's closing rail, so they are padded to one width: every value gets
     * the same room, the rails line up in a column and the hints in another
     * — unpadded, each rail stopped where its own hint began. Boxed, each
     * hint sits in its own border and is left as it is.
     *
     * @return array{string, string, string}
     */
    private function hints(int $fieldRows): array
    {
        $hints = ['', $this->replaceHint(), $this->translator->trans('(Tab)')];

        return FieldBox::ROWS === $fieldRows ? $hints : self::toOneWidth($hints);
    }

    /** The Replace field's hint: what Alt+A will do, and to how many matches once previewing. */
    private function replaceHint(): string
    {
        return (
            $this->inPreview()
                ? $this->translator->trans('(Del exclude · Alt+A replace %count%)', ['%count%' => $this->keptCount()])
                : $this->translator->trans('(Tab · Alt+A)')
        );
    }

    /**
     * The three field labels. Compact, they sit on the rows beside their
     * values, so they are padded to one width and the rails line up in a
     * column, as a form's inputs do; boxed, each is its own box's legend.
     *
     * @return array{string, string, string}
     */
    private function labels(int $fieldRows): array
    {
        $labels = [$this->translator->trans('Find'), $this->translator->trans('Replace'), $this->translator->trans('Mask')];

        return FieldBox::ROWS === $fieldRows ? $labels : self::toOneWidth($labels);
    }

    /**
     * @param array{string, string, string} $texts
     *
     * @return array{string, string, string} each right-padded to the widest
     */
    private static function toOneWidth(array $texts): array
    {
        $width = \max(\array_map(AnsiUtils::visibleWidth(...), $texts));

        return [AnsiText::padRight($texts[0], $width), AnsiText::padRight($texts[1], $width), AnsiText::padRight($texts[2], $width)];
    }

    /**
     * One field's rows: it takes the keys when the modal is focused and it is
     * the active field — the one caret this frame carries.
     *
     * @return list<string>
     */
    private function fieldRows(FieldSpec $spec, TextField $field, FindModalField $which, CaretVisibility $focused, int $width, int $height): array
    {
        $active = CaretVisibility::Shown === $focused && $which === $this->activeField;
        $caret = $active ? CaretVisibility::Shown : CaretVisibility::Hidden;
        // A regex that does not compile finds nothing: the query says so in
        // its frame, as the find bar's does, rather than looking merely empty.
        $state = FindModalField::Query === $which && $this->patternInvalid() ? FieldState::Danger : FieldState::of($active);

        return FieldBox::field($spec, $field, $state, $caret, $width, $height, $this->styles);
    }

    /**
     * Whether the query, in regex mode, is a pattern that cannot compile —
     * the very one the search runs: with its Whole Word, and its typed line
     * breaks made a file's. The search then finds nothing, and says why.
     */
    private function patternInvalid(): bool
    {
        $word = true === $this->options['word'] ? WordMode::WholeWord : WordMode::Anywhere;

        return $this->options['regex'] && !SearchPattern::compiles(SearchPattern::forFiles($this->query->value(), MatchMode::Regex, $word, CaseMode::Sensitive));
    }

    /**
     * The field whose band holds a row $offset from the options row: Find
     * and Replace stacked above it, Mask below, each {@see fieldHeight()} tall.
     */
    private function fieldAt(ModalBox $box, int $offset): ?FindModalField
    {
        $height = self::fieldHeight($box);

        return match (true) {
            $offset >= (-2 * $height) && $offset < -$height => FindModalField::Query,
            $offset >= -$height && $offset < 0 => FindModalField::Replace,
            $offset >= $height && $offset < (2 * $height) => FindModalField::Mask,
            default => null,
        };
    }

    /** Whether $relRow falls in the options band, which is a field's height: a toggle answers on any of its rows. */
    private static function onOptions(ModalBox $box, int $relRow): bool
    {
        return $relRow >= $box->optionsRow && $relRow < ($box->optionsRow + self::fieldHeight($box));
    }

    /** One field's height as laid out: Find and Replace fill the rows between the frame's top chrome and the options band. */
    private static function fieldHeight(ModalBox $box): int
    {
        return \intdiv($box->optionsRow - $box->startRow - ModalFrame::CHROME_ROWS_TOP, num2: 2);
    }

    /** How many matches would be replaced (all minus the excluded). */
    private function keptCount(): int
    {
        $kept = 0;
        foreach ($this->results as $matchIndex => $result) {
            // Left out by hand, or a snapshot the replace keeps as saved.
            if (($this->excluded[$matchIndex] ?? false) || ProjectSearch::inHistory($result['path'])) {
                continue;
            }

            ++$kept;
        }

        return $kept;
    }

    private function statusText(): string
    {
        return $this->searching ? $this->translator->trans('searching…') : $this->translator->trans('%count% result|%count% results', ['%count%' => \count($this->results)]);
    }

    /**
     * The option tags in row order, name => glyph.
     *
     * One list, read by the row that draws them and by the width that has to
     * seat them — two copies of a fixed five-cell run is two things to get out
     * of step, and the duplication gate says so.
     *
     * @return array<string, string>
     */
    private function optionTags(): array
    {
        return ['regex' => '.*', 'case' => 'Aa', 'word' => '\\b', 'preserve' => 'Pc', 'tokens' => TokenScope::from($this->options['tokens'])->glyph()];
    }

    /**
     * The options row's natural width: the five tags.
     *
     * {@see boxWidth()} counts it because this row is the only one in the modal
     * that cannot shrink — a preview row elides its text and the query field
     * scrolls, but the tags are five fixed cells and the key hint is the whole
     * point of the row. Left out of the width it was, reliably, the row that
     * overflowed, and the row-wide truncate spent the overflow on the tail:
     * `(Alt+S)` rendered as `(Al…`, hiding the only thing that says how to
     * change the scope.
     */
    private function optionsRowWidth(int $fieldRows): int
    {
        $tags = 0;
        foreach ($this->optionTags() as $glyph) {
            $tags += FieldBox::toggleWidth($glyph, $fieldRows);
        }

        return 1 + $tags;
    }

    /** The scope the modal is currently searching. */
    private function scopeLabel(): string
    {
        return $this->scopeLabels[$this->scopeIndex] ?? $this->translator->trans('Whole Project');
    }

    /**
     * The option toggles' band, as tall as a field — boxed beside boxed
     * fields — and records their click zones, which span the band.
     *
     * @param positive-int $fieldRows
     *
     * @return list<string>
     */
    private function optionsRows(int $width, int $fieldRows): array
    {
        $this->optionZones->clear();
        $col = 1; // leading space
        $rows = \array_fill(0, $fieldRows, value: ' ');
        foreach ($this->optionTags() as $name => $glyph) {
            $w = FieldBox::toggleWidth($glyph, $fieldRows);
            $this->optionZones->add($name, $col, $col + $w);
            $col += $w;
            $on = 'tokens' === $name ? 'any' !== $this->options['tokens'] : true === $this->options[$name];
            foreach (FieldBox::toggle($glyph, OptionTagState::of($on, $name === $this->hovered), $fieldRows, $this->styles) as $i => $line) {
                $rows[$i] .= $line;
            }
        }

        return \array_map(fn (string $row): string => $this->styles->of(Role::Toolbar)->apply(AnsiText::truncate($row, $width, pad: true)), $rows);
    }

    /** The replacement column for a preview row (the raw text when no preview closure is wired). */
    private function replacementFor(string $old): string
    {
        return null !== $this->callbacks->previewReplacement ? ($this->callbacks->previewReplacement)($old, $this->replace->value()) : $old;
    }

    /**
     * The footer: a key legend, not a row of buttons — the Find window and the
     * scope are controls of their own now, beside the fields they belong to.
     * It still names their keys: a compact button has no border to carry one.
     */
    private function footerLegend(): string
    {
        // Esc is the title bar's to say, as on every modal; and Enter is ⏎ in
        // a hint strip, Alt+Enter included (ShortcutFormatter's dialect).
        return ' '.$this->translator->trans('⏎ open').' · Alt+⏎ '.$this->translator->trans('Find window').' · Alt+S '.$this->translator->trans('Scope');
    }

    /**
     * The footer's natural width, counted by {@see boxWidth()} for the reason
     * {@see optionsRowWidth()} is: a fixed row that cannot shrink is, left out
     * of the width, a row that silently truncates.
     */
    private function footerRowWidth(): int
    {
        return AnsiUtils::visibleWidth($this->footerLegend());
    }

    private function footerRow(int $width): string
    {
        return $this->styles->merge(Role::HeaderBar, Role::Dim)->apply(AnsiText::truncate($this->footerLegend(), $width, pad: true));
    }

    /**
     * The last composited box geometry (for mouse hit-testing and tests); the
     * options row sits at `windowTop() - 3`.
     */
    public function lastBox(): ?ModalBox
    {
        return $this->box;
    }

    /**
     * A left-click at editor-pane-relative coords: fields focus, option tags /
     * scope toggle, footer actions fire, preview rows jump (or toggle a match's
     * exclude checkbox), a click outside the box closes.
     */
    public function clickAt(int $relRow, int $relCol): bool
    {
        if (!$this->open) {
            return false;
        }
        $box = $this->box;
        $zone = null === $box ? WindowZone::Outside : $this->frame->press($box, $relRow, $relCol);
        if (null === $box || WindowZone::Close === $zone || WindowZone::Outside === $zone) {
            $this->fireClose();
        }
        // The content is clicked; the title bar or an edge arms a move or a resize.
        if (null !== $box && WindowZone::Content === $zone) {
            $this->clickContent($box, $relRow, $relCol);
        }

        return true;
    }

    /** A click on the box's content: a field band, an option tag, or a preview row. */
    private function clickContent(ModalBox $box, int $relRow, int $relCol): void
    {
        $innerCol = $box->innerCol($relCol);
        $field = $this->fieldAt($box, $relRow - $box->optionsRow);
        match (true) {
            null !== $field => $this->clickBand($field, null !== $this->sideZones->at($innerCol)),
            self::onOptions($box, $relRow) => $this->clickOption($innerCol),
            // The footer is a key legend: nothing on it to press.
            $relRow !== $box->footerRow && null !== ($index = $box->itemAt($relRow, $relCol)) => $this->clickRow($index, $innerCol),
            default => null,
        };
    }

    /** An option tag toggles its option. */
    private function clickOption(int $innerCol): void
    {
        $zone = $this->optionZones->at($innerCol);
        $option = null === $zone ? null : SearchOption::tryFrom($zone);
        if (null !== $option) {
            $this->fireToggle($option);
        }
    }

    /** A preview row: its exclude box toggles, anywhere else on it jumps. */
    private function clickRow(int $index, int $innerCol): void
    {
        $this->selected = $index;
        $this->inPreview() && $innerCol >= 2 && $innerCol < 5 ? $this->toggleExcludeSelected() : $this->jumpSelected();
    }

    /**
     * Continue (or finish, on release) whichever drag is armed — a move or a
     * resize, both {@see WindowFrame}'s; the next layout clamps the result.
     * False when nothing is armed, so the router chain falls through.
     */
    // @mago-expect lint:no-boolean-flag-parameter -- $release marks the drag's LAST move, not another action: the box still follows the pointer, then disarms.
    public function continueDragTo(int $relRow, int $relCol, bool $release): bool
    {
        if (!$this->frame->dragTo($relRow, $relCol, $release)) {
            return false;
        }
        ($this->invalidate)();

        return true;
    }

    /** A fresh press anywhere disarms a stale drag (the router's cancel sweep). */
    public function cancelDrag(): void
    {
        $this->frame->cancel();
    }

    /**
     * A click in a field band: on the side column it presses that band's
     * control — the Find window button, the scope select — elsewhere it
     * focuses the band's field. Beside Replace the side column is blank, so
     * the click focuses Replace.
     */
    private function clickBand(FindModalField $field, bool $side): void
    {
        match (true) {
            $side && FindModalField::Query === $field => $this->fireOpenInFindWindow(),
            $side && FindModalField::Mask === $field => $this->openScopeMenu(),
            default => $this->setActiveField($field),
        };
    }

    /** An option tag under the pointer says what it does, and its key ({@see FindModalTooltip}); screen coordinates, as hover's. */
    public function tooltipAt(int $row, int $col): ?Tooltip
    {
        $box = $this->open && null !== $this->box && self::onOptions($this->box, $row) ? $this->box : null;

        return null === $box
            ? null
            : FindModalTooltip::of(
                $this->optionZones,
                $box->innerCol($col),
                $box->optionsRow,
                self::fieldHeight($box),
                $box->col + 2,
                TokenScope::from($this->options['tokens']),
                self::KEYS,
                $this->translator,
            );
    }

    /**
     * Hover at editor-pane-relative coords: highlight the option tag / scope /
     * footer action or the preview row under the pointer. Returns whether the
     * highlight changed (so the caller only re-renders on a real move).
     */
    public function hoverAt(int $relRow, int $relCol): bool
    {
        if (!$this->open) {
            return false;
        }
        $box = $this->box;
        $closeChanged = $this->frame->hover($box, $relRow, $relCol);
        if ($closeChanged) {
            ($this->invalidate)();
        }
        $changed = match (true) {
            null !== $box && self::onOptions($box, $relRow) => $this->hoverZone($this->optionZones->at($box->innerCol($relCol))),
            // The button under the pointer.
            null !== $box && FindModalField::Query === $this->fieldAt($box, $relRow - $box->optionsRow) && null !== $this->sideZones->at($box->innerCol($relCol)) => $this->hoverZone('find_window'),
            default => $this->hoverPreview($box, $relRow, $relCol),
        };

        return $changed || $closeChanged;
    }

    /** The preview row under the pointer lights, and its exclude box: whether either changed. */
    private function hoverPreview(?ModalBox $box, int $relRow, int $relCol): bool
    {
        $index = $this->previewIndexAt($relRow);
        // File headers aren't pickable, so they don't light up.
        $row = null !== $index && null === $this->displayRows[$index]->filePath ? $index : null;
        // The box, where a click toggles rather than jumps (the click's own
        // columns), answers the pointer on its own: one more hover zone,
        // on the hovered row. Anywhere else drops the tags' and button's.
        $onBox = null !== $row && null !== $box && $this->inPreview() && $box->innerCol($relCol) >= 2 && $box->innerCol($relCol) < 5;
        $cleared = $this->hoverZone($onBox ? self::BOX_ZONE : null);
        $moved = $row !== $this->hoveredRow;
        if ($moved) {
            $this->hoveredRow = $row;
            ($this->invalidate)();
        }

        return $moved || $cleared;
    }

    /** Set the hovered zone; no-op returning false when unchanged, else re-renders. */
    /** The hover zone of the hovered preview row's box. */
    private const string BOX_ZONE = 'exclude_box';

    private function hoverZone(?string $name): bool
    {
        if ($name === $this->hovered) {
            return false;
        }
        $this->hovered = $name;
        ($this->invalidate)();

        return true;
    }

    /**
     * The display-row index at a screen row, or null if outside the preview
     * area. Deliberately NOT {@see ModalBox::itemAt}: hover arrives with no
     * column pre-gate (HoverRouter routes whole-screen moves while the modal
     * is open), and a pointer horizontally beside the box must still tint the
     * row at that height — itemAt's column guard would change that. clickAt
     * uses itemAt (its outside-click guard has already consumed off-box
     * columns).
     */
    private function previewIndexAt(int $relRow): ?int
    {
        $box = $this->box;
        $i = null === $box ? -1 : $relRow - $box->windowTop();

        return null === $box || $i < 0 || $i >= $box->count ? null : $box->windowStart + $i;
    }
}
