<?php

declare(strict_types=1);

namespace Porta\ReviewPlugin\View;

use Porta\ReviewPlugin\Model\Anchor;
use Porta\ReviewPlugin\Model\Review;
use Porta\ReviewPlugin\Model\Thread;

/**
 * Where the reply box's words go: into a thread, onto a line as a new thread,
 * or to the review itself — exactly one of the three.
 *
 * And of WHICH review: the one shown when the box was opened. Another may have
 * loaded since — a pull request where there was none — and words written to
 * oneself must not be posted there ({@see ReviewViewController}).
 */
final readonly class ReplyTarget
{
    private function __construct(
        public ?Thread $thread,
        public ?Anchor $anchor,
        /** the review's label; '' for one this comment would start */
        public string $review,
        /** its line is one of the file on disk, not of a commit under review */
        public bool $onDisk = true,
        /** the review whose commit the line is in, as it was then: a push since moves the line, and the forge follows it */
        public ?Review $read = null,
    ) {}

    public static function thread(Thread $thread, string $review, bool $onDisk): self
    {
        return new self($thread, null, $review, $onDisk);
    }

    /** A line of the file on disk, or of the commit of $read. */
    public static function line(Anchor $anchor, string $review, bool $onDisk, ?Review $read = null): self
    {
        return new self(null, $anchor, $review, $onDisk, $read);
    }

    public static function review(string $review): self
    {
        return new self(null, null, $review);
    }

    /** The same words for another review: onto the line, for the thread is not one of its own. */
    public function of(string $review): self
    {
        return new self(null, $this->anchor ?? $this->thread?->anchor, $review, $this->onDisk);
    }
}
