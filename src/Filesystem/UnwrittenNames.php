<?php

declare(strict_types=1);

namespace Porta\Filesystem;

/**
 * What a remote project's listings, or its walk, could not write here, as
 * said: a folder's entry is what the latest listing of it could not write.
 * A listing that writes a name, or no longer lists it, ends it; so does
 * the name landing by any way, or its folder going, moving or removed here.
 * Said once, not by every poll that fails it again.
 */
final class UnwrittenNames
{
    /** @var array<array-key, array<array-key, true>> folder => what could not be written in it, said */
    private array $said = [];

    /**
     * $named could not be written — what $dir's listing, when one, failed in
     * it this time: those of them not said yet, to say. All are said now.
     *
     * @param list<string> $named
     *
     * @return list<string>
     */
    public function say(array $named, ?string $dir): array
    {
        $new = \array_values(\array_filter($named, fn (string $relative): bool => null === ($this->said[RemotePaths::parent($relative)][$relative] ?? null)));
        if (null !== $dir) {
            unset($this->said[$dir]); // what failed in it this time — one of ours in between wrote it here
        }
        foreach ($named as $relative) {
            $this->said[RemotePaths::parent($relative)][$relative] = true;
        }

        return $new;
    }

    /** Whether $relative is said: a name the server has, which could not be written here. */
    public function has(string $relative): bool
    {
        return \array_key_exists($relative, $this->said[RemotePaths::parent($relative)] ?? []);
    }

    /** $relative alone, written here: no longer said — an entry it leaves empty goes with it. */
    public function unsay(string $relative): void
    {
        $parent = RemotePaths::parent($relative);
        unset($this->said[$parent][$relative]);
        if (\array_key_exists($parent, $this->said) && [] === $this->said[$parent]) {
            unset($this->said[$parent]); // no entry kept empty: no pass over all of them to prune
        }
    }

    /** $relative, and all under it, gone, moved or removed here: said again once it is back and fails. */
    public function forget(string $relative): void
    {
        $this->said = RemotePaths::without($this->said, $relative);
        $this->unsay($relative);
    }

    /**
     * What was said under each of $relatives — not the names themselves:
     * one left standing fails again, and is not said again each listing.
     *
     * @param list<string> $relatives
     */
    public function forgetUnder(array $relatives): void
    {
        $this->said = RemotePaths::withoutEach($this->said, $relatives);
    }
}
