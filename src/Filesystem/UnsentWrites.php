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
 * reached, before anything is listed, as a save of it is: against what the server had, so a copy changed there since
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

    /** @var list<string> what the session before left unsent, until it is sent */
    private array $before = [];

    public function __construct(
        private readonly string $root,
        private readonly Filesystem $fs,
    ) {}

    /**
     * The project is a remote one, opening: what the session before left
     * unsent, path => whether it is new. Taken by {@see take()} once.
     *
     * @return array<string, bool>
     */
    public function open(): array
    {
        $read = JsonFile::read($this->root.'/'.self::FILE) ?? [];
        $left = \array_filter($read, \is_bool(...));
        $this->saved = $left;
        $this->before = RemotePaths::paths($left);

        return \array_combine($this->before, \array_values($left));
    }

    /**
     * What the session before left unsent — once: sent as the server is first reached.
     *
     * @return list<string>
     */
    public function take(): array
    {
        $before = $this->before;
        $this->before = [];

        return $before;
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
        // @mago-expect lint:no-empty-catch-clause -- left over, it is tried again at the next save
        try {
            $file = $this->root.'/'.self::FILE;
            [] === $written ? JsonFile::removeInProject($this->fs, $this->root, $file) : null;
            $this->saved = [] === $written || JsonFile::writeInProject($this->fs, $this->root, $file, $written) ? $written : $this->saved;
        } catch (IOExceptionInterface) {
        }
    }
}
