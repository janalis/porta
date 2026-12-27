<?php

declare(strict_types=1);

namespace Porta\ReviewPlugin\Model;

use Porta\DiffPlugin\DiffDocument;

/**
 * One file of a {@see Changeset}: what happened to it, and its diff.
 *
 * A file the review only talks about — a thread on a line nobody changed — is
 * one too, with {@see UNCHANGED} for its status and the lines around the
 * conversation for its diff.
 */
final readonly class ChangedFile
{
    /** The status of a file that is here for its conversation alone. */
    public const string UNCHANGED = ' ';

    public int $added;
    public int $deleted;
    public FileGroup $group;

    /**
     * @param string      $status git's letter: A, M, D, R, C or T
     * @param string|null $oldPath where a renamed or copied file came from
     * @param string      $fingerprint of the diff: another one means the file changed again
     * @param bool        $omitted its content was too large to read; the diff is empty, the change is not
     */
    public function __construct(
        public string $path,
        public string $status,
        public DiffDocument $diff,
        public string $fingerprint = '',
        public ?string $oldPath = null,
        public bool $omitted = false,
    ) {
        $added = 0;
        $deleted = 0;
        foreach ($diff->hunks as $hunk) {
            foreach ($hunk->lines as $line) {
                $added += '+' === $line->origin ? 1 : 0;
                $deleted += '-' === $line->origin ? 1 : 0;
            }
        }
        $this->added = $added;
        $this->deleted = $deleted;
        $this->group = FileGroup::of($path);
    }

    /** Its folder with a slash after it; `./` for the project's own. */
    public function folder(): string
    {
        return \dirname($this->path).'/';
    }
}
