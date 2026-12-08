<?php

declare(strict_types=1);

namespace Porta\Filesystem;

/**
 * Who else waits for a remote file's fetch — a tool's handler beside the tab
 * the user is opening — each told how it ended. A fetch in flight answers its
 * LATEST asker only, so that one re-asked with itself (a Replace All waiting
 * on every file) runs once: a watcher asks beside it, never in its place.
 */
final class FetchWatchers
{
    /** @var array<array-key, list<\Closure(bool): void>> by project-relative path */
    private array $waiting = [];

    /** @param \Closure(bool): void $done */
    public function add(string $relative, \Closure $done): void
    {
        $this->waiting[$relative][] = $done;
    }

    /** Tell whoever waits for $relative whether its content is $here. */
    public function answer(string $relative, bool $here): void
    {
        $waiting = $this->waiting[$relative] ?? [];
        unset($this->waiting[$relative]);
        \array_map(static fn (\Closure $done) => $done($here), $waiting);
    }
}
