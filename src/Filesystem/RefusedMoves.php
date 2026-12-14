<?php

declare(strict_types=1);

namespace Porta\Filesystem;

/**
 * Where the server has what is here under another name: a move it refused was
 * made here and not there, so the name it landed at here is someone else's
 * there, or nothing. Unasked, what was done next with the file here was done
 * to theirs — removed with it, renamed with it, moved over.
 *
 * Told and asked as the server answers, in the order of the queue and by the
 * names changes were sent under, never as a change is queued: one queued
 * behind a move still on its way does not know yet whether that move is
 * refused. Told only once the server answered yes: a change whose link was
 * lost is tried again, and asks again.
 *
 * A name a refused move left, or found taken, is nobody's here till it was
 * shown: a listing landed the file, or what is in the folder, or lacks the
 * name — or an upload of ours landed there. Not for a make of it, which says
 * yes to a folder that is there, nor its name in the listing of the folder
 * above, nor a removal refused.
 */
final class RefusedMoves
{
    /** @var array<array-key, string|null> path here => the server's name for it, its own where a folder above it is elsewhere; null where it has none, or where what it has there is not here: what a refused move left, or found, at a name nothing landed at since */
    private array $there = [];

    /**
     * $source moved to $target, sent from where the server has it. Onto a
     * name it was $seen to hold it is replaced, but not where what it holds
     * there is not what was here ({@see RemotePaths::move()}). Back where the
     * server has it still, there is nothing to send. A folder elsewhere whose
     * content here and there parted since is not moved on: whole, it would
     * leave behind, bring back or take away what parted. $settled is told
     * when what an earlier move left elsewhere is where it is here again.
     * Refused, it may have been made all the same, its answer lost with the
     * link: $stamp, of the file moved, tells ({@see unlessMade()}).
     *
     * @param \Closure(): void $settled
     *
     * @return \Closure(RemoteTransport, \Closure(?string): void): void
     */
    public function move(string $source, string $target, bool $seen, ?RemoteStamp $stamp, \Closure $settled): \Closure
    {
        $tried = false;

        return function (RemoteTransport $transport, \Closure $answered) use ($source, $target, $seen, $stamp, $settled, &$tried): void {
            $from = $this->at($source);
            $done = function (?string $why) use ($source, $from, $target, $settled, $answered): void {
                if (null === $why) {
                    $this->moved($source, (string) $from, $target);
                    $from === $source ? null : $settled();
                }
                $answered($why);
            };
            $onto = $seen && !$this->hides($target);
            $again = $tried && !$onto; // what is there now was not there before
            $tried = true;
            match (true) {
                null === $from => $done(self::onlyHere($source)),
                $from !== $source && $this->parted($source) => $done($source.' is not on the server as it is here: move what is in it'),
                $from === $target => self::ask($transport, $from, static fn (RemoteEntry|string|null $there) => $done($there instanceof RemoteEntry ? null : $from.' is not on the server any more')),
                default => RemotePaths::move($from, $target, $onto)(
                    $transport,
                    static fn (?string $why) => null === $why
                        ? $done(null)
                        : self::unlessMade($transport, $from, $target, static fn (RemoteEntry $there): bool => $again || true === $stamp?->equals($there->stamp), $why, $done),
                ),
            };
        };
    }

    /** The move of $source to $target refused for good: what is at $target here is where it was there. */
    public function refused(string $source, string $target): void
    {
        $from = $this->at($source);
        // What it left at its old name is not here any more: not to be removed with its folder, nor moved with it.
        $this->there = [$target => $from, $source => null] + RemotePaths::movedKeys(RemotePaths::without($this->there, $target), $source, $target);
    }

    /**
     * $relative removed there — unless what the server has at that name is
     * not what was here: nothing is sent, and what was ours, where it still
     * is, comes back with the next listing. A folder that holds such a name
     * is refused: what is there was never shown here, or is all the server
     * has of what is kept here under another name.
     *
     * @return \Closure(RemoteTransport, \Closure(?string): void): void
     */
    public function remove(string $relative, bool $isDir): \Closure
    {
        return function (RemoteTransport $transport, \Closure $answered) use ($relative, $isDir): void {
            match (true) {
                $this->elsewhere($relative) => $answered($this->gone($relative)),
                $this->hides($relative) => $answered($relative.' is not here as the server has it: not removed'),
                default => $transport->remove($relative, $isDir, $answered),
            };
        };
    }

    /** The removal of folder $relative refused for good: gone from here, what is there at the names it held is not here. */
    public function notRemoved(string $relative): void
    {
        $under = \array_diff_key($this->there, RemotePaths::without($this->there, $relative));
        $this->there = \array_fill_keys(\array_keys($under), value: null) + $this->there;
    }

    /**
     * Folder $dir listed, $names in it: shown here now, and a name it lacks hides nothing.
     *
     * @param list<string> $names
     */
    public function listed(string $dir, array $names): void
    {
        if ([] === $this->there) {
            return; // nothing was refused: every poll lists
        }
        \in_array($dir, RemotePaths::paths(\array_filter($this->there, \is_null(...))), strict: true) ? $this->landed($dir) : null;
        if ($this->elsewhere($dir)) {
            return; // what it lacks is told apart from where the folder is
        }
        $has = \array_map(static fn (string $name): string => RemotePaths::join($dir, $name), $names);
        $lacks = static fn (string $path): bool => RemotePaths::parent($path) === $dir && !\in_array($path, $has, strict: true);
        $this->there = \array_filter($this->there, static fn (?string $name, int|string $path): bool => null !== $name || !$lacks((string) $path), \ARRAY_FILTER_USE_BOTH);
    }

    /**
     * What is at $relative here, fetched from where the server has it.
     *
     * @param \Closure(RemoteFile|string): void $done
     */
    public function fetch(RemoteTransport $transport, string $relative, \Closure $done): void
    {
        $from = $this->at($relative);
        null === $from ? $done(self::onlyHere($relative)) : $transport->fetch($from, $done);
    }

    /** An upload sent to $relative landed there: the user's own, there as it is here. */
    public function sent(string $relative): void
    {
        $this->lost($relative);
        $this->landed($relative);
    }

    /** Folder $relative, new here, is there by its own name — unless something is told of that name: one there already is not shown yet. */
    public function made(string $relative): void
    {
        \array_key_exists($relative, $this->there) ? null : $this->landed($relative);
    }

    /** Whether what the server has at $relative is not what is there here. */
    public function elsewhere(string $relative): bool
    {
        return $relative !== $this->at($relative);
    }

    /** What is at $relative here is what the server has there: it was made there, or a listing landed it. */
    public function landed(string $relative): void
    {
        if ([] === $this->there) {
            return; // nothing was refused: a walk lands thousands
        }
        unset($this->there[$relative]);
        $this->there += $relative === $this->at($relative) ? [] : [$relative => $relative];
    }

    /**
     * $relative on the server is the user's own again, or gone: no longer
     * what a refused move left there — itself, what is in it, or its place
     * in a folder that was left there.
     */
    private function lost(string $relative): void
    {
        $parted = [];
        foreach ($this->there as $here => $name) {
            $within = null === $name ? null : RemoteIndex::moved($relative, $name, (string) $here);
            $parted += null === $within ? [] : [$within => null];
            $this->there[$here] = null === $name || null !== RemoteIndex::moved($name, $relative, $relative) ? null : $name;
        }
        $this->there += $parted;
    }

    /** Whether something under folder $relative is told apart from it: the server's folder does not hold what it holds here. */
    private function parted(string $relative): bool
    {
        return \array_any(RemotePaths::paths($this->there), static fn (string $path): bool => $path !== $relative && null !== RemoteIndex::moved($path, $relative, $relative));
    }

    /** Whether the server has at $relative, or under it, what is not there here — or is here under another name. */
    private function hides(string $relative): bool
    {
        $in = static fn (?string $path): bool => null !== $path && null !== RemoteIndex::moved($path, $relative, $relative);

        return \array_any([$relative => $this->at($relative)] + $this->there, function (?string $name, int|string $here) use ($relative, $in): bool {
            $kept = null === $name ? null : RemoteIndex::moved($relative, $name, (string) $here);

            return $name !== (string) $here && ($in((string) $here) || $in($name) || (null !== $kept && $this->at($kept) === $relative));
        });
    }

    /** $relative, which the server has elsewhere, is gone from here: what it has there, at either name, is not here. */
    private function gone(string $relative): null
    {
        $this->there = [$relative => null] + RemotePaths::without($this->there, $relative);

        return null;
    }

    /**
     * A move refused for $why, with $from no longer there, and at $target
     * what $is it: made, its answer lost with the link.
     *
     * @param \Closure(RemoteEntry): bool $is
     * @param \Closure(?string): void     $done
     */
    private static function unlessMade(RemoteTransport $transport, string $from, string $target, \Closure $is, string $why, \Closure $done): void
    {
        self::ask($transport, $from, static fn (RemoteEntry|string|null $left) => null === $left
            ? self::ask($transport, $target, static fn (RemoteEntry|string|null $there) => $done($there instanceof RemoteEntry && $is($there) ? null : $why))
            : $done($why));
    }

    /**
     * What the server has at $path, as its folder's listing says: null for nothing — or why that cannot be told.
     *
     * @param \Closure(RemoteEntry|string|null): void $told
     */
    private static function ask(RemoteTransport $transport, string $path, \Closure $told): void
    {
        $folder = RemotePaths::parent($path);
        $transport->list($folder, static function (array|string $entries) use ($folder, $path, $told): void {
            $there = \is_string($entries) ? $entries : null;
            /** @var RemoteEntry $entry */
            foreach (\is_array($entries) ? $entries : [] as $entry) {
                $there = RemotePaths::join($folder, $entry->name) === $path ? $entry : $there;
            }
            $told($there);
        });
    }

    /** The server's name for what is at $relative here: the nearest one told, of it or a folder above it. */
    private function at(string $relative): ?string
    {
        $told = \array_filter($this->there, static fn (int|string $path): bool => null !== RemoteIndex::moved($relative, (string) $path, (string) $path), \ARRAY_FILTER_USE_KEY);
        $nearest = \array_reduce(\array_keys($told), static fn (string $longest, int|string $path): string => \strlen((string) $path) > \strlen($longest) ? (string) $path : $longest, initial: '');
        if ('' === $nearest) {
            return $relative;
        }
        $name = $told[$nearest];

        return null === $name ? null : RemoteIndex::moved($relative, $nearest, $name);
    }

    /** $from went to $target there, as $source did here: what was at $target is gone, and what is still under $from went along. */
    private function moved(string $source, string $from, string $target): void
    {
        $this->there = RemotePaths::movedKeys(RemotePaths::without($this->there, $target), $source, $target);
        $this->lost($target);
        // Back where it still was, nothing went there.
        $from === $target ? null : $this->went($from, $target, $source);
        $this->landed($target);
        // It was elsewhere: what the server has at its name here is someone else's still.
        $this->there += $from === $source || $this->elsewhere($source) ? [] : [$source => null];
    }

    /** $from went from the server to $target: a folder here whose place there it was in holds it no more, but at $source, gone from here too. */
    private function went(string $from, string $target, string $source): void
    {
        $inIt = \array_filter($this->there, static fn (?string $name): bool => null !== $name && $name !== $from && null !== RemoteIndex::moved($name, $from, $from));
        $this->lost($from);
        $this->there = \array_map(static fn (?string $name): ?string => RemoteIndex::moved((string) $name, $from, $target), $inIt) + $this->there;
        unset($this->there[$source]);
        // What it left there is gone: its old name hides nothing.
        $this->there = \array_filter($this->there, static fn (?string $name, int|string $path): bool => null !== $name || $from !== (string) $path, \ARRAY_FILTER_USE_BOTH);
    }

    private static function onlyHere(string $relative): string
    {
        return $relative.' is only here: save it to send it';
    }
}
