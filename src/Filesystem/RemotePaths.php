<?php

declare(strict_types=1);

namespace Porta\Filesystem;

use Porta\Support\Files;
use Symfony\Component\Filesystem\Exception\IOException;
use Symfony\Component\Filesystem\Exception\IOExceptionInterface;
use Symfony\Component\Filesystem\Filesystem;

/**
 * Paths relative to a remote project's root, as {@see RemoteFilesystem} reads
 * and keys them: which are the server's, how they join and split, and the
 * per-path maps that follow a move or go with a path — and what is never
 * moved or copied into one.
 */
final class RemotePaths
{
    private const string OPEN = 'open';
    private const string GONE = 'gone';
    private const string HIDDEN = 'hidden';

    /**
     * Whether $relative is the server's: not Porta's own `.porta/` or
     * `.porta.json`, however the server cases them ({@see Files::asTheDiskReadsIt()}:
     * its `.PORTA/remote.json` would be this copy's marker), and well-formed.
     */
    public static function syncable(string $relative): bool
    {
        $segments = \explode('/', $relative);
        $first = Files::asTheDiskReadsIt($segments[0]) ?? $segments[0];

        return '.porta' !== $first && '.porta.json' !== $first && \array_all($segments, self::isName(...));
    }

    /** Whether $name is one entry's name — never `.`, `..`, or anything with a separator or NUL in it. */
    public static function isName(string $name): bool
    {
        return !\in_array($name, ['', '.', '..'], strict: true) && 1 !== \preg_match('#[/\x00]#', $name);
    }

    /** @return list<string> the entries of $dir, none when it is not one */
    public static function names(string $dir): array
    {
        $names = \is_dir($dir) ? \scandir($dir) : false;

        return \array_values(\array_filter(false === $names ? [] : $names, self::isName(...)));
    }

    public static function join(string $dir, string $name): string
    {
        return '' === $dir ? $name : $dir.'/'.$name;
    }

    public static function parent(string $relative): string
    {
        $slash = \strrpos($relative, needle: '/');

        return false === $slash ? '' : \substr($relative, offset: 0, length: $slash);
    }

    /**
     * The relative paths an array is keyed by, as strings: PHP turns a key of
     * digits — a top-level `2024/` — into an int, which strict types then
     * refused where a path was asked for, throwing in the middle of a rename.
     *
     * @param array<array-key, mixed> $keyed
     *
     * @return list<string>
     */
    public static function paths(array $keyed): array
    {
        return \array_map(static fn (int|string $key): string => (string) $key, \array_keys($keyed));
    }

    /**
     * $keyed without what is at or under $relative.
     *
     * @template T
     *
     * @param array<array-key, T> $keyed keyed by paths, a path of digits an int
     *
     * @return array<array-key, T>
     */
    public static function without(array $keyed, string $relative): array
    {
        return \array_filter($keyed, static fn (int|string $key): bool => null === RemoteIndex::moved((string) $key, $relative, $relative), \ARRAY_FILTER_USE_KEY);
    }

    /**
     * @template T
     *
     * @param array<array-key, T> $keys keyed by paths, a path of digits an int
     *
     * @return array<array-key, T>
     */
    public static function movedKeys(array $keys, string $from, string $to): array
    {
        $moved = [];
        foreach ($keys as $key => $value) {
            $moved[RemoteIndex::moved((string) $key, $from, $to) ?? $key] = $value;
        }

        return $moved;
    }

    /**
     * A link from outside is not moved in: no server is sent one, and sent
     * as what it points to, it may point nowhere — sending nothing over
     * what was there — and the cache would still reach through it, outside
     * the project. Refused before anything moves.
     */
    // @mago-expect lint:no-boolean-flag-parameter -- whether it moves in is the one fact the call carries
    public static function refuseALinkIn(string $from, bool $movesIn): void
    {
        if ($movesIn && \is_link($from)) {
            throw new IOException(\sprintf('"%s" is a link: a remote project holds none.', $from), path: $from);
        }
    }

    /**
     * A folder is not copied into itself, however either path is spelled —
     * through a link, in another case, or under folders not made yet: it
     * would be walked as it grows, never ending. Told by the disk: the
     * nearest of $target and its folders that is there, resolved, and each
     * folder above it, is checked against $source by device and inode.
     */
    public static function refuseIntoItself(string $source, string $target): void
    {
        $from = \is_dir($source) ? \stat($source) : false;
        $from = false !== $from && 0 !== $from['ino'] ? $from : false; // 0 is none known (some FUSE and Windows volumes)
        $at = $target;
        while (false !== $from && !\file_exists($at) && \dirname($at) !== $at) {
            $at = \dirname($at);
        }
        $at = false === $from ? false : \realpath($at);
        while (false !== $from && false !== $at) {
            $here = \stat($at);
            if (false !== $here && $here['dev'] === $from['dev'] && $here['ino'] === $from['ino']) {
                throw new IOException(\sprintf('"%s" is inside "%s".', $target, $source), path: $target);
            }
            $at = \dirname($at) === $at ? false : \dirname($at);
        }
    }

    /**
     * What cannot be copied anywhere in $source is refused before anything
     * is: found halfway, what was copied before it would be left behind.
     * What cannot be read — a folder that cannot be listed, or what one that
     * cannot be searched holds — something neither a file nor a folder (a
     * FIFO would block the loop), and, where $unfetched is given (no server
     * copy lands at the target), a placeholder: its bytes are not here.
     * Search access is not asked of a folder: PHP on Windows says none has it. A link in it is left
     * out of the copy, so not looked into. A second walk of the source,
     * which the copy walks again: what it saves is a copy left half done.
     *
     * @param ?\Closure(string): bool $unfetched
     */
    public static function refuseUncopyable(string $source, ?\Closure $unfetched): void
    {
        $dir = \is_dir($source);
        $open = \is_readable($source); // a folder that lists but cannot be searched: what it holds is not
        $names = $dir ? self::list($source) : [];
        $why = match (true) {
            !$open || false === $names => 'cannot be read',
            !$dir && !\is_file($source) => 'is not a file or a folder',
            null !== $unfetched && $unfetched($source) => 'is not fetched yet',
            default => null,
        };
        if (null !== $why) {
            throw new IOException(\sprintf('"%s" %s.', $source, $why), path: $source);
        }
        foreach (\array_filter(false === $names ? [] : $names, self::isName(...)) as $name) {
            \is_link($source.'/'.$name) ? null : self::refuseUncopyable($source.'/'.$name, $unfetched);
        }
    }

    /** Whether $path, or $from it was copied from, is a link: not sent. */
    public static function linked(string $path, ?string $from): bool
    {
        return \is_link($path) || (null !== $from && \is_link($from));
    }

    /**
     * $path removed if it is empty — looked at just before — and not reached
     * through a link under $root, which would aim the removal anywhere ({@see
     * Files::throughLink()}); left as it is if it cannot be.
     */
    public static function removeIfEmpty(string $root, string $path, Filesystem $fs): void
    {
        if (self::isEmpty($path) && !Files::throughLink($root, $path)) {
            self::wrote(static fn () => $fs->remove($path), static fn (): null => null);
        }
    }

    /**
     * The first three of $paths, then `…` if there are more: a toast that
     * names thousands is read by no one.
     *
     * @param list<string> $paths
     */
    public static function firstFew(array $paths): string
    {
        return \implode(', ', \array_slice($paths, offset: 0, length: 3)).(\count($paths) > 3 ? ', …' : '');
    }

    /** Whether anything is at $path: a dangling link is. */
    public static function present(string $path): bool
    {
        return \file_exists($path) || \is_link($path);
    }

    /** Throws if anything is still at $path: what the server never had, the user's. */
    public static function refuseLeft(string $path): void
    {
        if (self::present($path)) {
            throw new IOException('holds what the server never had', path: $path);
        }
    }

    /**
     * Take away, from $relative down, what is the server's — $relative
     * itself if it is not known as a folder (unknown, a stale one where the
     * server has the other kind or nothing), and each of $known under it — each file through $remove, then each
     * folder once empty. What else is there stays, with the folders that
     * hold it: a later listing takes them away once it is gone. Only a
     * folder on the way to one of $known is read; a folder is never
     * removed whole — what came in since it was read is not lost — and a
     * link is a name, never followed.
     *
     * @param array<array-key, bool> $known path => whether a folder
     * @param \Closure(string): void $remove throws if it cannot
     */
    public static function takeAwayKnown(string $root, string $relative, array $known, \Closure $remove): void
    {
        // A file known is the server's, taken away; a folder known, or on the way to a name known, is read
        // if it is one still — what stands there instead is the user's.
        // $relative itself, unknown, is a stale one where the server has the other kind or nothing: taken away.
        $wanted = \array_map(self::isAFile(...), $known) + [$relative => true];
        foreach (self::paths($known) as $path) {
            for ($path = \dirname($path); $path !== $relative && \str_contains($path, '/'); $path = \dirname($path)) {
                $wanted[$path] ??= false;
            }
        }
        self::takeAwayFrom($root, $relative, $wanted, $remove);
    }

    private static function isAFile(bool $folder): bool
    {
        return !$folder;
    }

    /**
     * @param array<array-key, bool> $known path => whether a folder
     *
     * @return list<string> those of $known seen gone from here — not under a
     *                      folder that cannot be read or searched, where
     *                      nothing is seen. One made the other kind here is
     *                      the user's, and known still: what the server
     *                      lands there is refused, never fetched over it.
     */
    public static function goneHere(string $root, array $known): array
    {
        return self::seen($root, $known, static fn (string $here): bool => !self::present($here));
    }

    /**
     * @param array<array-key, bool> $known path => whether a folder
     *
     * @return list<string> those of $known no longer the server's here:
     *                      gone, or made the other kind — a link too
     */
    public static function notTheServersHere(string $root, array $known): array
    {
        return self::seen($root, $known, static fn (string $here, string $path): bool => !self::present($here) || \is_link($here) || \is_dir($here) !== $known[$path]);
    }

    /**
     * @param array<array-key, bool> $known
     * @param \Closure(string, string): bool $not $root's path, the relative one
     *
     * @return list<string>
     */
    private static function seen(string $root, array $known, \Closure $not): array
    {
        /** @var array<string, string> $folders */
        $folders = [];

        return \array_values(\array_filter(self::paths($known), static function (string $path) use ($root, $not, &$folders): bool {
            $above = self::folderState($root, \dirname($path), $folders);

            return self::GONE === $above || (self::OPEN === $above && $not($root.'/'.$path, $path));
        }));
    }

    /**
     * Whether what is under $dir here is seen ({@see OPEN}), gone with it
     * ({@see GONE}: not there, or a file or a link there), or hidden ({@see HIDDEN}:
     * a folder that cannot be read, or searched) — each folder asked once.
     *
     * @param array<string, string> $folders
     */
    private static function folderState(string $root, string $dir, array &$folders): string
    {
        if (\array_key_exists($dir, $folders)) {
            return $folders[$dir];
        }
        $above = '.' === $dir ? self::OPEN : self::folderState($root, \dirname($dir), $folders);
        $path = $root.'/'.$dir;
        $names = self::OPEN === $above && \is_dir($path) ? self::list($path) : false;
        $first = false === $names ? null : \array_find($names, self::isName(...));
        $folders[$dir] = match (true) {
            self::OPEN !== $above => $above,
            !self::present($path) || !\is_dir($path) || \is_link($path) => self::GONE, // a link there: the user's, nothing under it the server's
            false === $names, null !== $first && !self::present($path.'/'.$first) => self::HIDDEN, // listed, not searched
            default => self::OPEN,
        };

        return $folders[$dir];
    }

    /**
     * @param array<array-key, bool> $wanted
     * @param \Closure(string): void $remove
     */
    private static function takeAwayFrom(string $root, string $relative, array $wanted, \Closure $remove): void
    {
        if (!\array_key_exists($relative, $wanted)) {
            return; // not the server's, nor on the way to anything that is: not read
        }
        $path = $root.'/'.$relative;
        if (!\is_dir($path) || \is_link($path)) {
            \array_map($remove, \array_keys(\array_filter([$relative => $wanted[$relative]])));

            return;
        }
        $names = self::list($path);
        foreach (\array_filter(false === $names ? [] : $names, self::isName(...)) as $name) {
            self::takeAwayFrom($root, $relative.'/'.$name, $wanted, $remove);
        }
        // @mago-expect lint:no-error-control-operator -- a folder not empty, or not to be read, is kept: what is in it is the user's
        @\rmdir($path);
    }

    /** Null if $write wrote, $relative if it could not ({@see wrote()}). */
    public static function notWrittenAt(string $relative, \Closure $write): ?string
    {
        return self::wrote($write, static fn (): null => null) ? null : $relative;
    }

    /** Whether $path is a file holding nothing: no link, no folder, nothing written in it. */
    public static function isEmpty(string $path): bool
    {
        return \is_file($path) && !\is_link($path) && 0 === \filesize($path);
    }

    /** @return array{'%file%': string, '%error%': string} what a toast says of $relative refused with $error */
    public static function about(string $relative, string $error): array
    {
        return ['%file%' => '' === $relative ? '/' : $relative, '%error%' => $error];
    }

    /**
     * Whether $write wrote what it writes here; if not, $otherwise runs. A
     * throw from the disk is caught: in an answer from the server it would
     * land in the loop.
     *
     * @param \Closure(): mixed $write
     * @param \Closure(): void  $otherwise
     */
    public static function wrote(\Closure $write, \Closure $otherwise): bool
    {
        try {
            $write();

            return true;
        } catch (IOExceptionInterface) {
            $otherwise();

            return false;
        }
    }

    /**
     * $dir's entries, or false when it cannot be listed — quietly: macOS
     * refuses a folder its privacy settings guard though access() allows it.
     *
     * @return list<string>|false
     */
    private static function list(string $dir): array|false
    {
        \set_error_handler(static fn (): bool => true);
        try {
            return \scandir($dir);
        } finally {
            \restore_error_handler();
        }
    }
}
