<?php

declare(strict_types=1);

namespace Porta\ReviewPlugin\Model;

/** What a {@see Target} names. */
enum TargetKind: string
{
    /** Nothing in particular: the branch's review, else its local changes, else its last commit. */
    case Automatic = 'auto';
    /** What is not committed, though the branch has a review. */
    case Local = 'local';
    case Commit = 'commit';
    case Branch = 'branch';
    case Pull = 'pull';
}
