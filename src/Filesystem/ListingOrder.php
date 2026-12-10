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

    /** @var array<array-key, int> folder => the number of its listing that landed last */
    private array $landed = [];

    /** A listing asked now: its number. */
    public function listing(): int
    {
        return ++$this->asks;
    }

    /** Whether the whole tree was asked for this session — and not lost with the link since. */
    public function walked(): bool
    {
        return $this->walked;
    }

    /** The walk is on its way, or about to be: not asked twice. */
    public function walking(): void
    {
        $this->walked = true;
    }

    /** The walk was lost with the link: asked again once it is back. */
    public function walkAgain(): void
    {
        $this->walked = false;
    }

    /** A walk asked now: a listing asked after it numbers higher. */
    public function walk(): int
    {
        return $this->asks;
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
