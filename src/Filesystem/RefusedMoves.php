<?php

declare(strict_types=1);

namespace Porta\Filesystem;

/**
 * Where the server has what is here under another name: a move it refused was
 * made here and not there, so the name it landed at here is someone else's
 * there, or nothing. Unasked, what was done next with the file here was done
 * to theirs — removed with it, renamed with it, moved over.
 *
 * Told and asked as the server answers, in the order of the queue, never as a
 * change is queued: one queued behind a move still on its way does not know
 * yet whether that move is refused.
 */
final class RefusedMoves
{
    /** @var array<array-key, string|null> path here => the server's name for it, its own where a folder above it is elsewhere; null once that name went or is the user's again: it is only here */
    private array $there = [];

    /**
     * $source moved to $target, sent from where the server has it. Onto a
     * name it was $seen to hold it is replaced, but not where what it holds
     * there is not what was here ({@see RemotePaths::move()}). Back where the
     * server still has it, there is nothing to send. $settled is told when
     * what an earlier move left elsewhere is where it is here again.
     *
     * @param \Closure(): void $settled
     *
     * @return \Closure(RemoteTransport, \Closure(?string): void): void
     */
    public function move(string $source, string $target, bool $seen, \Closure $settled): \Closure
    {
        return function (RemoteTransport $transport, \Closure $answered) use ($source, $target, $seen, $settled): void {
            $from = $this->at($source);
            $done = function (?string $why) use ($source, $from, $target, $settled, $answered): void {
                if (null === $why) {
                    $this->moved($source, (string) $from, $target);
                    $from === $source ? null : $settled();
                }
                $answered($why);
            };
            match ($from) {
                null => $done(self::onlyHere($source)),
                $target => $done(null),
                default => RemotePaths::move($from, $target, $seen && $target === $this->at($target))($transport, $done),
            };
        };
    }

    /** The move of $source to $target refused for good: what is at $target here is where it was there. */
    public function refused(string $source, string $target): void
    {
        $from = $this->at($source);
        $this->there = [$target => $from] + RemotePaths::movedKeys(RemotePaths::without($this->there, $target), $source, $target);
    }

    /**
     * $relative removed there — unless what the server has at that name is
     * not what was here: nothing is sent, and what was ours, where it still
     * is, comes back with the next listing.
     *
     * @param \Closure(?string): void $answered
     */
    public function remove(RemoteTransport $transport, string $relative, bool $isDir, \Closure $answered): void
    {
        $ours = $relative === $this->at($relative);
        $this->there = RemotePaths::without($this->there, $relative);
        if (!$ours) {
            $answered(null);

            return;
        }
        $this->lost($relative);
        $transport->remove($relative, $isDir, $answered);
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

    /** What is at $relative here is what the server has there: an upload landed, or a listing did. */
    public function landed(string $relative): void
    {
        if ([] === $this->there) {
            return; // nothing was refused: a walk lands thousands
        }
        unset($this->there[$relative]);
        $this->there += $relative === $this->at($relative) ? [] : [$relative => $relative];
    }

    /** $relative on the server is the user's own again, or gone: no longer what a refused move left there. */
    public function lost(string $relative): void
    {
        $this->there = \array_map(
            static fn (?string $name): ?string => null === $name || null !== RemoteIndex::moved($name, $relative, $relative) ? null : $name,
            $this->there,
        );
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
        $this->there = \array_map(static fn (?string $name): ?string => match (true) {
            null === $name, $name === $from, null !== RemoteIndex::moved($name, $target, $target) => null,
            default => RemoteIndex::moved($name, $from, $target) ?? $name,
        }, $this->there);
        $this->landed($target);
    }

    private static function onlyHere(string $relative): string
    {
        return $relative.' is only here: save it to send it';
    }
}
