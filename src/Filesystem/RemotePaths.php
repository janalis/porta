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
        $names = \is_dir($dir) ? self::list($dir) : false; // one that cannot be read: none, quietly

        return \array_values(\array_filter(false === $names ? [] : $names, self::isName(...)));
    }

    /**
     * Every path under $root that syncs, as it stands — but for a link, the
     * user's whatever stands there, never looked into.
     *
     * @return list<string>
     */
    public static function tree(string $root, string $dir = ''): array
    {
        $paths = [];
        foreach (self::names('' === $dir ? $root : $root.'/'.$dir) as $name) {
            $relative = self::join($dir, $name);
            $absolute = $root.'/'.$relative;
            if (self::syncable($relative) && !\is_link($absolute)) {
                $paths[] = $relative;
                \array_push($paths, ...\is_dir($absolute) ? self::tree($root, $relative) : []);
            }
        }

        return $paths;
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
     * The stamp index entry $entry was listed at, its content fetched here or not; a folder has none.
     *
     * @param array{dir: bool, size: int, mtime: int, fetched: bool}|null $entry
     */
    public static function stampOf(?array $entry): ?RemoteStamp
    {
        return null === $entry || $entry['dir'] ? null : new RemoteStamp($entry['size'], $entry['mtime']);
    }

    /** The name directly in folder $dir that $path is, or is under; null when it is in none. */
    public static function childOf(string $dir, string $path): ?string
    {
        while ('' !== $path && $dir !== self::parent($path)) {
            $path = self::parent($path);
        }

        return '' === $path ? null : $path;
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
     * $keyed without what is at or under any of $relatives — in one pass,
     * each key's parents looked up: a listing may drop thousands of names.
     *
     * @template T
     *
     * @param array<array-key, T> $keyed
     * @param list<string>        $relatives
     *
     * @return array<array-key, T>
     */
    public static function withoutEach(array $keyed, array $relatives): array
    {
        if ([] === $relatives) {
            return $keyed; // most listings, nothing went: no pass (a shortcut — without it, the same)
        }
        $gone = \array_flip($relatives);

        // The root is a parent of all, gone only as itself — as without('') has it, for relative keys.
        return \array_filter(
            $keyed,
            static function (int|string $key) use ($gone): bool {
                for ($path = (string) $key; !\array_key_exists($path, $gone); $path = $up) {
                    $up = self::parent($path);
                    if ('' === $up) {
                        return true;
                    }
                }

                return false;
            },
            \ARRAY_FILTER_USE_KEY,
        );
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
     * The folders a file written at $relative is made in, top down: those not
     * here yet, and above them those here whose make the server refused —
     * {@see toMake()} goes by what is here, and they are.
     *
     * @param \Closure(string): bool $refused
     *
     * @return list<string>
     */
    public static function above(string $root, ?string $relative, \Closure $refused): array
    {
        $refusedAbove = \array_filter(\array_map(\strval(...), \array_keys(self::withFolders([self::parent((string) $relative)]))), $refused);

        return [...\array_reverse($refusedAbove), ...\array_slice(self::toMake($root, $relative), offset: 0, length: -1)];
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
     * $paths by byte, whatever the locale.
     *
     * @param list<string> $paths
     *
     * @return list<string>
     */
    public static function sorted(array $paths): array
    {
        \sort($paths, \SORT_STRING);

        return $paths;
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

    /**
     * Whether $relative is new in $written — made here where nothing was,
     * its upload not landed — or is $made so now.
     *
     * @param array<array-key, bool> $written
     */
    public static function isNew(array $written, string $relative, bool $made = false): bool
    {
        return $made || true === ($written[$relative] ?? null);
    }

    /**
     * What $target and, $from being a folder, what it holds would be at
     * $target, that is new: not $seen — here, or known as the server's.
     * Nothing for no $target.
     *
     * @param \Closure(string): bool $seen
     *
     * @return list<string>
     */
    public static function fresh(?string $target, string $from, \Closure $seen): array
    {
        if (null === $target) {
            return []; // asked first: the tree is not walked for nothing
        }
        $under = \is_dir($from) ? self::tree($from) : []; // through a link nothing is sent: what is under it is never asked
        $paths = [$target, ...\array_map(static fn (string $relative): string => self::join($target, $relative), $under)];

        return \array_values(\array_filter($paths, static fn (string $path): bool => !$seen($path)));
    }

    /** {@see RemoteStamp::absent()} for a file $new here, to a $transport that refuses then; else $otherwise. */
    // @mago-expect lint:no-boolean-flag-parameter -- whether the file is new is the one fact told
    public static function against(bool $new, RemoteTransport $transport, ?RemoteStamp $otherwise): ?RemoteStamp
    {
        return $new && $transport->refusesOverwrite() ? RemoteStamp::absent() : $otherwise;
    }

    /**
     * $retry with what was at or under $from now at $to — each moved asked
     * again by poll $by at the latest: where it is now, its refusals start
     * again.
     *
     * @param array<array-key, int> $retry path => the poll it is due
     *
     * @return array<array-key, int>
     */
    public static function movedRetries(array $retry, string $from, string $to, int $by): array
    {
        $moved = self::movedKeys($retry, $from, $to);

        return \array_replace($moved, \array_map(static fn (int $due): int => \min($due, $by), \array_diff_key($moved, $retry)));
    }

    /**
     * $source moved to $target on the server: onto a name the server was not
     * $seen to hold, nothing may be there, and what is is someone else's.
     * Only the name itself is proof: an upload of ours on its way is not —
     * one of a new file is refused exactly when theirs is there — nor a file
     * of ours moved into a folder, which says nothing of what else is in it.
     * A move asked when it need not be is refused and said, and loses
     * nothing; one not asked can replace what nobody here saw. Whether a
     * change of case names the same file is the transport's to tell.
     *
     * @return \Closure(RemoteTransport, \Closure(?string): void): void
     */
    // @mago-expect lint:no-boolean-flag-parameter -- whether the name is seen is the one fact told
    public static function move(string $source, string $target, bool $seen): \Closure
    {
        return $seen
            ? static fn (RemoteTransport $transport, \Closure $answered) => $transport->rename($source, $target, $answered)
            : static fn (RemoteTransport $transport, \Closure $answered) => $transport->renameOntoNothing($source, $target, $answered);
    }

    /** Whether $transport replaces a folder with one moved onto it; no transport moves nothing, and refuses nothing. */
    public static function replacesFolders(?RemoteTransport $transport): bool
    {
        return $transport?->replacesFolders() ?? true;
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
     * Whether $target is not sent: what only the target
     * held, a folder copied over one holding more, which the server has and
     * nothing was written to here since it last landed: the server has what
     * is here, or more. Sent, a placeholder would empty the server's, and a
     * copy fetched before would be checked against a stamp that may have moved.
     *
     * @param array<array-key, bool> $written {@see RemoteFilesystem}'s: what was written here, until it lands
     */
    public static function leftAsItIs(array $written, RemoteIndex $index, string $target, ?string $from): bool
    {
        return null !== $from && !\array_key_exists($target, $written) && null !== $index->get($target) && !\file_exists($from);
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
