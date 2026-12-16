<?php

declare(strict_types=1);

namespace Porta\Filesystem;

use Porta\Support\JsonFile;
use Symfony\Component\Filesystem\Exception\IOExceptionInterface;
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
 * Kept in the cache's own `.porta/`, beside the index; no file while nothing
 * is unsent.
 */
final class UnsentWrites
{
    private const string FILE = '.porta/remote-unsent.json';

    /** @var array<array-key, bool> what was last written: path => new, made here where nothing was */
    private array $saved = [];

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
        $read = JsonFile::read($this->root.'/'.self::FILE) ?? [];
        // Only a flag of a name the server's could be — never `..`, nor Porta's own: a file edited by hand sends nothing else.
        $left = \array_filter(\array_filter($read, \is_bool(...)), static fn (int|string $relative): bool => RemotePaths::syncable((string) $relative), \ARRAY_FILTER_USE_KEY);
        $this->saved = $left;

        return $left;
    }

    /**
     * Write what is unsent now, if it changed since; nothing, no file. One
     * that fails is tried again by the next: a save never throws into the loop.
     *
     * @param array<array-key, bool> $written
     */
    public function save(array $written): void
    {
        if ($written === $this->saved) {
            return;
        }
        // A name JSON cannot hold — not UTF-8: a Latin-1 server's — is not kept, as the index keeps none: the rest is.
        $kept = \array_filter($written, static fn (int|string $relative): bool => \mb_check_encoding((string) $relative, encoding: 'UTF-8'), \ARRAY_FILTER_USE_KEY);
        // @mago-expect lint:no-empty-catch-clause -- left over, it is tried again at the next save
        try {
            $file = $this->root.'/'.self::FILE;
            [] === $kept ? JsonFile::removeInProject($this->fs, $this->root, $file) : null;
            $this->saved = [] === $kept || JsonFile::writeInProject($this->fs, $this->root, $file, $kept) ? $written : $this->saved;
        } catch (IOExceptionInterface) {
        }
    }
}
