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
    /** The change running, run once more by resume() — null when none is */
    private ?\Closure $running = null;
    /** Whether the change running waits for something to send it by: run again by resume() */
    private bool $held = false;
    /** How many waits are queued or running: no change of anyone's, not counted */
    private int $waits = 0;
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
        return \count($this->waiting) + (null === $this->running ? 0 : 1) - $this->waits;
    }

    /**
     * The change running has nothing to send it by yet: it waits, and every
     * change behind it, until resume() runs it again — let go, the server
     * would never have it, and its next listing would put back what it moved
     * or removed here.
     */
    public function hold(): void
    {
        $this->held = null !== $this->running;
    }

    /**
     * Every change queued from now on waits till resume() — in the order
     * queued, behind what was before it — and nothing is asked meanwhile.
     */
    public function wait(): void
    {
        $waited = false;
        ++$this->waits;
        $this->add([], function (\Closure $next) use (&$waited): void {
            $this->waits -= (int) $waited;
            $waited ? $next() : $this->hold();
            $waited = true;
        });
    }

    /** There is something to send by now: the change held is run again. */
    public function resume(): void
    {
        $again = $this->held ? $this->running : null;
        $this->held = false;
        $again?->__invoke();
    }

    /** Whether a change to $relative is waiting or running — what the server says of it now is about to be stale. */
    public function touches(string $relative): bool
    {
        return \array_key_exists($relative, $this->touched);
    }

    /**
     * Whether a waiting or running change of $relative, or of a folder it is
     * in, will still land — $dropped of its own, sent as nothing, not counted.
     */
    public function landsAt(string $relative, int $dropped): bool
    {
        return ($this->touched[$relative] ?? 0) > $dropped || $this->touchesAtOrAbove(RemotePaths::parent($relative));
    }

    /**
     * Whether a waiting or running change at or under $relative will still
     * land — $dropped of their own, path => how many go sent as nothing, not
     * counted.
     *
     * @param array<array-key, int> $dropped
     */
    public function landsUnder(string $relative, array $dropped): bool
    {
        return \array_any($this->touchedUnder($relative), fn (string $path): bool => $this->touched[$path] > ($dropped[$path] ?? 0));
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
        $change = null === $this->running ? \array_shift($this->waiting) : null;
        if (null === $change) {
            return;
        }
        $done = false;
        $next = function () use ($change, &$done): void {
            if ($done) {
                return;
            }
            $done = true;
            $this->running = null;
            foreach ($change['paths'] as $path) {
                $this->touched[$path] = ($this->touched[$path] ?? 1) - 1;
                if (0 === $this->touched[$path]) {
                    unset($this->touched[$path]);
                }
            }
            $this->next();
        };
        $this->running = static fn () => $change['run']($next);
        ($this->running)();
    }
}
