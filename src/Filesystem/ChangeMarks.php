<?php

declare(strict_types=1);

namespace Porta\Filesystem;

/**
 * Each change of ours to a remote project numbered — as it is queued, and
 * again as the server answers it — and each path it touched, and the folder
 * holding it, marked with that number. What was asked of the server carries
 * the number it was asked at: an answer that lands after a change of ours
 * there describes a server that is gone.
 *
 * A listing that started before a change of ours in its folder put a renamed
 * file back as an empty placeholder and dropped its new name, blanking the
 * open buffer, whose next save then sent the blank over the real file: such
 * a listing is dropped, and the folder listed again ({@see changedSince()}).
 * A fetch, a conflict's look at the server, a refusal answered for a path
 * moved or removed since — or under a folder that was — brought the old
 * name back, or kept a refusal under a path that is gone ({@see overtaken()}).
 */
final class ChangeMarks
{
    private int $count = 0;

    /** @var array<array-key, int> path or folder => the number of the last change of ours there */
    private array $changedAt = [];

    /** @var array<array-key, int> path => the number of the last change of ours to that path itself, its folder not counted */
    private array $touchedAt = [];

    /**
     * Number a change of ours, and mark each path it touches and the folder
     * holding it with that number.
     *
     * @param list<string> $relatives
     */
    public function mark(array $relatives): void
    {
        ++$this->count;
        foreach ($relatives as $relative) {
            $this->changedAt[$relative] = $this->count;
            $this->touchedAt[$relative] = $this->count;
            $this->changedAt[self::parent($relative)] = $this->count;
        }
    }

    /** The number of the last change of ours: what is asked now carries it. */
    public function count(): int
    {
        return $this->count;
    }

    /** @return array<array-key, int> path => the number of the last change of ours to that path itself */
    public function touched(): array
    {
        return $this->touchedAt;
    }

    /** Whether $relative, or the folder holding it, saw a change of ours after number $asked. */
    public function changedSince(string $relative, int $asked): bool
    {
        return \max($this->changedAt[$relative] ?? 0, $this->changedAt[self::parent($relative)] ?? 0) > $asked;
    }

    /**
     * Whether $relative itself, or a folder above it, was changed by us after
     * number $asked — written, moved or removed: an answer about it asked
     * before is about what is no longer there. One beside it in its folder
     * does not count.
     */
    public function overtaken(string $relative, int $asked): bool
    {
        $segments = \explode('/', $relative);
        $paths = \array_map(static fn (int $length): string => \implode('/', \array_slice($segments, offset: 0, length: $length)), \range(1, \count($segments)));

        return \array_any($paths, fn (string $path): bool => ($this->touchedAt[$path] ?? 0) > $asked);
    }

    private static function parent(string $relative): string
    {
        $slash = \strrpos($relative, needle: '/');

        return false === $slash ? '' : \substr($relative, offset: 0, length: $slash);
    }
}
