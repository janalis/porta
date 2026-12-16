<?php

declare(strict_types=1);

namespace Porta\Filesystem;

use Porta\Support\JsonFile;
use Symfony\Component\Filesystem\Filesystem;

/**
 * The moves, removals and makes of ours the server has not answered yet,
 * kept past the session in the order they were made: quit with one still
 * on its way — the link down, no plugin yet — and the next session would
 * have it here only, the server's next listing putting back what was moved
 * or removed. Read back as the project opens, each is queued again, before
 * anything that session changes and before what was written and is sent
 * again ({@see UnsentWrites}), which is kept by the name it has after them.
 *
 * Answered — made, or refused and said — one is no longer kept. What the
 * server made of one sent as the session ended is not known: a move or a
 * removal it did is refused, said, the second time; a make is asked plainly,
 * as a make lost with the link is ({@see RemoteFilesystem}'s mkdirs()).
 *
 * Kept in the cache's own `.porta/`, beside the index, as JSON lines — each
 * change one line as it is queued, one more as it is answered: a tree of a
 * thousand folders made costs a thousand lines, not a thousand files each
 * holding all of them. Read back, and the file gone, as the project opens;
 * no file while nothing is on its way.
 *
 * @psalm-type Over = array{dir: bool, size: int, mtime: int, fetched: bool}
 * @psalm-type Change = array{kind: 'move'|'remove'|'make', path: string, to: string, dir: bool, over: Over|null}
 */
final class UnsentChanges
{
    private const string FILE = '.porta/remote-unsent-changes.jsonl';

    /** Where a build before kept them, as one JSON list in order — read once, and gone */
    private const string BEFORE = '.porta/remote-unsent-changes.json';

    /** @var array<int, Change> each change on its way, by the number it was queued at */
    private array $queued = [];

    /** Whether the file may lack a line — one failed to write: written whole by the next */
    private bool $behind = false;

    public function __construct(
        private readonly string $root,
        private readonly Filesystem $fs,
    ) {}

    /**
     * The project is a remote one, opening: what the session before left on
     * its way, asked again in the order it was made — each kept again as it
     * is queued.
     *
     * @param \Closure(string, string, Over|null, int|null): void $move   from, to, what the server held there — and, of
     *                                                                   what it may never have had, the size its upload
     *                                                                   has, had it landed
     * @param \Closure(string, bool): void                    $remove what, whether a folder
     * @param \Closure(string): void                          $make
     * @param list<string>                                    $new    what is still to be sent as new: a move that ends
     *                                                                there may be of what never reached the server —
     *                                                                or did, its answer lost
     */
    public function open(\Closure $move, \Closure $remove, \Closure $make, array $new = []): void
    {
        $file = $this->root.'/'.self::FILE;
        $before = $this->root.'/'.self::BEFORE;
        // A build before kept one list, in order — or, just before, these lines under that name.
        $document = JsonFile::read($before);
        $left = [
            ...(null !== $document && \array_is_list($document) ? \array_map(self::change(...), $document) : self::left(JsonFile::readLines($before))),
            ...self::left(JsonFile::readLines($file)),
        ];
        // Each is kept again, by its number now, as it is queued — the file not removed: written whole by the next.
        $this->behind = !JsonFile::writeLinesInProject($this->fs, $this->root, $file, []);
        JsonFile::writeLinesInProject($this->fs, $this->root, $before, []);
        $mayBeNothing = self::mayBeNothing(\array_values(\array_filter($left)), $new);
        foreach (\array_values(\array_filter($left)) as $at => $change) {
            match ($change['kind']) {
                'move' => $move($change['path'], $change['to'], $change['over'], self::size($this->root, $mayBeNothing[$at] ?? null)),
                'remove' => $remove($change['path'], $change['dir']),
                'make' => $make($change['path']),
            };
        }
    }

    /**
     * Change $change queued at number $number: kept till it is answered.
     *
     * @param Change $change
     */
    public function queued(int $number, array $change): void
    {
        $this->queued[$number] = $change;
        $this->write([['queued' => $number] + $change]);
    }

    /** The change queued at number $number answered — or none was kept: no longer kept. */
    public function answered(int $number): void
    {
        $kept = \array_key_exists($number, $this->queued);
        unset($this->queued[$number]);
        $kept ? $this->write([['answered' => $number]]) : null;
    }

    /**
     * What a change in the file reads as — none, where it is not one Porta
     * wrote: a name the server's could not be, never `..` nor Porta's own,
     * nor what is not a change. A file edited by hand moves nothing else.
     *
     * @return Change|null
     */
    private static function change(mixed $read): ?array
    {
        $change = \is_array($read) ? $read : [];
        // @mago-expect analysis:mixed-assignment -- read from JSON, narrowed below
        $kind = $change['kind'] ?? null;
        // @mago-expect analysis:mixed-assignment -- read from JSON, narrowed below
        $path = $change['path'] ?? null;
        // @mago-expect analysis:mixed-assignment -- read from JSON, narrowed below
        $to = $change['to'] ?? '';
        // @mago-expect analysis:mixed-assignment -- read from JSON, narrowed below
        $dir = $change['dir'] ?? false;
        $over = self::over($change['over'] ?? null);
        $valid =
            \in_array($kind, ['move', 'remove', 'make'], strict: true)
            && \is_string($path)
            && RemotePaths::syncable($path)
            && \is_string($to)
            && ('move' !== $kind || RemotePaths::syncable($to))
            && \is_bool($dir);

        return $valid ? ['kind' => $kind, 'path' => $path, 'to' => $to, 'dir' => $dir, 'over' => $over] : null;
    }

    /** @return Over|null */
    private static function over(mixed $read): ?array
    {
        $over = \is_array($read) ? $read : [];
        // @mago-expect analysis:mixed-assignment -- read from JSON, narrowed below
        $dir = $over['dir'] ?? null;
        // @mago-expect analysis:mixed-assignment -- read from JSON, narrowed below
        $size = $over['size'] ?? null;
        // @mago-expect analysis:mixed-assignment -- read from JSON, narrowed below
        $mtime = $over['mtime'] ?? null;
        // @mago-expect analysis:mixed-assignment -- read from JSON, narrowed below
        $fetched = $over['fetched'] ?? null;

        return (
            \is_bool($dir) && \is_int($size) && \is_int($mtime) && \is_bool($fetched)
                ? ['dir' => $dir, 'size' => $size, 'mtime' => $mtime, 'fetched' => $fetched]
                : null
        );
    }

    /**
     * $lines added to the file — or, one failed before, the file written
     * whole; nothing on its way, no file. A name JSON cannot hold, not UTF-8,
     * is not kept: the rest is. A write that fails is made good by the next.
     *
     * @param list<array<array-key, mixed>> $lines
     */
    private function write(array $lines): void
    {
        $file = $this->root.'/'.self::FILE;
        $utf8 = static fn (array $line): bool => \mb_check_encoding(\implode('', \array_filter($line, \is_string(...))), encoding: 'UTF-8');
        // The whole only when it must be: a change is a line, not a walk of all that is on its way.
        $this->behind = !(
            $this->behind || [] === $this->queued
                ? JsonFile::writeLinesInProject(
                    $this->fs,
                    $this->root,
                    $file,
                    \array_values(\array_filter(
                        \array_map(static fn (int $number, array $change): array => ['queued' => $number] + $change, \array_keys($this->queued), $this->queued),
                        $utf8,
                    )),
                )
                : JsonFile::appendInProject($this->fs, $this->root, $file, \array_values(\array_filter($lines, $utf8)))
        );
    }

    /**
     * What lines keep, in the order queued: each queued and not answered since.
     *
     * @param list<mixed> $lines
     *
     * @return list<Change|null>
     */
    private static function left(array $lines): array
    {
        $left = [];
        // @mago-expect analysis:mixed-assignment -- a decoded line, narrowed below
        foreach ($lines as $line) {
            $read = \is_array($line) ? $line : [];
            // @mago-expect analysis:mixed-assignment -- read from JSON, narrowed below
            $queued = $read['queued'] ?? null;
            // @mago-expect analysis:mixed-assignment -- read from JSON, narrowed below
            $answered = $read['answered'] ?? null;
            \is_int($queued) ? ($left[$queued] = self::change($read)) : null;
            unset($left[\is_int($answered) ? $answered : -1]); // numbers count from 1
        }

        return \array_values($left);
    }

    /**
     * Of $changes, the moves — by place — of what may never have reached the
     * server, with the name it is to be sent as: one whose name, through the
     * moves after it, is one $new still to be sent as new. Read from the last back: before a move its target's
     * name was its source's; before a removal, the name held something else.
     *
     * @param list<Change> $changes
     * @param list<string> $new
     *
     * @return array<int, string>
     */
    private static function mayBeNothing(array $changes, array $new): array
    {
        $fresh = \array_combine($new, $new);
        $places = [];
        foreach (\array_reverse($changes, preserve_keys: true) as $at => $change) {
            $moved = 'move' === $change['kind'];
            $sentAs = $fresh[$change['to']] ?? null; // only a move goes to a name: the others' is ''
            $fresh = RemotePaths::without($fresh, $change['path']);
            $fresh = $moved ? RemotePaths::movedKeys($fresh, $change['to'], $change['path']) : $fresh;
            null === $sentAs ? null : ($places[$at] = $sentAs);
        }

        return $places;
    }

    /** The size of the file at $relative under $root — none for no name; -1, which no file has, for none there. */
    private static function size(string $root, ?string $relative): ?int
    {
        return null === $relative ? null : (int) (\is_file($root.'/'.$relative) ? \filesize($root.'/'.$relative) : -1);
    }
}
