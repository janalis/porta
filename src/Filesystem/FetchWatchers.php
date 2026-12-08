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

    /**
     * A fetch of $relative ended: its asker is told — $then, its content
     * $here, or $failed — and whoever watches beside it.
     *
     * @param \Closure(): void       $then
     * @param (\Closure(): void)|null $failed
     */
    // @mago-expect lint:no-boolean-flag-parameter -- whether the content is here is the one fact a fetch ends with
    public function end(string $relative, bool $here, \Closure $then, ?\Closure $failed): void
    {
        // Taken first: one who asks again from $then or $failed waits for the next fetch, not this.
        $waiting = $this->waiting[$relative] ?? [];
        unset($this->waiting[$relative]);
        // Each told even when one before throws: taken, they would wait for nothing.
        $thrown = null;
        $tell = [$here ? $then : $failed ?? static function (): void {}, ...\array_map(static fn (\Closure $done): \Closure => static fn () => $done($here), $waiting)];
        foreach ($tell as $told) {
            try {
                $told();
            } catch (\Throwable $error) {
                $thrown ??= $error;
            }
        }
        if (null !== $thrown) {
            throw $thrown;
        }
    }
}
