<?php

declare(strict_types=1);

namespace Porta\Filesystem;

use Porta\Support\JsonFile;
use Symfony\Component\Filesystem\Exception\IOExceptionInterface;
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
 * Kept in the cache's own `.porta/`, beside the index; no file while nothing
 * is on its way.
 *
 * @psalm-type Over = array{dir: bool, size: int, mtime: int, fetched: bool}
 * @psalm-type Change = array{kind: 'move'|'remove'|'make', path: string, to: string, dir: bool, over: Over|null}
 */
final class UnsentChanges
{
    private const string FILE = '.porta/remote-unsent-changes.json';

    /** @var array<int, Change> each change on its way, by the number it was queued at */
    private array $queued = [];

    /** @var array<array-key, mixed> what the file holds */
    private array $saved = [];

    public function __construct(
        private readonly string $root,
        private readonly Filesystem $fs,
    ) {}

    /**
     * The project is a remote one, opening: what the session before left on
     * its way, asked again in the order it was made — each kept again as it
     * is queued.
     *
     * @param \Closure(string, string, Over|null): void $move   from, to, what the server held there
     * @param \Closure(string, bool): void              $remove what, whether a folder
     * @param \Closure(string): void                    $make
     */
    public function open(\Closure $move, \Closure $remove, \Closure $make): void
    {
        $this->saved = JsonFile::read($this->root.'/'.self::FILE) ?? [];
        foreach (\array_filter(\array_map(self::change(...), $this->saved)) as $change) {
            match ($change['kind']) {
                'move' => $move($change['path'], $change['to'], $change['over']),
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
        $this->save();
    }

    /** The change queued at number $number answered — or none was kept: no longer kept. */
    public function answered(int $number): void
    {
        unset($this->queued[$number]);
        $this->save();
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

    /** Write what is on its way now, if it changed; nothing, no file. One that fails is tried again by the next. */
    private function save(): void
    {
        // Keyed by number, which JSON keeps as an object: listed in order, a name of digits stays a string.
        $kept = \array_values(\array_filter($this->queued, static fn (array $change): bool => \mb_check_encoding($change['path'].$change['to'], encoding: 'UTF-8')));
        if ($kept === $this->saved) {
            return;
        }
        // @mago-expect lint:no-empty-catch-clause -- left over, it is tried again at the next save
        try {
            $file = $this->root.'/'.self::FILE;
            [] === $kept ? JsonFile::removeInProject($this->fs, $this->root, $file) : null;
            $this->saved = [] === $kept || JsonFile::writeInProject($this->fs, $this->root, $file, $kept) ? $kept : $this->saved;
        } catch (IOExceptionInterface) {
        }
    }
}
