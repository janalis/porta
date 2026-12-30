<?php

declare(strict_types=1);

namespace Porta\ReviewPlugin\Widget;

use Porta\DiffPlugin\Widget\PaneButton;
use Porta\GitPlugin\Widget\FileRow;
use Porta\I18n\Translator;
use Porta\ReviewPlugin\Model\ChangedFile;
use Porta\ReviewPlugin\Model\Changeset;
use Porta\ReviewPlugin\Model\FileGroup;
use Porta\ReviewPlugin\Model\Review;
use Porta\Support\AnsiText;
use Porta\Ui\Glyphs;
use Porta\Ui\ListNavigation;
use Porta\Ui\ListSelection;
use Porta\Ui\Role;
use Porta\Ui\Theme\Styles;
use Porta\Widget\HoverableList;
use Porta\Widget\PaneNavigationCallbacks;
use Porta\Widget\Render\HeaderRenderer;
use Porta\Widget\Render\MenuOverlayHost;
use Porta\Widget\Render\MenuOverlayHostTrait;
use Porta\Widget\Support\ArrowScrollTrait;
use Porta\Widget\Support\FillsPaneTrait;
use Porta\Widget\Support\HoverTrait;
use Porta\Widget\Support\PanelRowStyle;
use Porta\Widget\Support\PanelWidth;
use Symfony\Component\Tui\Ansi\AnsiUtils;
use Symfony\Component\Tui\Input\Key;
use Symfony\Component\Tui\Render\RenderContext;
use Symfony\Component\Tui\Widget\AbstractWidget;
use Symfony\Component\Tui\Widget\FocusableInterface;
use Symfony\Component\Tui\Widget\FocusableTrait;
use Symfony\Component\Tui\Widget\KeybindingsTrait;
use Symfony\Component\Tui\Widget\VerticallyExpandableInterface;

/**
 * The review view's left column: what is being reviewed, its conversation,
 * and every changed file under its folder — status, lines, open threads, and
 * a tick once viewed — in the order the pane beside it scrolls through them.
 * What it all adds up to stands at the bottom, where the screen has room.
 *
 * The entries are the conversation and the files; the folders and the thread
 * counts between them are stepped over. A key that is not the list's own goes
 * to the pane, which is always on the file selected here.
 */
final class ReviewListWidget extends AbstractWidget implements FocusableInterface, VerticallyExpandableInterface, HoverableList, MenuOverlayHost
{
    use ArrowScrollTrait;
    use HoverTrait;
    use MenuOverlayHostTrait;
    use FillsPaneTrait;
    use FocusableTrait;
    use KeybindingsTrait;
    use PaneNavigationCallbacks;
    use PanelRowStyle;
    use PanelWidth;

    /** The title and the status line above the entries. */
    private const int HEADER_ROWS = 2;

    /** Under this many rows the totals would cost the files too much of the column. */
    private const int ROWS_FOR_TOTALS = 18;

    /** The entry the conversation is — no file's path is empty. */
    public const string CONVERSATION = '';

    private ?Review $review = null;
    private ?Changeset $changeset = null;
    private string $status = '';

    /** @var list<string> the paths viewed */
    private array $viewed = [];

    /** @var list<array{path: ?string, file: ?ChangedFile, text: string}> an entry has a path; a folder or a thread count only text */
    private array $rows = [];

    private readonly ListSelection $list;

    /** How many rows of entries the last render had. */
    private int $page = 10;

    /** @var (\Closure(string): void)|null an entry was chosen: a path, or '' for the conversation */
    private ?\Closure $onSelect = null;

    /** @var (\Closure(): void)|null the list got the keys */
    private ?\Closure $onFocused = null;

    /** @var (\Closure(): void)|null an entry was picked, by Enter or a click, rather than passed over */
    private ?\Closure $onPick = null;

    /** @var (\Closure(string): void)|null a key that is not the list's */
    private ?\Closure $onKey = null;

    private ?PaneButton $button = null;

    public function __construct(
        private readonly Translator $translator,
        int $width = 40,
        ?Styles $styles = null,
    ) {
        $this->width = $width;
        $this->initStyles($styles);
        $this->addStyleClass('list'); // the theme's .list::selected(:focus) rules style the selection
        $this->list = new ListSelection();
    }

    /** @param \Closure(string): void $onSelect */
    public function onSelect(\Closure $onSelect): self
    {
        $this->onSelect = $onSelect;

        return $this;
    }

    /** @param \Closure(): void $onFocused */
    public function onFocused(\Closure $onFocused): self
    {
        $this->onFocused = $onFocused;

        return $this;
    }

    #[\Override]
    public function setFocused(bool $focused): static
    {
        $gained = $focused && !$this->focused;
        $this->focused = $focused;
        $this->invalidate();
        if ($gained) {
            $this->fire($this->onFocused);
        }

        return $this;
    }

    /** @param \Closure(): void $onPick */
    public function onPick(\Closure $onPick): self
    {
        $this->onPick = $onPick;

        return $this;
    }

    /** @param \Closure(string): void $onKey */
    public function onKey(\Closure $onKey): self
    {
        $this->onKey = $onKey;

        return $this;
    }

    /**
     * @param string       $status styled: which review or changeset this is, or why there is none
     * @param list<string> $viewed the paths viewed
     */
    public function show(?Review $review, ?Changeset $changeset, string $status, array $viewed): void
    {
        $selected = $this->selectedPath();
        $this->review = $review;
        $this->changeset = $changeset;
        $this->status = $status;
        $this->viewed = $viewed;
        $this->rows = $this->build();
        if (null === $selected || !$this->selectPath($selected)) {
            $this->list->select($this->firstEntry(0, step: 1) ?? 0);
        }
        $this->invalidate();
    }

    /** @param list<string> $viewed the paths viewed */
    public function markViewed(array $viewed): void
    {
        $this->viewed = $viewed;
        $this->invalidate();
    }

    /** A click on an entry selects and shows it; a folder, a count or the header is no target. */
    public function handleClick(int $relRow, int $relCol = 0): void
    {
        if (0 === $relRow) {
            $this->button?->press($relCol);
        }
        $index = $this->entryAt($relRow);
        if (null !== $index) {
            $this->list->select($index);
            $this->invalidate();
            $this->pick();
        }
    }

    /** Seat $button at the end of the title row. */
    public function seat(PaneButton $button): void
    {
        $this->button = $button;
    }

    /** Tint the title row's button under the pointer, at column $relCol of it or off it; whether it changed. */
    public function hoverButton(?int $relCol): bool
    {
        $changed = true === $this->button?->hover($relCol);
        if ($changed) {
            $this->invalidate();
        }

        return $changed;
    }

    /** Tint the entry under the pointer. */
    #[\Override]
    public function hoverRow(int $relRow): bool
    {
        return $this->setHovered($this->entryAt($relRow));
    }

    /** The index of the entry at widget row $relRow, or null when that is none. */
    private function entryAt(int $relRow): ?int
    {
        $index = $relRow < (self::HEADER_ROWS + $this->page) ? $this->list->rowIndexAt($relRow, \count($this->rows), self::HEADER_ROWS) : null;

        return null === $index || null === $this->rows[$index]['path'] ? null : $index;
    }

    /** The selected entry's path, '' for the conversation, null when the list is empty. */
    public function selectedPath(): ?string
    {
        return $this->rows[$this->list->selected()]['path'] ?? null;
    }

    /** Select an entry by its path; false when it is not listed. */
    public function selectPath(string $path): bool
    {
        $index = \array_find_key($this->rows, static fn (array $row): bool => $path === $row['path']);
        if (null !== $index) {
            $this->list->select($index);
            $this->invalidate();
        }

        return null !== $index;
    }

    /** @return list<array{path: ?string, file: ?ChangedFile, text: string}> */
    private function build(): array
    {
        $rows = [];
        if (null !== $this->review) {
            $rows[] = ['path' => self::CONVERSATION, 'file' => null, 'text' => $this->translator->trans('Conversation (%count%)', ['%count%' => \count($this->review->conversation)])];
        }
        $threads = $this->changeset?->byFile($this->review->threads ?? []) ?? [];
        $folder = '';
        foreach ($this->changeset->files ?? [] as $file) {
            if ($folder !== $file->folder()) {
                $folder = $file->folder();
                $rows[] = ['path' => null, 'file' => null, 'text' => $folder];
            }
            $rows[] = ['path' => $file->path, 'file' => $file, 'text' => ''];
            $open = 0;
            foreach ($threads[$file->path] ?? [] as $thread) {
                $open += $thread->resolved ? 0 : 1;
            }
            if ($open > 0) {
                $rows[] = ['path' => null, 'file' => $file, 'text' => Glyphs::COMMENT.' '.$open];
            }
        }

        return $rows;
    }

    /** The first entry from $from walking by $step, or null past the end. */
    private function firstEntry(int $from, int $step): ?int
    {
        for ($i = $from; $i >= 0 && $i < \count($this->rows); $i += $step) {
            if (null !== $this->rows[$i]['path']) {
                return $i;
            }
        }

        return null;
    }

    #[\Override]
    public function handleInput(string $data): void
    {
        $kb = $this->getKeybindings();
        $before = $this->list->selected();
        match (true) {
            $kb->matches($data, action: 'exit_view') => $this->fire($this->onExit),
            $kb->matches($data, action: 'focus_next_pane') => $this->fire($this->onFocusNext),
            ListNavigation::handleKey($data, $kb, $this->list, \count($this->rows), \max(1, $this->page - 1)) => $this->moved($before),
            $kb->matches($data, action: 'select') => $this->pick(),
            null !== $this->onKey => ($this->onKey)($data),
            default => null,
        };
    }

    /** The selection moved off $before: on to the entry it was heading for, or back at an end. */
    private function moved(int $before): void
    {
        $at = $this->list->selected();
        $direction = $at < $before ? -1 : 1;
        $this->list->select($this->firstEntry($at, $direction) ?? $this->firstEntry($at, -$direction) ?? $before);
        $this->invalidate();
        if ($before !== $this->list->selected()) {
            $this->choose();
        }
    }

    private function pick(): void
    {
        $this->choose();
        if (null !== $this->selectedPath()) {
            $this->fire($this->onPick);
        }
    }

    private function choose(): void
    {
        $path = $this->selectedPath();
        if (null !== $path && null !== $this->onSelect) {
            ($this->onSelect)($path);
        }
    }

    #[\Override]
    public function render(RenderContext $context): array
    {
        $width = $this->panelColumns($context);
        $rows = \max(self::HEADER_ROWS + 1, $context->getRows() > 0 ? $context->getRows() : 12);
        $button = $this->button?->render($width, $this->styles) ?? '';
        $title = null === $this->review ? $this->translator->trans('Review') : $this->translator->trans('Review (%count% open)', ['%count%' => $this->review->openCount()]);
        $lines = [
            HeaderRenderer::title($title, $width - AnsiUtils::visibleWidth($button), $this->styles, suffix: 'Esc').$button,
            AnsiText::truncate(' '.$this->status, $width, pad: true),
        ];
        $totals = $rows >= self::ROWS_FOR_TOTALS ? $this->totals($width) : [];
        $this->page = $rows - \count($lines) - \count($totals);
        $scroll = $this->list->follow($this->page);
        // The selection on the first row hides the folder it is under: said with it.
        if ($scroll > 0 && $this->list->isSelected($scroll) && null === $this->rows[$scroll - 1]['path']) {
            $this->list->scrollWindow(-1, \count($this->rows), $this->page);
            $scroll = $this->list->scroll();
        }
        for ($row = $scroll; $row < ($scroll + $this->page); ++$row) {
            $lines[] = $this->row($row, $width);
        }

        return [...$lines, ...$totals];
    }

    private function row(int $index, int $width): string
    {
        $row = $this->rows[$index] ?? ['path' => null, 'file' => null, 'text' => ''];
        $file = $row['file'];
        $said = AnsiText::oneLine($row['text']);
        $text = match (true) {
            null === $row['path'] && null === $file => $this->styles->of(Role::Dim)->apply($said), // a folder
            null === $row['path'] => '    '.$this->styles->of(Role::Hunk)->apply($said), // a file's open threads
            null === $file => $this->styles->of(Role::Bright)->apply($said),
            default => $this->file($file, $width - 1),
        };
        $text = AnsiText::truncate(' '.$text, $width, pad: true);
        $selected = $this->list->isSelected($index);

        return null === $row['path'] ? $text : $this->shadeRow($this->barred($text, $selected), $selected, $index === $this->hoveredIndex);
    }

    /** `✓ Cart.php  +5 -3 M`: the folder is above, so the name has the room. */
    private function file(ChangedFile $file, int $width): string
    {
        $viewed = \in_array($file->path, $this->viewed, strict: true);
        $mark = ($viewed ? $this->styles->of(Role::Added)->apply(Glyphs::CHECKBOX_MARK_ON) : ' ').' ';
        $detail = ChangedFile::UNCHANGED === $file->status ? '' : SectionPainter::counts($file, $this->styles);

        return $mark.FileRow::render(\basename($file->path), $file->status, $width - 2, $this->styles, null === $file->oldPath ? null : \basename($file->oldPath), $detail);
    }

    /** @return list<string> a rule's worth of air, then what was added and deleted, by group and in all */
    private function totals(int $width): array
    {
        if (null === $this->changeset || [] === $this->changeset->files) {
            return [];
        }
        $names = [
            [$this->translator->trans('Production'), FileGroup::Production],
            [$this->translator->trans('Test code'), FileGroup::Tests],
            [$this->translator->trans('Other'), FileGroup::Other],
            [$this->translator->trans('Total'), null],
        ];
        $column = \max(\array_map(static fn (array $name): int => AnsiUtils::visibleWidth($name[0]), $names));
        $lines = [AnsiText::blank($width)];
        foreach ($names as [$name, $group]) {
            [$added, $deleted] = $this->changeset->totals($group);
            $lines[] = AnsiText::truncate(
                ' '.$this->styles->of(null === $group ? Role::Bright : Role::Dim)->apply(AnsiText::padRight($name, $column)).'  '.$this->styles->of(Role::Added)->apply('+'.$added).' '
                    .$this->styles->of(Role::Deleted)->apply('-'.$deleted),
                $width,
                pad: true,
            );
        }

        return $lines;
    }

    /** @return array<string, string[]> */
    protected static function getDefaultKeybindings(): array
    {
        return [
            'move_up' => [Key::UP],
            'move_down' => [Key::DOWN],
            'page_up' => [Key::PAGE_UP],
            'page_down' => [Key::PAGE_DOWN],
            'select' => [Key::ENTER],
            'focus_next_pane' => [Key::TAB],
            'exit_view' => [Key::ESCAPE],
        ];
    }

    /** Menus, toasts and tooltips are composited at the column's own width, not the region's. */
    protected function overlayWidth(RenderContext $context): int
    {
        return $this->panelColumns($context);
    }
}
