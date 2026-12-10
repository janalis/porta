<?php

declare(strict_types=1);

namespace Porta\Filesystem;

/**
 * Changes on their way to a server, one at a time and in the order they were
 * made: a file cannot be uploaded into a directory whose creation has not
 * landed, nor renamed before it exists.
 *
 * A change is a closure handed a `$next` to call when the server has
 * answered; the queue moves on then, and only then. A second call of the
 * same `$next` is ignored, so a transport that answers twice cannot run the
 * queue twice.
 */
final class ChangeQueue
{
    /** @var list<array{paths: list<string>, run: \Closure(\Closure(): void): void}> */
    private array $waiting = [];
    private bool $running = false;
    /** @var array<string, int> how many queued or running changes touch each path */
    private array $touched = [];

    /**
     * @param list<string>                   $paths every path the change touches — a rename's both
     * @param \Closure(\Closure(): void): void $run
     */
    public function add(array $paths, \Closure $run): void
    {
        foreach ($paths as $path) {
            $this->touched[$path] = ($this->touched[$path] ?? 0) + 1;
        }
        $this->waiting[] = ['paths' => $paths, 'run' => $run];
        $this->next();
    }

    /** How many changes have not been answered yet. */
    public function pending(): int
    {
        return \count($this->waiting) + ($this->running ? 1 : 0);
    }

    /** Whether a change to $relative is waiting or running — what the server says of it now is about to be stale. */
    public function touches(string $relative): bool
    {
        return \array_key_exists($relative, $this->touched);
    }

    /**
     * Every path a waiting or running change touches.
     *
     * @return list<string>
     */
    public function touchedPaths(): array
    {
        return RemotePaths::paths($this->touched);
    }

    /**
     * Whether a waiting or running change touches $relative or a folder it
     * is in — made, moved or removed there: what the server says of it now
     * is not of what it is about to be.
     */
    public function touchesAtOrAbove(string $relative): bool
    {
        for ($at = $relative; '' !== $at; $at = RemotePaths::parent($at)) {
            if ($this->touches($at)) {
                return true;
            }
        }

        return false;
    }

    /**
     * The paths at or under $relative a waiting or running change touches —
     * a save's, a removal's, both of a rename's: whether one holds anything
     * is for the disk to say.
     *
     * @return list<string>
     */
    public function touchedUnder(string $relative): array
    {
        return \array_values(\array_filter(RemotePaths::paths($this->touched), static fn (string $path): bool => null !== RemoteIndex::moved($path, $relative, $relative)));
    }

    private function next(): void
    {
        $change = $this->running ? null : \array_shift($this->waiting);
        if (null === $change) {
            return;
        }
        $this->running = true;
        $done = false;
        $change['run'](function () use ($change, &$done): void {
            if ($done) {
                return;
            }
            $done = true;
            $this->running = false;
            foreach ($change['paths'] as $path) {
                $this->touched[$path] = ($this->touched[$path] ?? 1) - 1;
                if (0 === $this->touched[$path]) {
                    unset($this->touched[$path]);
                }
            }
            $this->next();
        });
    }
}
