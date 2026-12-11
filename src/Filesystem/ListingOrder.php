<?php

declare(strict_types=1);

namespace Porta\Filesystem;

/**
 * A remote project's listings and its walk, numbered as they are asked: what
 * the walk says of a folder whose listing was asked after it, and has landed,
 * is older than what is here now — a file the server made a folder since is
 * not made a file again. And whether the walk, once a session, was asked;
 * and which listed folders the poll asks next, in turn.
 */
final class ListingOrder
{
    private int $asks = 0;
    private bool $walked = false;

    /** Whether the walk left something under a change of ours: asked again once none is queued. */
    private bool $again = false;

    /** @var array<int, list<string>> walk => what changes of ours were on their way to as it was asked, until it landed */
    private array $held = [];

    /** @var array<int, list<string>> walk => which of those were saves: its folder's next listing is enough */
    private array $saves = [];

    /** @var array<array-key, int> folder => the number of its listing that landed last */
    private array $landed = [];

    /** How many listings have landed: what landed after a moment is told by it. */
    private int $landings = 0;

    /** @var array<array-key, int> folder => {@see $landings} as its listing landed last */
    private array $landedAt = [];

    /** Where the poll's rotation through the folders listed goes on from. */
    private int $cursor = 0;

    /**
     * The next $batch of $folders, each poll on from where the last left
     * off: every folder listed in turn.
     *
     * @param list<string> $folders
     *
     * @return list<string>
     */
    public function rotation(array $folders, int $batch): array
    {
        $count = \count($folders);
        $next = [];
        for ($i = 0; $i < \min($count, $batch); ++$i) {
            $next[] = $folders[($this->cursor + $i) % $count];
        }
        $this->cursor += $batch;

        return $next;
    }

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
        return !$this->walked || ($this->again && 0 === $pending && [] === $this->held);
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
        $this->held = [];
        $this->saves = [];
    }

    /**
     * A walk asked now, while changes of ours are on their way to $held —
     * $saves of them saves: its number — a listing asked after it numbers
     * higher.
     *
     * @param list<string> $held
     * @param list<string> $saves
     */
    public function walk(array $held, array $saves): int
    {
        $this->held[++$this->asks] = $held;
        $this->saves[$this->asks] = $saves;

        return $this->asks;
    }

    /** The walk numbered $ask landed whole: another may be asked. */
    public function walkLanded(int $ask): void
    {
        unset($this->held[$ask], $this->saves[$ask]);
    }

    /**
     * Whether the walk $ask's $relative is at or under what a change of ours
     * was on its way to as it was asked — moved or removed, made or written
     * since, whatever chunk it lands in: left, and asked again, once nothing
     * of ours is queued and the walk has landed, for what is there then — a
     * move or a remove the server refuses leaves it there. A file saved
     * needs no second walk.
     */
    public function heldBack(string $relative, int $ask): bool
    {
        $held = $this->held[$ask] ?? [];
        $under = \array_any($held, static fn (string $path): bool => \str_starts_with($relative, $path.'/'));
        $at = \in_array($relative, $held, strict: true);
        $this->again = $this->again || $under || ($at && !\in_array($relative, $this->saves[$ask] ?? [], strict: true));

        return $under || $at;
    }

    /** The listing numbered $ask of $dir landed. */
    public function landed(string $dir, int $ask): void
    {
        $this->landed[$dir] = $ask;
        $this->landedAt[$dir] = ++$this->landings;
    }

    /** Now, in landings: {@see landedSince()} tells what landed after it. */
    public function landings(): int
    {
        return $this->landings;
    }

    /** Whether a listing of $dir — asked whenever — landed after $landing. */
    public function landedSince(string $dir, int $landing): bool
    {
        return ($this->landedAt[$dir] ?? 0) > $landing;
    }

    /** Whether a listing of $dir asked after $ask has landed. */
    public function newerThan(string $dir, int $ask): bool
    {
        return ($this->landed[$dir] ?? 0) > $ask;
    }
}
