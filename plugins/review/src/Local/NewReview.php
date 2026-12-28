<?php

declare(strict_types=1);

namespace Porta\ReviewPlugin\Local;

use Porta\ReviewPlugin\Model\Anchor;
use Porta\ReviewPlugin\Source\Sources;

/**
 * The first comment on local changes nobody has reviewed yet: it starts a
 * local review named after its author, the one `porta review list` reads, and
 * makes it the review shown.
 */
final readonly class NewReview
{
    /** @param \Closure(): string $author */
    public function __construct(
        private LocalReviews $reviews,
        private Sources $sources,
        private \Closure $author,
    ) {}

    /** Write $body on $anchor's line — or to the review itself, given none; null once written, else why not. */
    public function start(?Anchor $anchor, string $body): ?string
    {
        $author = ($this->author)();
        $id = LocalReviews::nameFor($author);
        $written = null === $anchor ? $this->reviews->append($id, LocalReviews::CONVERSATION, $author, $body) : null !== $this->reviews->open($id, $anchor, $author, $body);
        if ($written) {
            $this->sources->picked = $id;
            $this->sources->pull = null;
        }

        return $written ? null : 'Could not write the comment';
    }
}
