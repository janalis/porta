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
        $new = \array_values(\array_filter($named, fn (string $relative): bool => !$this->said($relative)));
        if (null !== $dir) {
            unset($this->said[$dir]); // what failed in it this time — one of ours in between wrote it here
        }
        foreach ($named as $relative) {
            $this->said[RemotePaths::parent($relative)][$relative] = true;
        }

        return $new;
    }

    /** Whether $relative was said not written, and is not over. */
    public function said(string $relative): bool
    {
        return null !== ($this->said[RemotePaths::parent($relative)][$relative] ?? null);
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

    /** $from moved here to $to — on the server too: what was said of it and under it is said there. */
    public function moved(string $from, string $to): void
    {
        $moved = [];
        foreach ($this->said as $names) {
            foreach (RemotePaths::paths($names) as $name) {
                $now = RemoteIndex::moved($name, $from, $to) ?? $name;
                $moved[RemotePaths::parent($now)][$now] = true;
            }
        }
        $this->said = $moved;
    }

    /** $relative, and all under it, gone, moved over or removed here: said again once it is back and fails. */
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
