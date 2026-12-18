<?php

declare(strict_types=1);

namespace Porta\Filesystem;

/**
 * What a folder about to be removed held as this session last listed it:
 * for each folder at or under it whose listing landed whole, every name in it
 * and each file's stamp as that listing gave it — or, fetched or saved since,
 * its size. The removal goes only if the server's holds nothing else: no name
 * never shown here, no file changed since, nothing turned from a file into a
 * folder or back — else what someone put there would go with it unseen.
 *
 * Not asked: a folder never listed this session, never shown whole, as
 * before; what a listing never shows (a link or a partial upload over FTP);
 * and — fetched or saved since its last listing — a file changed to the same
 * size, or listed with none. One gone there since holds nothing to keep; one
 * that cannot be listed again refuses it.
 *
 * Asked, then removed: what lands there between the two goes, as between a
 * stamp's check and its removal.
 */
final readonly class ListedContents
{
    /**
     * @param array<array-key, array<array-key, array{stamp: RemoteStamp, listed: bool}|null>> $dirs folder => name =>
     *                                                                                             a file's stamp — and
     *                                                                                             whether a listing's —
     *                                                                                             null for a folder
     */
    private function __construct(
        private array $dirs,
    ) {}

    /**
     * What is known of folder $relative, as listed: null where none of it
     * was listed whole this session.
     *
     * @param array<array-key, bool>  $listed folder => whether its listing landed whole
     * @param \Closure(string): bool $landing whether a listing found a newer copy of a file than is here, its fetch
     *                                         on its way — never removed so: seen here only once it lands
     */
    public static function of(RemoteIndex $index, array $listed, string $relative, \Closure $landing): ?self
    {
        $under = $index->under([$relative]);
        $dirs = [];
        foreach ($under as $path => $isDir) {
            $dirs += \in_array(false, [$isDir, $listed[$path] ?? false], strict: true) ? [] : [(string) $path => []];
        }
        foreach ($under as $path => $isDir) {
            $path = (string) $path;
            $parent = RemotePaths::parent($path);
            if (!\array_key_exists($parent, $dirs)) { // $relative itself too: what holds it is no folder of these
                continue;
            }
            $entry = $index->get($path) ?? ['size' => 0, 'mtime' => 0];
            // Newer there, on its way: what a listing found was never seen here — no stamp the server's ever matches.
            $asListed = [$index->listedAt($path), RemoteStamp::absent()][(int) $landing($path)];
            $dirs[$parent][\substr($path, offset: '' === $parent ? 0 : \strlen($parent) + 1)] = $isDir
                ? null
                : ['stamp' => $asListed ?? new RemoteStamp($entry['size'], $entry['mtime']), 'listed' => null !== $asListed];
        }

        return [] === $dirs ? null : new self($dirs);
    }

    /**
     * Each folder listed again, in turn: $done(null) if each holds only what
     * it held, else why not — the first name that differs, or a listing's
     * failure.
     *
     * @param \Closure(?string): void $done
     */
    public function check(RemoteTransport $transport, \Closure $done): void
    {
        $this->next($transport, \array_map(\strval(...), \array_keys($this->dirs)), $done);
    }

    /**
     * @param list<string>            $dirs
     * @param \Closure(?string): void $done
     */
    private function next(RemoteTransport $transport, array $dirs, \Closure $done): void
    {
        if ([] === $dirs) {
            $done(null);

            return;
        }
        $dir = \array_shift($dirs);
        $transport->list($dir, function (array|string $answer) use ($transport, $dirs, $dir, $done): void {
            if (\is_string($answer)) {
                // Gone there since: nothing in it to keep — nor in what it held. Else refused, as it failed.
                $rest = \array_map(\strval(...), \array_keys(RemotePaths::without(\array_flip($dirs), $dir)));
                $this->ifStillThere($transport, $dir, static fn () => $done($answer), fn () => $this->next($transport, $rest, $done));

                return;
            }
            /** @var list<RemoteEntry> $answer */
            $why = $this->unlike($dir, $answer);
            null === $why ? $this->next($transport, $dirs, $done) : $done($why);
        });
    }

    /**
     * $there if anything is at $dir there still — a file someone put in its
     * place is theirs — or its folder's listing failed too: then it may be;
     * else $gone.
     *
     * @param \Closure(): void $there
     * @param \Closure(): void $gone
     */
    private function ifStillThere(RemoteTransport $transport, string $dir, \Closure $there, \Closure $gone): void
    {
        $parent = RemotePaths::parent($dir);
        $name = \substr($dir, offset: '' === $parent ? 0 : \strlen($parent) + 1);
        $transport->list($parent, static function (array|string $answer) use ($name, $there, $gone): void {
            $still = \is_string($answer) || \array_any($answer, static fn (RemoteEntry $entry): bool => $entry->name === $name);
            [$gone, $there][(int) $still]();
        });
    }

    /**
     * Why the server's $entries of $dir are not what was listed — null when
     * they are. A name a listing never lands here is not asked.
     *
     * @param list<RemoteEntry> $entries
     */
    private function unlike(string $dir, array $entries): ?string
    {
        $known = $this->dirs[$dir];
        foreach ($entries as $entry) {
            if (!RemotePaths::isName($entry->name) || !RemotePaths::syncable(RemotePaths::join($dir, $entry->name))) {
                continue; // what a listing never lands here, as reconcile() does not: `.` or `..` from a transport that lists them
            }
            $was = $known[$entry->name] ?? null;
            $same =
                \array_key_exists($entry->name, $known)
                && match (true) {
                    null === $was => $entry->isDir,
                    $entry->isDir => false,
                    // As its last listing gave it: a listing told against a listing, its time too.
                    $was['listed'] => $was['stamp']->equals($entry->stamp),
                    // Fetched or saved since: its size, not its time — a listing and a fetch may read times otherwise
                    // (an FTP MLSD and its HEAD). None listed reads 0: an MLSD with no size fact — not told from a file
                    // emptied there.
                    default => \in_array($entry->stamp->size, [0, $was['stamp']->size], strict: true),
                };
            if (!$same) {
                $path = RemotePaths::join($dir, $entry->name);

                return true === ($was['stamp'] ?? null)?->isAbsent()
                    ? $path.' changed on the server and is still on its way here: not removed'
                    : $path.' is on the server as it never was here: not removed';
            }
        }

        return null;
    }
}
