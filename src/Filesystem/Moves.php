<?php

declare(strict_types=1);

namespace Porta\Filesystem;

use Symfony\Component\Filesystem\Exception\IOException;
use Symfony\Component\Filesystem\Filesystem;

/**
 * A move made whole, by rename(2) — never by the mirror Symfony's rename()
 * falls back to whenever rename(2) refuses a folder, a copy that can fail
 * halfway, write through a link in the target, copy a tree into itself,
 * empty the folder a link points at, or throw past every IOException catch.
 * Local and remote projects alike.
 */
final class Moves
{
    /**
     * $from moved to $to. A folder is not moved into itself, nor onto a
     * folder it is in, nor onto a file or a link to a folder; a link is not
     * moved onto a folder; nothing is moved onto itself by another path (a
     * hard link, a link above): rename(2) would do nothing. A folder moved,
     * overwriting, onto another replaces it: the one there is set aside, and
     * removed — links in it as names — only once the move is made; put back
     * if it is not. Symfony moves only a file, a link, or a folder to
     * another disk (EXDEV), which rename(2) cannot reach.
     */
    public static function whole(Filesystem $fs, string $from, string $to, bool $overwrite): void
    {
        $same = self::sameFile($from, $to); // true: a case-only rename on a case-insensitive disk; null: not known
        self::refuse($from, $to, $same);
        $folder = !\in_array(false, [\is_dir($from), !\is_link($from)], strict: true);
        $oneDisk = self::oneDisk($from, $to);
        // Onto a folder on another disk, Symfony's mirror is the only way there: it replaces it, as before.
        $replaced = !\in_array(false, [$overwrite, false === $same, $folder, $oneDisk, \is_dir($to), !\is_link($to)], strict: true);
        $aside = \array_map(static fn (): string => \dirname($to).'/.porta-replaced-'.\bin2hex(\random_bytes(4)), \array_filter([$replaced]));
        \array_map(static fn (string $at) => self::renamed($to, $at), $aside);
        // A folder onto nothing — or onto itself in another case — is moved by rename(2) too, but to another disk.
        $alone = [] !== $aside || !\in_array(false, [$folder, $oneDisk, \in_array(true, [true === $same, !self::there($to)], strict: true)], strict: true);
        if ($alone && !\is_dir(\dirname($to))) {
            $fs->mkdir(\dirname($to)); // made, as the mirror made it: a folder moves into a folder new to the project
        }
        try {
            $alone ? self::renamed($from, $to) : $fs->rename($from, $to, $overwrite);
        } catch (IOException $e) {
            \array_map(static fn (string $at) => self::renamed($at, $to), $aside); // not moved: what was there is again — if it cannot be, the error names where it is
            throw $e;
        }
        \array_map(static fn (string $at) => self::removeAside($fs, $at), $aside);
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
            '"%s" is already there, by another path.' => !\in_array(false, [true === $same, $from !== $to, !self::respelled($from, $to)], strict: true),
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

    /**
     * Whether $to is $from respelled: in the same folder, the name in another
     * case or another Unicode form (NFD, as macOS may store it) — what a
     * case-insensitive, normalising disk takes for the same name.
     */
    private static function respelled(string $from, string $to): bool
    {
        $fold = static function (string $path): string {
            $name = \Normalizer::normalize(\basename($path));

            return \mb_strtolower(\is_string($name) ? $name : \basename($path));
        };

        // The same name, byte for byte, is no respelling: rename(2) would do nothing.
        return \basename($from) !== \basename($to) && \realpath(\dirname($from)) === \realpath(\dirname($to)) && $fold($from) === $fold($to);
    }

    /** Whether $from is a link to $to itself: rename(2) would put the link in its place, and what it held is gone. */
    private static function pointsAt(string $from, string $to): bool
    {
        $link = \is_link($from) && !\is_link($to) && \is_file($to) ? [\stat($from), \stat($to)] : [false, false];

        return false !== $link[0] && false !== $link[1] && [$link[0]['dev'], $link[0]['ino']] === [$link[1]['dev'], $link[1]['ino']];
    }

    /** Whether $to's nearest folder there is on $from's disk: where it is not, or is not known, Symfony moves it. */
    private static function oneDisk(string $from, string $to): bool
    {
        $at = \dirname($to);
        while (!\is_dir($at) && \dirname($at) !== $at) {
            $at = \dirname($at);
        }
        $here = \file_exists($from) ? \stat($from) : false;
        $there = \is_dir($at) ? \stat($at) : false;

        return false !== $here && false !== $there && $here['dev'] === $there['dev'];
    }

    /** Whether anything — a link to nothing too — stands at $path. */
    private static function there(string $path): bool
    {
        return \file_exists($path) || \is_link($path);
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
        try {
            $renamed = \rename($from, $to);
        } finally {
            \restore_error_handler();
        }
        if (!$renamed) {
            throw new IOException(\sprintf('Cannot rename "%s" to "%s": %s', $from, $to, $why), path: $to);
        }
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
