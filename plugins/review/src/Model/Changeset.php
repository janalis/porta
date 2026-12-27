<?php

declare(strict_types=1);

namespace Porta\ReviewPlugin\Model;

/**
 * Everything one review is about: the files that changed, in the order they
 * are read — production code, then its tests, then the rest, folder by folder in each.
 *
 * Separate from {@see Review}, which is what people said about it: local
 * changes nobody has commented on yet are a changeset with no review.
 */
final readonly class Changeset
{
    /** @var list<ChangedFile> */
    public array $files;

    /**
     * @param string            $key   names it across sessions, for what is remembered about it
     * @param string            $title what it is, in words
     * @param list<ChangedFile> $files in any order
     * @param bool              $live  it shows the working copy, so an edit changes it — and a line of it can start a local review
     */
    public function __construct(
        public string $key,
        public string $title,
        array $files,
        public bool $live = false,
    ) {
        \usort($files, static fn (ChangedFile $a, ChangedFile $b): int => [$a->group->value, $a->folder(), $a->path] <=> [$b->group->value, $b->folder(), $b->path]);
        $this->files = $files;
    }

    public function file(string $path): ?ChangedFile
    {
        return \array_find($this->files, static fn (ChangedFile $file): bool => $path === $file->path);
    }

    /**
     * The same changeset with $files beside its own.
     *
     * @param list<ChangedFile> $files
     */
    public function with(array $files): self
    {
        return [] === $files ? $this : new self($this->key, $this->title, [...$this->files, ...$files], $this->live);
    }

    /** @return array{int, int} lines added and deleted, over one group or all of them */
    public function totals(?FileGroup $group = null): array
    {
        $files = null === $group ? $this->files : \array_filter($this->files, static fn (ChangedFile $file): bool => $group === $file->group);

        return [
            \array_sum(\array_map(static fn (ChangedFile $file): int => $file->added, $files)),
            \array_sum(\array_map(static fn (ChangedFile $file): int => $file->deleted, $files)),
        ];
    }
}
