<?php

declare(strict_types=1);

namespace Porta\Filesystem;

/**
 * How a plugin reaches one kind of server — the ssh plugin over ssh, the ftp
 * plugin over curl. Core owns the rest: the cache, what is fetched when, the
 * order uploads go in and what a conflict means. A transport only moves bytes
 * and names, so a new kind of server is one subclass.
 *
 * Every verb answers through its callback, exactly once, from the event loop
 * — never by blocking, since the whole IDE runs on that loop. A failure is a
 * string: the message a person is shown, already in words they can act on.
 *
 * Paths are RELATIVE to the project's directory on the server, `''` being
 * that directory itself; {@see RemoteSpec::remotePath()} turns one into the
 * server's own. A path never holds `..` or a NUL, and core never sends one
 * outside the project — but it may hold anything else a file name can,
 * spaces and quotes included, so a transport that builds a command line
 * quotes every one.
 *
 * Handed over by {@see \Porta\Plugin\Api\RemoteProjectPlugin::remoteTransport()}.
 */
abstract class RemoteTransport
{
    /** @var (\Closure(): void)|null core's: list the server again, now */
    private ?\Closure $retry = null;

    /**
     * The entries of directory $path — not `.` and `..`.
     *
     * @param \Closure(list<RemoteEntry>|string): void $done
     */
    abstract public function list(string $path, \Closure $done): void;

    /**
     * The content of file $path.
     *
     * @param \Closure(RemoteFile|string): void $done
     */
    abstract public function fetch(string $path, \Closure $done): void;

    /**
     * Write $bytes to file $path, creating it when it is not there, and
     * answer its new stamp. With $expected, the file must still have that
     * stamp, and when it does not, nothing is written and the answer is null:
     * it changed on the server since it was fetched. A null $expected writes
     * whatever is there. {@see RemoteStamp::absent()} — sent only when
     * {@see refusesOverwrite()} says so — means nothing may be there: a file
     * at $path, or anything else, is answered null, nothing written.
     *
     * @param \Closure(RemoteStamp|string|null): void $done
     */
    abstract public function put(string $path, string $bytes, ?RemoteStamp $expected, \Closure $done): void;

    /**
     * Whether {@see put()} refuses — answers null, writes nothing — when sent
     * against {@see RemoteStamp::absent()} and something is at the path. Core
     * then sends a file made here that against it, so one someone else made
     * at that name meanwhile is not written over without a word. Not by
     * default: a transport written before this was asked would read that
     * stamp as one the file must have, and refuse every new file.
     */
    public function refusesOverwrite(): bool
    {
        return false;
    }

    /**
     * Whether {@see rename()} replaces a folder at $to with the folder moved
     * onto it. Not by default: core then refuses that move before anything
     * is moved, here or there — moved here first, the server's refusal left
     * the two apart.
     */
    public function replacesFolders(): bool
    {
        return false;
    }

    /** @param \Closure(?string): void $done null on success */
    abstract public function mkdir(string $path, \Closure $done): void;

    /**
     * Move $from to $to, replacing whatever is at $to. A transport may
     * refuse what it cannot replace safely: FTP replaces only a file or a
     * link onto a file or a link, and refuses a folder onto anything there.
     * A folder onto a folder is sent only when {@see replacesFolders()} says so.
     *
     * @param \Closure(?string): void $done null on success
     */
    abstract public function rename(string $from, string $to, \Closure $done): void;

    /**
     * {@see rename()} onto a name where core saw nothing on the server — a
     * folder never listed, a file it got since — so nothing may be there:
     * when something is, nothing moves and the answer says so. Core says it,
     * and keeps the moved file here, unsent. By default a plain rename: a
     * transport that cannot tell moves over what is there, as it always did.
     * A change of case only is asked here too: on a server that ignores case,
     * what is at $to may be $from itself, which is no refusal.
     *
     * @param \Closure(?string): void $done null on success
     */
    public function renameOntoNothing(string $from, string $to, \Closure $done): void
    {
        $this->rename($from, $to, $done);
    }

    /**
     * {@see mkdir()} of a folder new here — none at its name the last time its
     * folder was listed, or never listed — so nothing may be there: a make
     * says yes to a folder someone made since, whose content was never shown,
     * and removed here it would go with it. A transport that can refuses
     * anything there; by default, a plain make.
     *
     * @param \Closure(?string): void $done null on success
     */
    public function mkdirOntoNothing(string $path, \Closure $done): void
    {
        $this->mkdir($path, $done);
    }

    /**
     * Delete $path — with everything in it, when it is a directory.
     *
     * @param \Closure(?string): void $done null on success
     */
    // @mago-expect lint:no-boolean-flag-parameter -- whether it is a directory is the one fact the server needs, not a second responsibility
    abstract public function remove(string $path, bool $isDir, \Closure $done): void;

    /**
     * {@see remove()} of file $path as the server had it when it was last
     * fetched or saved, $expected its stamp: a file changed since — someone
     * else's save the tree never showed — is refused, untouched, as a save
     * over it is. A transport that can tells; by default, a plain remove.
     *
     * @param \Closure(?string): void $done null on success
     */
    public function removeUnchanged(string $path, RemoteStamp $expected, \Closure $done): void
    {
        $this->remove($path, false, $done);
    }

    /**
     * Every entry under directory $path, in one answer — not descending into
     * a directory named in $skip — each named by its path relative to $path.
     * What fills the cache with the whole tree, so go-to-file finds a file
     * nobody expanded the directory of.
     *
     * Optional: a transport that cannot answers false, and $done is never
     * called; the tree then fills as directories are shown.
     *
     * @param list<string>                             $skip directory names, matched at any depth
     * @param \Closure(list<RemoteEntry>|string): void $done
     */
    public function walk(string $path, array $skip, \Closure $done): bool
    {
        return false;
    }

    /**
     * Whether this transport answers {@see walk()} at all — asked before a
     * walk, since core first reads what to skip. By default, whether the
     * subclass overrides walk() or walkSkipping(), so one written before this
     * was asked keeps walking.
     */
    public function walks(): bool
    {
        return self::class !== new \ReflectionMethod($this, 'walk')->getDeclaringClass()->getName() || self::class !== new \ReflectionMethod($this, 'walkSkipping')->getDeclaringClass()->getName();
    }

    /**
     * {@see walk()}, also not descending into the directories at the PATHS in
     * $skipPaths — relative to $path, as the entries are: a vendor dir
     * composer.json moved, which a name would match elsewhere too.
     *
     * By default walk() by $skip, and what lies under $skipPaths dropped from
     * its answer: right, but the server still lists them. A transport that
     * can prune by path overrides this, and walk() calls it with none.
     *
     * @param list<string>                             $skip      directory names, matched at any depth
     * @param list<string>                             $skipPaths directory paths, relative to $path
     * @param \Closure(list<RemoteEntry>|string): void $done
     */
    public function walkSkipping(string $path, array $skip, array $skipPaths, \Closure $done): bool
    {
        return $this->walk($path, $skip, static function (array|string $answer) use ($done, $skipPaths): void {
            if (\is_string($answer)) {
                $done($answer);

                return;
            }
            /** @var list<RemoteEntry> $answer */
            $done(self::outside($answer, $skipPaths));
        });
    }

    /**
     * $entries but those at or under one of $paths.
     *
     * @param list<RemoteEntry> $entries
     * @param list<string>      $paths
     *
     * @return list<RemoteEntry>
     */
    protected static function outside(array $entries, array $paths): array
    {
        return \array_values(\array_filter($entries, static fn (RemoteEntry $entry): bool => !self::under($entry->name, $paths)));
    }

    /**
     * Whether $path is one of $paths or lies under one.
     *
     * @param list<string> $paths
     */
    protected static function under(string $path, array $paths): bool
    {
        return \array_any($paths, static fn (string $skipped): bool => $path === $skipped || \str_starts_with($path, $skipped.'/'));
    }

    /**
     * $argv as a command line that runs it on the server, in the project's
     * directory there, or null when this transport cannot run anything. What
     * lets Find in Files grep the server's files rather than the cache, which
     * holds only the ones opened. Building one must not run it, nor do
     * anything else: core builds one to learn whether it can, and may not
     * run it.
     *
     * @param list<string> $argv
     *
     * @return list<string>|null
     */
    public function remoteCommand(array $argv): ?array
    {
        return null;
    }

    /**
     * Whether $failure, which this transport answered, is the server refusing
     * the login. Core then asks again only after a long pause — or when this
     * transport says what stopped it changed ({@see retryNow()}) — since a
     * server that counts refused logins may lock the account out.
     */
    public function refusesLogin(string $failure): bool
    {
        return false;
    }

    /** Core's: what to run when {@see retryNow()} is called. */
    final public function onRetry(\Closure $retry): void
    {
        $this->retry = $retry;
    }

    /**
     * Tell core what kept the server away may be gone — a password was
     * given — so it asks again now rather than when its backoff says.
     */
    final protected function retryNow(): void
    {
        if (null !== $this->retry) {
            ($this->retry)();
        }
    }

    /**
     * Stop what is in flight: the project is closing, and its callbacks need
     * not run. {@see CommandTransport} does it for a transport of processes.
     */
    abstract public function close(): void;
}
