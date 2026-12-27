<?php

declare(strict_types=1);

namespace Porta\ReviewPlugin\Widget;

/** What one row of the changeset pane is. */
enum RowKind
{
    /** A file's own bar — its path, its counts, its Viewed box — or the conversation's. */
    case Header;
    /** Lines nobody changed, left out between two hunks. */
    case Gap;
    case Code;
    /** A row of a conversation: a thread under its line, or the review's own. */
    case Talk;
    /** A sentence where a file has no lines to show. */
    case Note;
    case Blank;
}
