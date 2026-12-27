<?php

declare(strict_types=1);

namespace Porta\ReviewPlugin\Widget;

use Porta\DiffPlugin\Widget\DiffColumn;
use Porta\DiffPlugin\Widget\DiffViewRenderer;
use Porta\ReviewPlugin\Model\Thread;

/**
 * One terminal row of the changeset pane, as laid out and not yet drawn.
 *
 * @phpstan-import-type Row from DiffViewRenderer
 */
final readonly class ReviewRow
{
    /**
     * @param string                                                                         $text    markup, for the kinds that are text
     * @param array{kind: \Porta\DiffPlugin\DiffRowKind, hunk: int, line?: int, left?: int, right?: int}|null $diff    the diff row a Code row draws
     * @param int                                                                            $segment which of its screen rows, under soft wrap
     * @param bool                                                                           $stop    a hunk's first changed line: where next and previous hunk land
     */
    public function __construct(
        public RowKind $kind,
        public string $text = '',
        public ?Thread $thread = null,
        public ?array $diff = null,
        public int $segment = 0,
        public bool $stop = false,
    ) {}

    /** Which column of a side-by-side row $column stands for: itself, or the other where that side is empty. */
    public function column(DiffColumn $column): DiffColumn
    {
        $here = DiffColumn::Old === $column ? $this->diff['left'] ?? -1 : $this->diff['right'] ?? -1;

        return match (true) {
            $here >= 0 => $column,
            DiffColumn::Old === $column => DiffColumn::New,
            default => DiffColumn::Old,
        };
    }

    /** The index in its hunk of the line this row shows — in $column, side by side — or null when it shows none. */
    public function line(DiffColumn $column): ?int
    {
        return $this->diff['line'] ?? $this->diff[DiffColumn::Old === $this->column($column) ? 'left' : 'right'] ?? null;
    }
}
