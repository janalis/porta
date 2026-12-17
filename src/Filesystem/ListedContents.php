<?php

declare(strict_types=1);

namespace Porta\Filesystem;

/**
 * What a folder about to be removed held as this session last listed it:
 * for each folder at or under it whose listing landed whole, every name in it
 * and each file's stamp. The removal goes only if the server's holds nothing
 * else: no name never shown here, no file changed since, nothing turned from
 * a file into a folder or back — else what someone put there would go with
 * it unseen. A folder never listed this session was never shown whole: what
 * is in it is not asked, as before.
 *
 * Asked, then removed: what lands there between the two goes, as between a
 * stamp's check and its removal.
 */
final readonly class ListedContents
{
    /** @param array<array-key, array<array-key, ?RemoteStamp>> $dirs folder => name => a file's stamp, null for a folder */
    private function __construct(
        private array $dirs,
    ) {}

    /**
     * What is known of folder $relative, as listed: null where none of it
     * was listed whole this session.
     *
     * @param array<array-key, bool> $listed folder => whether its listing landed whole
     */
    public static function of(RemoteIndex $index, array $listed, string $relative): ?self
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
            $dirs[$parent][\substr($path, offset: '' === $parent ? 0 : \strlen($parent) + 1)] = $isDir ? null : new RemoteStamp($entry['size'], $entry['mtime']);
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
                $done($answer);

                return;
            }
            /** @var list<RemoteEntry> $answer */
            $why = $this->unlike($dir, $answer);
            null === $why ? $this->next($transport, $dirs, $done) : $done($why);
        });
    }

    /**
     * Why the server's $entries of $dir are not what was listed — null when
     * they are. Every name is asked: what a listing leaves out — Porta's own,
     * at the root only, which is never removed, or a name no entry has — is
     * nothing a folder removed here holds as shown.
     *
     * @param list<RemoteEntry> $entries
     */
    private function unlike(string $dir, array $entries): ?string
    {
        $known = $this->dirs[$dir];
        foreach ($entries as $entry) {
            $was = $known[$entry->name] ?? null;
            $same =
                \array_key_exists($entry->name, $known)
                && match (true) {
                    null === $was => $entry->isDir,
                    $entry->isDir => false,
                    // An empty file is the same empty file whatever time a server without one reads for it.
                    default => $was->equals($entry->stamp) || [0, 0] === [$was->size, $entry->stamp->size],
                };
            if (!$same) {
                return RemotePaths::join($dir, $entry->name).' is on the server as it never was here: not removed';
            }
        }

        return null;
    }
}
