<?php

declare(strict_types=1);

namespace Porta\ReviewPlugin\Source;

use Porta\GitPlugin\Process\GitProcessRunner;
use Porta\ReviewPlugin\Model\ChangedFile;
use Porta\ReviewPlugin\Model\Changeset;
use Porta\Support\Files;
use Porta\Support\JsonFile;
use Symfony\Component\Filesystem\Filesystem;

/**
 * Which files of which changeset the user has read, kept between runs.
 *
 * A mark holds the file's diff as it was — its fingerprint — so a file that
 * changes again is unread again, with nobody having to clear anything. Read
 * from disk each time rather than held: two windows on one project share it.
 *
 * The marks are the user's, never the repository's: a branch that commits this
 * file would show its own changes as read. One git tracks — under any case, on
 * a disk that ignores it, or behind a link — is neither believed nor written.
 */
final class ViewedFiles
{
    public const string FILE = '.porta/review-viewed.json';

    /** Changesets remembered; the ones marked longest ago are forgotten first. */
    private const int REMEMBERED = 50;

    /** Whether the file is known not to be the repository's; not until {@see check()} has asked. */
    private bool $ours = false;

    public function __construct(
        private readonly string $root,
        private readonly GitProcessRunner $git,
        private readonly Filesystem $files = new Filesystem(),
    ) {}

    /**
     * Ask git whose the file is, then call $then: again at every load, for a
     * branch switched to may bring one.
     *
     * @param \Closure(): void $then
     */
    public function check(\Closure $then): void
    {
        $this->git->runStatus(['--no-literal-pathspecs', '--icase-pathspecs', 'ls-files', '--', self::FILE], function (int $code, string $tracked) use ($then): void {
            // Behind a link git answers for the link, not for what it leads to.
            $this->ours = 0 === $code && '' === $tracked && !Files::throughLink($this->root, $this->path());
            $then();
        });
    }

    /** @return list<string> the paths of $changeset read as they are now */
    public function of(Changeset $changeset): array
    {
        $marks = $this->ours ? $this->read()[$changeset->key] ?? [] : [];

        return \array_values(\array_map(
            static fn (ChangedFile $file): string => $file->path,
            \array_filter($changeset->files, static fn (ChangedFile $file): bool => $file->fingerprint === ($marks[$file->path] ?? null)),
        ));
    }

    /** Remember $file as read, or no longer; false when it could not be written. */
    // @mago-expect lint:no-boolean-flag-parameter -- the bool IS the mark.
    public function mark(Changeset $changeset, ChangedFile $file, bool $viewed): bool
    {
        if (!$this->ours) {
            return false;
        }
        $all = $this->read();
        $marks = $all[$changeset->key] ?? [];
        unset($all[$changeset->key], $marks[$file->path]);
        if ($viewed) {
            $marks[$file->path] = $file->fingerprint;
        }
        if ([] !== $marks) {
            $all[$changeset->key] = $marks;
        }

        return JsonFile::writeInProject($this->files, $this->root, $this->path(), \array_slice($all, -self::REMEMBERED, preserve_keys: true));
    }

    private function path(): string
    {
        return $this->root.'/'.self::FILE;
    }

    /** @return array<array-key, array<array-key, string>> by changeset, then by path: the fingerprint read */
    private function read(): array
    {
        return \array_map(
            static fn (array $marks): array => \array_filter($marks, \is_string(...)),
            \array_filter(JsonFile::read($this->path()) ?? [], \is_array(...)),
        );
    }
}
