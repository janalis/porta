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
     *
     * @param \Closure(): void $settled
     *
     * @return \Closure(RemoteTransport, \Closure(?string): void): void
     */
    public function move(string $source, string $target, bool $seen, \Closure $settled): \Closure
    {
        $tried = false;

        return function (RemoteTransport $transport, \Closure $answered) use ($source, $target, $seen, $settled, &$tried): void {
            $from = $this->at($source);
            $done = function (?string $why) use ($source, $from, $target, $settled, $answered): void {
                if (null === $why) {
                    $this->moved($source, (string) $from, $target);
                    $from === $source ? null : $settled();
                }
                $answered($why);
            };
            $again = $tried;
            $tried = true;
            match (true) {
                null === $from => $done(self::onlyHere($source)),
                $from !== $source && $this->parted($source) => $done($source.' is not on the server as it is here: move what is in it'),
                $from === $target => self::ask($transport, $from, static fn (bool|string $there) => $done(true === $there ? null : $from.' is not on the server any more')),
                default => RemotePaths::move($from, $target, $seen && !$this->hides($target))(
                    $transport,
                    static fn (?string $why) => null !== $why && $again ? self::unlessMade($transport, $from, $target, $why, $done) : $done($why),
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
     * is refused: what is there was never shown here.
     *
     * @return \Closure(RemoteTransport, \Closure(?string): void): void
     */
    public function remove(string $relative, bool $isDir): \Closure
    {
        return function (RemoteTransport $transport, \Closure $answered) use ($relative, $isDir): void {
            match (true) {
                $this->elsewhere($relative) => $answered($this->gone($relative)),
                $this->hides($relative) => $answered($relative.' holds what was never shown here: not removed'),
                default => $transport->remove($relative, $isDir, function (?string $why) use ($relative, $answered): void {
                    null === $why ? $this->lost($relative) : null;
                    $answered($why);
                }),
            };
        };
    }

    /** The removal of $relative refused for good: it is gone from here, so all that is there is shown by the next listing. */
    public function notRemoved(string $relative): void
    {
        $this->there = RemotePaths::without($this->there, $relative);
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

    /**
     * Each of $folders, new here, made there or refused for $why.
     *
     * @param array<array-key, string> $folders
     */
    public function made(array $folders, ?string $why): void
    {
        \array_map($this->landed(...), null === $why ? $folders : []);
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

    /** Whether the server has at $relative, or under it, what is not there here. */
    private function hides(string $relative): bool
    {
        return (
            $this->elsewhere($relative) || \array_any(RemotePaths::paths($this->there), fn (string $path): bool => null !== RemoteIndex::moved($path, $relative, $relative) && $this->elsewhere($path))
        );
    }

    /** $relative, which the server has elsewhere, is gone from here: what it has there, at either name, is not here. */
    private function gone(string $relative): null
    {
        $this->there = [$relative => null] + RemotePaths::without($this->there, $relative);

        return null;
    }

    /**
     * A move tried again and refused for $why, with $from no longer there
     * and $target there: the first try made it, and lost its answer with the
     * link.
     *
     * @param \Closure(?string): void $done
     */
    private static function unlessMade(RemoteTransport $transport, string $from, string $target, string $why, \Closure $done): void
    {
        self::ask($transport, $from, static fn (bool|string $left) => false === $left
            ? self::ask($transport, $target, static fn (bool|string $there) => $done(true === $there ? null : $why))
            : $done($why));
    }

    /**
     * Whether the server has $path, as its folder's listing says — or why that cannot be told.
     *
     * @param \Closure(bool|string): void $told
     */
    private static function ask(RemoteTransport $transport, string $path, \Closure $told): void
    {
        $folder = RemotePaths::parent($path);
        $transport->list($folder, static fn (array|string $entries) => $told(
            \is_string($entries) ? $entries : \array_any($entries, static fn (RemoteEntry $entry): bool => RemotePaths::join($folder, $entry->name) === $path),
        ));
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
    }

    private static function onlyHere(string $relative): string
    {
        return $relative.' is only here: save it to send it';
    }
}
