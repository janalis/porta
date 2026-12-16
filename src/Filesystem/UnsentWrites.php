<?php

declare(strict_types=1);

namespace Porta\Filesystem;

use Porta\Support\JsonFile;
use Symfony\Component\Filesystem\Filesystem;

/**
 * What was written here and has not reached the server, kept past the
 * session: quit with a save still unsent — the link down, the server
 * refusing — and the next session would hold the user's bytes here as
 * nothing to send, and a listing of a newer copy there would land over them.
 * Read back as the project opens, it is sent again once the server can be
 * reached ({@see RemoteFilesystem}'s transport()), before anything is
 * listed, as a save of it is: against what the server had, so a copy changed there since
 * is a conflict, said, not written over.
 *
 * Kept in the cache's own `.porta/`, beside the index, as JSON lines — one
 * per path as its flag is set, one as it goes: a thousand files written cost
 * a thousand lines, not a thousand files each holding all of them. Written
 * whole as the project opens; no file while nothing is unsent.
 */
final class UnsentWrites
{
    private const string FILE = '.porta/remote-unsent.jsonl';

    /** Where a build before kept them, as one JSON object: path => new — read once, and gone */
    private const string BEFORE = '.porta/remote-unsent.json';

    /** @var array<array-key, bool> what was last written: path => new, made here where nothing was */
    private array $saved = [];

    /** Whether the file may lack a line — one failed to write: written whole by the next */
    private bool $behind = false;

    public function __construct(
        private readonly string $root,
        private readonly Filesystem $fs,
    ) {}

    /**
     * The project is a remote one, opening: what the session before left
     * unsent, path => whether it is new.
     *
     * @return array<array-key, bool>
     */
    public function open(): array
    {
        $file = $this->root.'/'.self::FILE;
        $before = $this->root.'/'.self::BEFORE;
        // A build before kept one object, path => new — or, just before, these lines under that name: a line alone
        // decodes as an object too, but its `path` is a name, never a flag.
        $document = JsonFile::read($before);
        $whole = null !== $document && !\is_string($document['path'] ?? null);
        $read = $whole ? $document : [];
        $lines = [...($whole ? [] : JsonFile::readLines($before)), ...JsonFile::readLines($file)];
        JsonFile::writeLinesInProject($this->fs, $this->root, $before, []);
        // @mago-expect analysis:mixed-assignment -- a decoded line, narrowed below
        foreach ($lines as $line) {
            $set = \is_array($line) ? $line : [];
            // @mago-expect analysis:mixed-assignment -- read from JSON, narrowed below
            $path = $set['path'] ?? null;
            // @mago-expect analysis:mixed-assignment -- read from JSON, narrowed below
            $new = $set['new'] ?? null;
            $at = \is_string($path) ? $path : '';
            $read = \array_key_exists('new', $set) ? \array_replace($read, [$at => $new]) : \array_diff_key($read, [$at => true]);
        }
        // Only a flag of a name the server's could be — never `..`, nor Porta's own: a file edited by hand sends nothing else.
        $left = \array_filter(\array_filter($read, \is_bool(...)), static fn (int|string $relative): bool => RemotePaths::syncable((string) $relative), \ARRAY_FILTER_USE_KEY);
        $this->behind = true; // written whole by the next save: what a session left, and nothing of a hand's
        $this->save($left);

        return $left;
    }

    /**
     * Write what is unsent now, if it changed since: what changed, added to
     * the file — or, one write failed before, the whole; nothing, no file.
     * One that fails is made good by the next: a save never throws into the
     * loop.
     *
     * @param array<array-key, bool> $written
     */
    public function save(array $written): void
    {
        // What changed, compared in C: a save is a line or two, not a walk of all that is unsent.
        $set = \array_diff_assoc($written, $this->saved);
        $gone = \array_diff_key($this->saved, $written);
        if ([] === $set && [] === $gone && !$this->behind) {
            return;
        }
        $this->saved = $written;
        $file = $this->root.'/'.self::FILE;
        $this->behind = !(
            $this->behind || [] === $written
                ? JsonFile::writeLinesInProject($this->fs, $this->root, $file, self::lines($written))
                : JsonFile::appendInProject($this->fs, $this->root, $file, [
                    ...self::lines($set),
                    ...\array_map(static fn (int|string $relative): array => ['path' => (string) $relative], \array_keys(self::utf8($gone))),
                ])
        );
    }

    /**
     * @param array<array-key, bool> $flags
     *
     * @return list<array{path: string, new: bool}>
     */
    private static function lines(array $flags): array
    {
        return \array_map(static fn (int|string $relative): array => ['path' => (string) $relative, 'new' => $flags[$relative]], \array_keys(self::utf8($flags)));
    }

    /**
     * Of $flags, those of a name JSON can hold — not UTF-8, a Latin-1 server's, is not kept, as the index keeps none: the rest is.
     *
     * @param array<array-key, bool> $flags
     *
     * @return array<array-key, bool>
     */
    private static function utf8(array $flags): array
    {
        return \array_filter($flags, static fn (int|string $relative): bool => \mb_check_encoding((string) $relative, encoding: 'UTF-8'), \ARRAY_FILTER_USE_KEY);
    }
}
