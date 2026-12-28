<?php

declare(strict_types=1);

namespace Porta\ReviewPlugin\Widget;

use Porta\ReviewPlugin\Model\Thread;
use Porta\Ui\ListSelection;

/**
 * Every file of a changeset as one column of rows, and the caret in it.
 *
 * What is kept for all of them is how tall each is; the rows themselves are
 * laid out for the sections near the caret or the screen, and again when they
 * come back. The caret and the window are one {@see ListSelection} over the
 * whole column. Whatever changes the rows under it — another width, a thread
 * more, a file folded — the caret stays on what it was on, and that where it
 * was on the screen.
 */
final class ChangesetScroll
{
    /** Sections whose rows are kept. */
    private const int KEPT = 32;

    /** How many rows the screen shows. */
    private int $page = 20;

    /** @var list<ReviewSection> */
    private array $sections = [];

    /** @var array<int, int> how many rows each section takes; one not measured yet is missing */
    private array $heights = [];

    /** @var list<int> each section's first row, and one past the last at the end */
    private array $tops = [0];

    /** @var array<int, non-empty-list<ReviewRow>> by section, the one asked for longest ago first */
    private array $rows = [];

    public function __construct(
        private SectionLayout $layout,
        public readonly ListSelection $list = new ListSelection(),
    ) {}

    /** @return list<ReviewSection> */
    public function sections(): array
    {
        return $this->sections;
    }

    /** @param list<ReviewSection> $sections */
    public function fill(array $sections): void
    {
        $this->keepingPlace(function () use ($sections): void {
            $this->sections = $sections;
            $this->heights = [];
        });
    }

    /** The same sections in rows of another shape: another width, wrapped, side by side. */
    public function shape(SectionLayout $layout): void
    {
        $this->keepingPlace(function () use ($layout): void {
            $this->layout = $layout;
            $this->heights = [];
        });
    }

    /** One section folded, opened or marked. */
    public function replace(int $index, ReviewSection $section): void
    {
        $this->keepingPlace(function () use ($index, $section): void {
            $this->sections = [...\array_slice($this->sections, offset: 0, length: $index), $section, ...\array_slice($this->sections, $index + 1)];
            unset($this->heights[$index]); // the others are as tall as they were
        });
    }

    /** The first row on a screen of $page rows with the caret on it, and none left blank while there are rows above. */
    public function window(int $page): int
    {
        $this->page = $page;
        $this->by(0);

        return $this->list->follow($page);
    }

    /** Scroll $rows down, or up; the caret comes along once it would leave the screen. */
    public function by(int $rows): void
    {
        $this->list->scrollWindow($rows, $this->count(), $this->page);
    }

    public function page(): int
    {
        return $this->page;
    }

    public function count(): int
    {
        return $this->tops[\count($this->sections)];
    }

    /**
     * The section row $row is in, and how far down it; null past the last row.
     *
     * @return array{section: int, row: int}|null
     */
    public function at(int $row): ?array
    {
        if ($row < 0 || $row >= $this->count()) {
            return null;
        }
        $low = 0;
        $high = \count($this->sections) - 1;
        while ($low < $high) {
            $middle = \intdiv($low + $high + 1, num2: 2);
            if ($this->tops[$middle] <= $row) {
                $low = $middle;

                continue;
            }
            $high = $middle - 1;
        }

        return ['section' => $low, 'row' => $row - $this->tops[$low]];
    }

    /** Row $row itself, when there is one. */
    public function row(int $row): ?ReviewRow
    {
        $at = $this->at($row);

        return null === $at ? null : $this->rowsOf($at['section'])[$at['row']] ?? null;
    }

    /** The section the caret is in, or null when there are none. */
    public function current(): ?int
    {
        return $this->at($this->list->selected())['section'] ?? null;
    }

    public function indexOf(string $path): ?int
    {
        return \array_find_key($this->sections, static fn (ReviewSection $section): bool => $path === $section->path());
    }

    /** Put the caret on section $index's header, and that at the top of the screen. */
    public function toSection(int $index): void
    {
        $this->jump($this->tops[$index], above: 0);
    }

    /** Put the caret on thread $id, opening the file it is in; false when it is not shown. */
    public function toThread(string $id): bool
    {
        $index = \array_find_key($this->sections, static fn (ReviewSection $s): bool => \array_any($s->threads, static fn (Thread $t): bool => $id === $t->id));
        if (null === $index) {
            return false;
        }
        if ($this->sections[$index]->collapsed) {
            $this->replace($index, $this->sections[$index]->fold(collapsed: false));
        }
        $row = \array_find_key($this->rowsOf($index), static fn (ReviewRow $row): bool => $id === $row->thread?->id);
        // The line it is on, and a few before it, in sight above.
        $this->jump($this->tops[$index] + (int) $row, above: 4);

        return true;
    }

    /**
     * Put the caret on the conversation after the one it is in, or after where
     * it stands (before, with $step -1), opening the file that is in; stays put past the last.
     */
    public function toNextThread(int $step): void
    {
        $at = $this->at($this->list->selected());
        if (null === $at) {
            return;
        }
        $here = $this->row($this->list->selected())?->thread?->id;
        $from = $at['row'];
        for ($index = $at['section']; $index >= 0 && $index < \count($this->sections); $index += $step) {
            $section = $this->sections[$index];
            $rows = $section->collapsed ? $this->layout->rows($section->fold(collapsed: false)) : $this->rowsOf($index);
            $ahead = $step > 0 ? \array_slice($rows, null === $from ? 0 : $from + 1) : \array_reverse(\array_slice($rows, offset: 0, length: $from));
            $next = \array_find($ahead, static fn (ReviewRow $row): bool => null !== $row->thread && $here !== $row->thread->id)?->thread;
            if (null !== $next) {
                $this->toThread($next->id);

                return;
            }
            $from = null;
        }
    }

    /**
     * Put the caret on the first changed line of the hunk after it (or before,
     * with $step -1), in whichever open file that is; stays put past the last.
     */
    public function toHunk(int $step): void
    {
        $at = $this->at($this->list->selected());
        if (null === $at) {
            return;
        }
        $from = $at['row'];
        for ($index = $at['section']; $index >= 0 && $index < \count($this->sections); $index += $step) {
            $stops = \array_keys(\array_filter($this->rowsOf($index), static fn (ReviewRow $row): bool => $row->stop));
            $found = $step > 0
                ? \array_find($stops, static fn (int $row): bool => null === $from || $row > $from)
                : \array_find(\array_reverse($stops), static fn (int $row): bool => null === $from || $row < $from);
            if (null !== $found) {
                $this->jump($this->tops[$index] + $found, above: 3);

                return;
            }
            $from = null;
        }
    }

    /** Caret to $row: where it is when that is on the screen, else $above rows from the top. */
    private function jump(int $row, int $above): void
    {
        $scroll = $this->list->scroll();
        if (0 === $above || $row < $scroll || $row >= ($scroll + $this->page)) {
            $this->by($row - $above - $scroll);
        }
        $this->list->select($row);
    }

    /** @return non-empty-list<ReviewRow> */
    private function rowsOf(int $index): array
    {
        $rows = $this->rows[$index] ?? $this->layout->rows($this->sections[$index]);
        unset($this->rows[$index]);
        $this->rows[$index] = $rows;
        if (\count($this->rows) > self::KEPT) {
            unset($this->rows[\array_key_first($this->rows)]);
        }

        return $rows;
    }

    /** Run $change, which leaves other rows behind, and find the caret's place among them again. */
    private function keepingPlace(\Closure $change): void
    {
        $at = $this->at($this->list->selected());
        $was = null === $at ? null : $this->sections[$at['section']];
        $before = null === $at ? [] : $this->rowsOf($at['section']);
        $into = $at['row'] ?? 0;
        $down = $this->list->selected() - $this->list->scroll();

        $change();
        // Any of them may be of other sections by now, or of another shape.
        $this->rows = [];
        $this->tops = [0];
        $top = 0;
        foreach ($this->sections as $i => $each) {
            $this->heights[$i] ??= $each->collapsed ? 1 : \count($this->layout->rows($each));
            $top += $this->heights[$i];
            $this->tops[] = $top;
        }

        $index = null === $was ? null : $this->indexOf($was->path());
        if (null !== $was && null !== $index) {
            $row = $this->tops[$index] + self::find($before, $into, $was, $this->rowsOf($index), $this->sections[$index]);
            $this->by($row - $down - $this->list->scroll());
            $this->list->select($row);
        }
        $this->list->clamp($this->count());
    }

    /**
     * Where row $row of $before is in $after: the same row of the same thread,
     * the same line of the file, or as far down as it was.
     *
     * @param non-empty-list<ReviewRow>|array{} $before
     * @param non-empty-list<ReviewRow>         $after
     */
    private static function find(array $before, int $row, ReviewSection $was, array $after, ReviewSection $is): int
    {
        $there = $before[$row] ?? null;
        $thread = $there?->thread?->id;
        $line = null === $there ? null : $was->anchor($there);
        $same = match (true) {
            null !== $thread => static fn (ReviewRow $other): bool => $thread === $other->thread?->id,
            null !== $line => static fn (ReviewRow $other): bool => $line->line === $is->anchor($other)?->line && $line->side === $is->anchor($other)?->side,
            default => static fn (ReviewRow $other): bool => false,
        };
        $found = \array_find_key($after, $same);
        // As far into the thread as it was; a line's first row, when it takes several.
        $into = null === $thread ? 0 : $row - (int) \array_find_key($before, $same);

        return \min(\count($after) - 1, null === $found ? $row : $found + $into);
    }
}
