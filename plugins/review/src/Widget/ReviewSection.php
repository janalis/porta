<?php

declare(strict_types=1);

namespace Porta\ReviewPlugin\Widget;

use Porta\DiffPlugin\Widget\DiffColumn;
use Porta\ReviewPlugin\Model\Anchor;
use Porta\ReviewPlugin\Model\ChangedFile;
use Porta\ReviewPlugin\Model\Comment;
use Porta\ReviewPlugin\Model\Side;
use Porta\ReviewPlugin\Model\Thread;

/**
 * One foldable part of the changeset pane: a changed file with its threads,
 * or — with no file — the review's own conversation.
 */
final readonly class ReviewSection
{
    /**
     * @param list<Thread>  $threads      the file's, in line order
     * @param list<Comment> $conversation the review's, when this is no file
     */
    public function __construct(
        public ?ChangedFile $file,
        public array $threads = [],
        public array $conversation = [],
        public bool $viewed = false,
        public bool $collapsed = false,
    ) {}

    /** The file's path; '' for the conversation, which no file is called. */
    public function path(): string
    {
        return $this->file->path ?? '';
    }

    /** Whether there is a change here to have viewed: not the conversation, nor a file shown only for its threads. */
    public function isChange(): bool
    {
        return null !== $this->file && ChangedFile::UNCHANGED !== $this->file->status;
    }

    /**
     * The line of the file a code row shows, which a comment on it goes to;
     * null for any other row. Side by side a row shows two: $column's, or the
     * other where that side is empty. A line both sides have is the new one's.
     */
    public function anchor(ReviewRow $row, DiffColumn $column = DiffColumn::New): ?Anchor
    {
        $index = $row->line($column);
        $line = null === $index || null === $row->diff ? null : $this->file?->diff->hunks[$row->diff['hunk']]->lines[$index] ?? null;
        if (null === $line) {
            return null;
        }
        $side = '-' === $line->origin ? Side::Old : Side::New;
        $number = Side::Old === $side ? $line->oldNo : $line->newNo;

        return null === $number ? null : new Anchor($this->path(), $number, $side, $line->text);
    }

    public function fold(bool $collapsed): self
    {
        return new self($this->file, $this->threads, $this->conversation, $this->viewed, $collapsed);
    }

    /** Read, and so folded away — or unread, and open again. */
    public function mark(bool $viewed): self
    {
        return new self($this->file, $this->threads, $this->conversation, $viewed, $viewed);
    }
}
