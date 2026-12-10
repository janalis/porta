<?php

declare(strict_types=1);

namespace Porta\Filesystem;

/**
 * A remote project's listings and its walk, numbered as they are asked: what
 * the walk says of a folder whose listing was asked after it, and has landed,
 * is older than what is here now — a file the server made a folder since is
 * not made a file again. And whether the walk, once a session, was asked.
 */
final class ListingOrder
{
    private int $asks = 0;
    private bool $walked = false;

    /** Whether the walk left something under a change of ours: asked again once none is queued. */
    private bool $again = false;

    /** @var list<string> what changes of ours were on their way to as the walk was asked */
    private array $held = [];

    /** @var array<array-key, int> folder => the number of its listing that landed last */
    private array $landed = [];

    /** A listing asked now: its number. */
    public function listing(): int
    {
        return ++$this->asks;
    }

    /**
     * Whether the whole tree is to be asked for now: not yet this session —
     * or lost with the link since — or, once $pending changes of ours are
     * all answered, again for what it left under one.
     */
    public function due(int $pending): bool
    {
        return !$this->walked || ($this->again && 0 === $pending);
    }

    /** The walk is on its way, or about to be: not asked twice. */
    public function walking(): void
    {
        $this->walked = true;
        $this->again = false;
    }

    /** The walk was lost with the link: asked again once it is back. */
    public function walkAgain(): void
    {
        $this->walked = false;
    }

    /**
     * A walk asked now, while changes of ours are on their way to $held: its
     * number — a listing asked after it numbers higher.
     *
     * @param list<string> $held
     */
    public function walk(array $held): int
    {
        $this->held = $held;

        return $this->asks;
    }

    /**
     * Whether the walk's $relative is at or under what a change of ours was
     * on its way to as it was asked — moved or removed, made or written
     * since, whatever chunk it lands in: left, and the walk asked again once
     * nothing of ours is queued, for what is there then.
     */
    public function heldBack(string $relative): bool
    {
        $held = \array_any($this->held, static fn (string $path): bool => null !== RemoteIndex::moved($relative, $path, $path));
        $this->again = $this->again || $held;

        return $held;
    }

    /** The listing numbered $ask of $dir landed. */
    public function landed(string $dir, int $ask): void
    {
        $this->landed[$dir] = $ask;
    }

    /** Whether a listing of $dir asked after $ask has landed. */
    public function newerThan(string $dir, int $ask): bool
    {
        return ($this->landed[$dir] ?? 0) > $ask;
    }
}
