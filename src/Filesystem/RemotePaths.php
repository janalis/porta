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
     * FIFO would block the loop), and what $refused says is not to be
     * copied, and why.
     * Search access is not asked of a folder: PHP on Windows says none has it. A link in it is left
     * out of the copy, so not looked into. A second walk of the source,
     * which the copy walks again: what it saves is a copy left half done.
     *
     * @param \Closure(string): ?string $refused
     */
    public static function refuseUncopyable(string $source, \Closure $refused): void
    {
        $dir = \is_dir($source);
        $open = \is_readable($source); // a folder that lists but cannot be searched: what it holds is not
        $names = $dir ? self::list($source) : [];
        $why = match (true) {
            !$open || false === $names => 'cannot be read',
            !$dir && !\is_file($source) => 'is not a file or a folder',
            default => $refused($source),
        };
        if (null !== $why) {
            throw new IOException(\sprintf('"%s" %s.', $source, $why), path: $source);
        }
        foreach (\array_filter(false === $names ? [] : $names, self::isName(...)) as $name) {
            \is_link($source.'/'.$name) ? null : self::refuseUncopyable($source.'/'.$name, $refused);
        }
    }

    /**
     * The folders a mkdir of $relative under $root makes, outermost first:
     * those above it not there yet, and itself — there already, it is made
     * again, as a make refused before is; none outside the project (null).
     *
     * @return list<string>
     */
    public static function toMake(string $root, ?string $relative): array
    {
        $made = \array_values(\array_filter([$relative], \is_string(...)));
        for ($at = self::parent((string) $relative); [] !== $made && '' !== $at && !\is_dir($root.'/'.$at); $at = self::parent($at)) {
            $made[] = $at;
        }

        return \array_values(\array_reverse($made));
    }

    /**
     * $from moved to $to whole, by rename(2) — never by the mirror Symfony
     * falls back to, a copy that can fail halfway, write through a link in
     * the target, copy a tree into itself, or copy all a link points at. A
     * folder is not moved into itself, nor onto a folder it is in; a link is
     * not moved onto a folder. A folder moved, overwriting, onto another —
     * known not to be itself under another spelling — replaces it: the one
     * there is set aside, and removed, links in it as names, only once the
     * move is made by rename(2) itself; put back if it is not. A folder is
     * not moved onto a file. Nothing set aside, Symfony moves it, mirroring
     * only where rename(2) cannot reach — another disk — and onto nothing.
     */
    public static function moveWhole(Filesystem $fs, string $from, string $to, bool $overwrite): void
    {
        $same = self::sameFile($from, $to); // true: a case-only rename on a case-insensitive disk; null: not known
        if (!\in_array(true, [true === $same, \is_link($from)], strict: true)) { // a link moves as a name
            self::refuseIntoItself($from, $to);
        }
        if (!\in_array(false, [true !== $same, \is_dir($to), !\is_link($to)], strict: true)) {
            self::refuseIntoItself($to, $from); // onto a folder it is in: replacing it would take it too
        }
        if (!\in_array(false, [\is_link($from), \is_dir($to), !\is_link($to)], strict: true)) { // onto what it points at too: mirrored, emptied
            throw new IOException(\sprintf('"%s" is a link: it is not moved onto a folder.', $from), path: $from);
        }
        if (!\in_array(false, [\is_dir($from), !\is_link($from), \in_array(true, [\is_file($to), \is_link($to)], strict: true), !\is_dir($to)], strict: true)) {
            throw new IOException(\sprintf('"%s" is a folder: it is not moved onto a file.', $from), path: $to); // Symfony would mirror into it, and throw past every catch
        }
        $replaced = !\in_array(false, [$overwrite, false === $same, \is_dir($from), \is_dir($to), !\is_link($to)], strict: true);
        $aside = \array_map(static fn (): string => \dirname($to).'/.porta-replaced-'.\bin2hex(\random_bytes(4)), \array_filter([$replaced]));
        \array_map(static fn (string $at) => self::renamed($to, $at), $aside);
        try {
            [] === $aside ? $fs->rename($from, $to, $overwrite) : self::renamed($from, $to);
        } catch (IOException $e) {
            \array_map(static fn (string $at) => self::renamed($at, $to), $aside); // not moved: what was there is again — if it cannot be, the error names where it is
            throw $e;
        }
        \array_map(static fn (string $at) => self::removeAside($fs, $at), $aside);
    }

    /** What a move replaced, removed as far as it can be: what stays, hidden, is the user's to clear — the move stands. */
    private static function removeAside(Filesystem $fs, string $aside): void
    {
        // @mago-expect lint:no-empty-catch-clause -- moved all the same: the caller records it, there and in the index
        try {
            $fs->remove($aside);
        } catch (IOException) {
        }
    }

    /** $from renamed to $to by rename(2) alone; throws, saying why, if it cannot be. */
    private static function renamed(string $from, string $to): void
    {
        $why = '';
        \set_error_handler(static function (int $level, string $message) use (&$why): bool {
            $why = $message;

            return true;
        });
        $renamed = \rename($from, $to);
        \restore_error_handler();
        if (!$renamed) {
            throw new IOException(\sprintf('Cannot rename "%s" to "%s": %s', $from, $to, $why), path: $to);
        }
    }

    /**
     * Whether $a and $b are the same file — on the same device, the same
     * inode — as each is reached; null if either is not there, or its inode
     * is not known (0: some FUSE and Windows volumes).
     */
    private static function sameFile(string $a, string $b): ?bool
    {
        $one = \file_exists($a) ? \stat($a) : false;
        $other = \file_exists($b) ? \stat($b) : false;
        $known = !\in_array(false, [false !== $one, false !== $other, 0 !== ($one['ino'] ?? 0), 0 !== ($other['ino'] ?? 0)], strict: true);

        return $known ? [$one['dev'] ?? 0, $one['ino'] ?? 0] === [$other['dev'] ?? 0, $other['ino'] ?? 0] : null;
    }

    /**
     * A folder is not moved onto a link of the user's to a folder: rename(2)
     * cannot, and what Symfony does instead — a mirror through the link —
     * would replace what it points at, outside the project perhaps.
     */
    public static function refuseOntoALinkedFolder(string $from, string $to): void
    {
        if (!\in_array(false, [\is_dir($from), !\is_link($from), \is_link($to), \is_dir($to)], strict: true)) {
            throw new IOException(\sprintf('"%s" is a link to a folder: what it points at is not replaced.', $to), path: $to);
        }
    }

    /**
     * What a move would lose is refused before anything moves: what in
     * $path — or $path itself — $unfetched says is lost, and a folder in it
     * that cannot be listed, whose names cannot be asked. A link in it moves
     * as a name, so is not looked into.
     *
     * @param \Closure(string): bool $unfetched
     */
    public static function refuseUnfetched(string $path, \Closure $unfetched): void
    {
        $names = \is_dir($path) && !\is_link($path) ? self::list($path) : [];
        $why = match (true) {
            false === $names => 'cannot be read',
            $unfetched($path) => 'is not fetched yet',
            default => null,
        };
        if (null !== $why) {
            throw new IOException(\sprintf('"%s" %s.', $path, $why), path: $path);
        }
        foreach (\array_filter(false === $names ? [] : $names, self::isName(...)) as $name) {
            self::refuseUnfetched($path.'/'.$name, $unfetched);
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

    /**
     * Those of $relatives that any of $asked is at or under — paths, each a
     * name something went of or an answer is on its way about. Nothing built
     * when none is asked of: every listing asks, mostly of none.
     *
     * @param list<string> $relatives
     * @param list<string> ...$asked
     *
     * @return list<string>
     */
    public static function askedOf(array $relatives, array ...$asked): array
    {
        $all = [] === $relatives ? [] : self::withFolders(\array_merge(...$asked));

        return \array_values(\array_filter($relatives, static fn (string $relative): bool => \array_key_exists($relative, $all)));
    }

    /**
     * Each of $paths and every folder above it, as keys: whether something
     * of a name, or under it, is in $paths is one lookup.
     *
     * @param list<string> $paths
     *
     * @return array<string, true>
     */
    public static function withFolders(array $paths): array
    {
        $all = [];
        foreach ($paths as $path) {
            for (; !\array_key_exists($path, $all) && '.' !== $path && '' !== $path && \dirname($path) !== $path; $path = \dirname($path)) {
                $all[$path] = true;
            }
        }

        return $all;
    }

    /** Whether something other than a folder is at $path: a file, a socket, a link (to a folder too). */
    public static function notAFolder(string $path): bool
    {
        return self::present($path) && (!\is_dir($path) || \is_link($path));
    }

    /** Whether anything is at $path: a dangling link is. */
    public static function present(string $path): bool
    {
        return \file_exists($path) || \is_link($path);
    }

    /**
     * Throws if $path, or a folder between $root and it, is a link: Porta
     * makes none in the cache, so it is the user's, and a write of the
     * server's through it would land wherever it points ({@see
     * Files::throughLink()}).
     */
    public static function refuseThroughALink(string $root, string $path): void
    {
        if (Files::throughLink($root, $path)) {
            throw new IOException('reached through a link of the user\'s', path: $path);
        }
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
     * itself, a stale one where the server has the other kind or nothing,
     * and each name known under it, as {@see wanted()} says — each file
     * through $remove, then each folder read once left empty. What else is
     * there stays, with the folders that hold it: a later listing takes them
     * away once it is gone. Only a folder in $wanted is read; a folder is
     * never removed whole — what came in since it was read is not lost — and
     * a link is a name, never followed.
     *
     * @param array<array-key, bool> $wanted path => whether the server's
     * @param \Closure(string): void $remove throws if it cannot
     */
    public static function takeAwayKnown(string $root, string $relative, array $wanted, \Closure $remove): void
    {
        self::refuseThroughALink($root, \dirname($root.'/'.$relative)); // a folder above it linked: what is there is the user's
        self::takeAwayFrom($root, $relative, $wanted, $remove);
    }

    /**
     * What {@see takeAwayKnown()} reads of each of $relatives, built once for
     * all: a name known is the server's, whatever kind stands there now —
     * taken away (a folder, read). A folder only on the way to a name known
     * is read, and removed once left empty: nothing in it was the user's —
     * what stands there instead of a folder is. Each of $relatives unknown is
     * a stale one where the server has the other kind or nothing — a link
     * there, though, is the user's: a name the server's walk never makes.
     * $relatives are siblings, or one name: the walk up from a known name
     * stops at the first folder already in, so one under another would
     * leave the folders between them unread.
     *
     * @param list<string>           $relatives
     * @param array<array-key, bool> $known     path => whether a folder
     *
     * @return array<array-key, bool> path => whether the server's
     */
    public static function wanted(string $root, array $relatives, array $known): array
    {
        $wanted = \array_fill_keys(self::paths($known), value: true);
        foreach ($relatives as $relative) {
            $wanted[$relative] ??= !\is_link($root.'/'.$relative);
        }
        foreach (self::paths($known) as $path) {
            // Its folders above, up to one already in: each asked once, however many names under it.
            for ($path = \dirname($path); !\array_key_exists($path, $wanted) && \str_contains($path, '/'); $path = \dirname($path)) {
                $wanted[$path] = false;
            }
        }

        return $wanted;
    }

    /**
     * @param array<array-key, bool> $known path => whether a folder
     *
     * @return list<string> those of $known seen gone from here — not under
     *                      a folder that cannot be read or searched, where
     *                      nothing is seen
     */
    public static function goneHere(string $root, array $known): array
    {
        /** @var array<string, string> $folders */
        $folders = [];

        return \array_values(\array_filter(self::paths($known), static function (string $path) use ($root, &$folders): bool {
            $above = self::folderState($root, \dirname($path), $folders);

            return self::GONE === $above || (self::OPEN === $above && !self::present($root.'/'.$path));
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
        // @mago-expect lint:no-error-control-operator -- a folder not empty is kept: what is still in it is the user's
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
