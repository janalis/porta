<?php

declare(strict_types=1);

namespace Porta\Filesystem;

use Symfony\Component\Filesystem\Exception\IOException;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Filesystem\Path;

/**
 * A move made whole, by rename(2) — not by the mirror Symfony's rename()
 * falls back to whenever rename(2) refuses a folder, onto whatever is there:
 * a copy that can fail halfway, write through a link in the target, copy a
 * tree into itself, empty the folder a link points at, or throw past every
 * IOException catch. Local and remote projects alike.
 */
final class Moves
{
    /**
     * $from moved to $to. A folder is not moved into itself, nor onto a
     * folder it is in, nor onto a file or a link to a folder; a link is not
     * moved onto a folder, nor onto the file it points at. A folder moved,
     * overwriting, onto another — or a link onto anything on another disk —
     * replaces it: the one there is set aside —
     * on its own disk — and removed, links in it as names, only once the
     * move is made; put back if it is not. A folder or a link goes by
     * rename(2) onto nothing there, folders above it made as the mirror made
     * them (removed again if it does not move); refused as across disks — by
     * the error or by the devices — Symfony copies a folder onto nothing, no
     * link of the target's to write through, a half copy removed, and a link
     * is made again there; never the same entry by another path. Symfony's
     * rename() moves a file; whatever is there, a link to nothing or an
     * unreadable file too, is refused without $overwrite. A move that
     * moved nothing — the same entry by another path: a link above it, a
     * hard link — is refused once rename(2) has done nothing.
     */
    // @mago-expect lint:no-boolean-flag-parameter -- the caller's answer to 'overwrite?', as Symfony's rename() takes it
    public static function whole(Filesystem $fs, string $from, string $to, bool $overwrite): void
    {
        $same = self::sameFile($from, $to); // true: a respelling on a case-insensitive disk, or the same entry
        self::refuse($from, $to, $same);
        if (!\in_array(false, [!$overwrite, true !== $same, self::there($to)], strict: true)) { // a link to nothing, an unreadable file: Symfony sees nothing there
            throw new IOException(\sprintf('Cannot rename because the target "%s" already exists.', $to), path: $to);
        }
        $folder = !\in_array(false, [\is_dir($from), !\is_link($from)], strict: true);
        // A link too, across disks: made again there, it does not overwrite; on one disk rename(2) replaces in one step.
        $taken = $folder ? \is_dir($to) && !\is_link($to) && false === $same : \is_link($from) && true !== $same && self::there($to) && self::otherDisk($from, $to);
        $replaced = $overwrite && $taken;
        $aside = \array_map(static fn (): string => \dirname($to).'/.porta-replaced-'.\bin2hex(\random_bytes(4)), \array_filter([$replaced]));
        \array_map(static fn (string $at) => self::renamed($to, $at), $aside);
        $byName =
            [] !== $aside
            || match (true) {
                $folder => \in_array(true, [true === $same, !self::there($to)], strict: true),
                default => \is_link($from) && ($overwrite || !self::there($to)),
            };
        $made = $byName ? self::parentsMade($fs, $to) : null;
        $empty = !self::there($to); // anything at $to after a failure, a copy made: removed
        try {
            $copied = $byName && self::moved($fs, $from, $to);
            $byName ? null : $fs->rename($from, $to, $overwrite);
        } catch (\RuntimeException $e) { // not only IOException: a copy across disks that could not read a folder or a link
            \array_map(static fn () => self::removeIfCan($fs, $to), \array_filter([$empty && self::there($to)])); // what a copy across disks made, halfway
            \array_map(static fn (string $at) => self::renamed($at, $to), $aside); // not moved: what was there is again — if it cannot be, the error names where it is
            self::removeEmpty($made, $to);
            throw $e instanceof IOException ? $e : new IOException($e->getMessage(), previous: $e, path: $to);
        }
        if (true === $same && $from !== $to && \is_readable(\dirname($from)) && \in_array(\basename($from), (array) \scandir(\dirname($from)), strict: true)) {
            throw new IOException(\sprintf('"%s" is already there, by another path.', $from), path: $to); // nothing moved: the caller records nothing
        }
        \array_map(static fn (string $at) => self::removeIfCan($fs, $at), $aside);
        \array_map(static fn () => self::removeIfCan($fs, $from), \array_filter([$copied])); // copied whole, the move stands: what of $from cannot go is left, seen where it was
    }

    /**
     * $from — a folder or a link — moved by rename(2) onto nothing there.
     * Refused as across disks (bind mounts and overlayfs layers on one
     * device too), a folder is copied there by Symfony, onto nothing, and a
     * link made again there: true, and $from is the caller's to remove
     * once the move stands.
     */
    private static function moved(Filesystem $fs, string $from, string $to): bool
    {
        $pointing = \is_link($from) ? self::absolute((string) \readlink($from), \dirname($from)) : ''; // read before it moves
        // A link on another disk is not handed to PHP's rename(), which copies what it points at there.
        $why = \is_link($from) && self::otherDisk($from, $to) ? 'on a different disk' : self::tryRename($from, $to);
        $across = null !== $why && true !== self::sameFile($from, $to) && !self::mountPoint($from) && (1 === \preg_match('/cross-device|different disk/i', $why) || self::otherDisk($from, $to));
        self::refused($from, $to, $across ? null : $why);
        \array_map(static fn () => \is_link($from) ? $fs->symlink($pointing, $to) : $fs->mirror($from, $to), \array_filter([$across]));

        return $across;
    }

    /** A link's $target as it reaches it from $in, wherever it is made again: a relative one made absolute. */
    private static function absolute(string $target, string $in): string
    {
        return '' === $target || Path::isAbsolute($target) ? $target : \rtrim($in, characters: '/').'/'.$target; // '': not read, and refused
    }

    /** Whether $from is where a volume is mounted: never copied to another disk, and emptied. */
    private static function mountPoint(string $from): bool
    {
        return self::apart(\lstat($from), \stat(\dirname($from)));
    }

    /**
     * Whether the folder $from is in is on another device than the one $to
     * goes in — the error alone does not say so wherever it is translated
     * (Windows). Not $from's own: a mount point's is the volume's ({@see
     * mountPoint()}). A bind mount on one device is
     * told by the error.
     */
    private static function otherDisk(string $from, string $to): bool
    {
        return self::apart(\stat(\dirname($from)), \stat(\dirname($to)));
    }

    /**
     * Whether two stats are of two devices; false if either is not known.
     *
     * @param array<array-key, int>|false $one
     * @param array<array-key, int>|false $other
     */
    private static function apart(array|false $one, array|false $other): bool
    {
        return false !== $one && false !== $other && ($one['dev'] ?? 0) !== ($other['dev'] ?? 0);
    }

    /** The folders above $to made, outermost first: the outermost of them, or null for none. */
    private static function parentsMade(Filesystem $fs, string $to): ?string
    {
        $top = null;
        for ($at = \dirname($to); !\is_dir($at) && \dirname($at) !== $at; $at = \dirname($at)) {
            $top = $at;
        }
        $fs->mkdir(\dirname($to));

        return $top;
    }

    /** The folders made for a move that did not happen, from $to's up to $top, each removed while it is empty. */
    private static function removeEmpty(?string $top, string $to): void
    {
        for ($at = \dirname($to); null !== $top && 2 === \count((array) \scandir($at)); $at = \dirname($at)) {
            \rmdir($at);
            if ($at === $top) {
                break;
            }
        }
    }

    /** What whole() refuses before anything moves. */
    private static function refuse(string $from, string $to, ?bool $same): void
    {
        if (!\in_array(true, [true === $same, \is_link($from)], strict: true)) { // a link moves as a name
            RemotePaths::refuseIntoItself($from, $to);
        }
        if (!\in_array(false, [true !== $same, !\is_link($from), \is_dir($to), !\is_link($to)], strict: true)) {
            RemotePaths::refuseIntoItself($to, $from); // onto a folder it is in: replacing it would take it too
        }
        $why = \array_key_first(\array_filter([
            '"%s" is a link to it: it is not moved onto what it points at.' => self::pointsAt($from, $to),
            '"%s" is a link: it is not moved onto a folder.' => !\in_array(false, [\is_link($from), \is_dir($to), !\is_link($to)], strict: true),
            '"%s" is a folder: it is not moved onto a file.' => !\in_array(
                false,
                [\is_dir($from), !\is_link($from), \in_array(true, [\is_file($to), \is_link($to)], strict: true), !\is_dir($to)],
                strict: true,
            ),
            '"%s" is a folder: it is not moved onto a link to a folder, which would be written through.' => !\in_array(
                false,
                [\is_dir($from), !\is_link($from), \is_link($to), \is_dir($to)],
                strict: true,
            ),
        ]));
        if (null !== $why) {
            throw new IOException(\sprintf($why, $from), path: $to);
        }
    }

    /** Whether $from is a link to $to itself: rename(2) would put the link in its place, and what it held is gone. */
    private static function pointsAt(string $from, string $to): bool
    {
        $link = \is_link($from) && !\is_link($to) && \is_file($to) ? [\stat($from), \stat($to)] : [false, false];

        return false !== $link[0] && false !== $link[1] && [$link[0]['dev'], $link[0]['ino']] === [$link[1]['dev'], $link[1]['ino']];
    }

    /** Whether anything — a link to nothing too — stands at $path. */
    private static function there(string $path): bool
    {
        return \file_exists($path) || \is_link($path);
    }

    /** What a move left — what it replaced, or what is left of a copy's source — removed as far as it can be: the move stands. */
    private static function removeIfCan(Filesystem $fs, string $aside): void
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
        self::refused($from, $to, self::tryRename($from, $to));
    }

    /** Throws, saying $why, if $from was not renamed to $to. */
    private static function refused(string $from, string $to, ?string $why): void
    {
        if (null !== $why) {
            throw new IOException(\sprintf('Cannot rename "%s" to "%s": %s', $from, $to, $why), path: $to);
        }
    }

    /** $from renamed to $to by rename(2) alone: null, or why it was not. */
    private static function tryRename(string $from, string $to): ?string
    {
        $why = '';
        \set_error_handler(static function (int $level, string $message) use (&$why): bool {
            $why = $message;

            return true;
        });
        try {
            $renamed = \rename($from, $to);
        } finally {
            \restore_error_handler();
        }

        return $renamed ? null : $why;
    }

    /**
     * Whether $a and $b are the same entry — on the same device, the same
     * inode — as each is reached, a link itself and not what it points at;
     * null if either is not there, or its inode is not known (0: some FUSE
     * and Windows volumes).
     */
    private static function sameFile(string $a, string $b): ?bool
    {
        $one = self::there($a) ? \lstat($a) : false;
        $other = self::there($b) ? \lstat($b) : false;
        $known = !\in_array(false, [false !== $one, false !== $other, 0 !== ($one['ino'] ?? 0), 0 !== ($other['ino'] ?? 0)], strict: true);

        return $known ? [$one['dev'] ?? 0, $one['ino'] ?? 0] === [$other['dev'] ?? 0, $other['ino'] ?? 0] : null;
    }
}
