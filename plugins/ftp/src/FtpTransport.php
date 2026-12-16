<?php

declare(strict_types=1);

namespace Porta\FtpPlugin;

use Porta\Filesystem\CommandTransport;
use Porta\Filesystem\RemoteEntry;
use Porta\Filesystem\RemoteFile;
use Porta\Filesystem\RemoteSpec;
use Porta\Filesystem\RemoteStamp;

/**
 * A server's project over FTP — or FTPS, as explicit TLS on the FTP port
 * (`--ssl-reqd`), which is what servers that offer it mostly speak. Each verb
 * is one or a few `curl` runs; curl is on every machine Porta runs on, so
 * the plugin installs nothing.
 *
 * The password is in a netrc file only this user can read
 * ({@see Credentials}), never on a command line another user's `ps` would
 * show. The file is looked for at each call, so a password given while the
 * project is open is used from the next one; a login the server refuses is
 * said to $refused, which can ask for one. A directory is listed with MLSD, whose sizes and times are exact and
 * in UTC — the same clock as the MDTM a file's stamp is read from, so a
 * listing and a fetch agree on when a file changed. A server without MLSD
 * says so instead of being half-understood.
 *
 * A file is written beside itself and renamed over it, so a reader never
 * sees half of it; whether it changed since it was fetched is asked first.
 * Two runs, not one atomic step — FTP has no compare-and-swap — so a write
 * in between them is the one change this cannot see.
 */
final class FtpTransport extends CommandTransport
{
    /** What curl answers when the server refuses the login. */
    private const int LOGIN_DENIED = 67;

    /** curl's "the server denied you that directory": a folder you may not enter, not a link gone wrong. */
    private const int DIRECTORY_DENIED = 9;

    /** What curl answers when the file is not there: could not RETR it, or not found. */
    private const array GONE = [19, 78];

    /**
     * The name a file is uploaded under before it is renamed over the real
     * one, with this instance's own mark: two Portas writing one file never
     * write one partial. Never listed: an upload cut off leaves one behind.
     */
    private const string PARTIAL = '.porta-upload-';

    /**
     * Connections at once. A shared host takes a few per address and answers
     * the rest "421 too many connections": two leave room for presence, and
     * for another Porta on the same project.
     */
    private const int CONNECTIONS = 2;

    /** Seconds to connect, and to see a byte move, before curl gives up — a dead link is said, not waited out. */
    private const string CONNECT_TIMEOUT = '10';
    private const string STALL_TIMEOUT = '30';

    private readonly string $mark;

    /**
     * @param string|null             $netrc   where the credentials file is, or will be; none there logs in anonymously
     * @param string                  $curl    the curl binary
     * @param (\Closure(): void)|null $refused told when the server refuses the login
     */
    public function __construct(
        private readonly RemoteSpec $spec,
        private readonly ?string $netrc,
        private readonly string $curl = 'curl',
        private readonly ?\Closure $refused = null,
    ) {
        $this->mark = \bin2hex(\random_bytes(4));
        $this->runAtMost(self::CONNECTIONS);
    }

    #[\Override]
    public function refusesLogin(string $failure): bool
    {
        return \str_contains($failure, '('.self::LOGIN_DENIED.')');
    }

    /** A password was kept: the server is asked again now, not after the pause a refused login waits. */
    public function passwordGiven(): void
    {
        $this->retryNow();
    }

    #[\Override]
    public function list(string $path, \Closure $done): void
    {
        $this->mlsd(
            $path,
            /** @param list<array{string, RemoteEntry}>|string $typed */
            static fn (array|string $typed) => $done(\is_string($typed) ? $typed : self::entries($typed)),
        );
    }

    /**
     * What $path holds, each entry with its MLSD type, or why it cannot be listed.
     *
     * @param \Closure(list<array{string, RemoteEntry}>|string): void $done
     */
    private function mlsd(string $path, \Closure $done): void
    {
        $this->curl(['-X', 'MLSD'], $this->directoryUrl($path), static function (int $code, string $out, string $err) use ($done): void {
            $done(0 === $code ? self::typed($out) : self::failure($code, $err));
        });
    }

    #[\Override]
    public function fetch(string $path, \Closure $done): void
    {
        $this->stamp($path, function (RemoteStamp|string|null $stamp) use ($path, $done): void {
            if (!$stamp instanceof RemoteStamp) {
                $done($stamp ?? $path.' is not on the server');

                return;
            }
            $this->curl([], $this->url($path), static function (int $code, string $out, string $err) use ($stamp, $done): void {
                $done(0 === $code ? new RemoteFile($out, $stamp) : self::failure($code, $err));
            });
        });
    }

    #[\Override]
    public function put(string $path, string $bytes, ?RemoteStamp $expected, \Closure $done): void
    {
        if (null === $expected) {
            $this->upload($path, $bytes, $done);

            return;
        }
        if ($expected->isAbsent()) {
            $this->uploadNew($path, $bytes, $done);

            return;
        }
        $this->stamp($path, function (RemoteStamp|string|null $now) use ($path, $bytes, $expected, $done): void {
            // Not asked at all — the link, a 421 — is a failure to say, never
            // a conflict: that would have the next save overwrite blind.
            if (\is_string($now)) {
                $done($now);

                return;
            }
            // Gone, or another size or time: changed since it was fetched.
            if (null === $now || !$now->equals($expected)) {
                $done(null);

                return;
            }
            $this->upload($path, $bytes, $done);
        });
    }

    /**
     * {@see put()} against nothing: written only where the server has
     * nothing. Asked whether anything is there, not its stamp — a server that
     * will not say a file's size and time still says it has one. Asked, then
     * written: not one step on the server, as a stamped put is not either.
     *
     * HEAD sees neither a link to nothing nor one to a folder, and no listing
     * Porta shows holds a link, so what HEAD calls nothing is looked for in
     * its folder's own MLSD too — one more for a new file, none for a save
     * over one known: the upload's RNTO would replace a link, and it is
     * someone's. Only a link that MLSD lists: a daemon that leaves out a link
     * to nothing (pure-ftpd does) hides it from this too.
     *
     * @param \Closure(RemoteStamp|string|null): void $done
     */
    private function uploadNew(string $path, string $bytes, \Closure $done): void
    {
        $this->curl(['--head'], $this->url($path), function (int $code, string $out, string $err) use ($path, $bytes, $done): void {
            match (true) {
                9 === $code => $this->upload($path, $bytes, $done), // its folder not there either (no CWD into it): the upload makes it
                \in_array($code, self::GONE, strict: true) => $this->ontoNothing(null, $path, fn () => $this->upload($path, $bytes, $done), $done),
                0 === $code => $done(null), // something there: someone else's
                default => $done(self::failure($code, $err)),
            };
        });
    }

    /**
     * $then, when the folder $to is in lists nothing of its name — any
     * spelling of it but $from itself, renamed in case: a daemon on a disk
     * that ignores case renames over another spelling. Its folder not
     * listed (9) holds nothing seen. Something there is said to $done: why,
     * for a move; null for a write against nothing ($from null), refused as
     * {@see put()} says. A listing refused otherwise is why.
     *
     * A write is HEAD-asked first, which finds a file of another spelling
     * where the disk ignores case: of the rest, only a folder or a link is
     * taken — a file of another spelling on a disk that tells case apart is
     * another file, as over SSH — and a 550 to MLSD (curl's 19, a folder
     * one may write into and not list) holds nothing seen, as HEAD said.
     *
     * @param \Closure(): void        $then
     * @param \Closure(?string): void $done
     */
    private function ontoNothing(?string $from, string $to, \Closure $then, \Closure $done): void
    {
        $dir = \dirname($to);
        $itself = null !== $from && \dirname($from) === $dir ? \basename($from) : null;
        $this->curl(['-X', 'MLSD'], $this->directoryUrl('.' === $dir ? '' : $dir), static function (int $code, string $out, string $err) use ($from, $to, $itself, $then, $done): void {
            $name = \basename($to);
            $taken = \array_filter(
                0 === $code ? self::typed($out) : [],
                static fn (array $typed): bool => (
                    $typed[1]->name !== $itself
                    && \mb_strtolower($typed[1]->name) === \mb_strtolower($name)
                    && \in_array(true, [null !== $from, $typed[1]->name === $name, 'file' !== $typed[0]], strict: true)
                ),
            );
            match (true) {
                [] !== $taken => $done(null === $from ? null : $to.' is on the server: not moved over'),
                \in_array($code, null === $from ? [0, 9, 19] : [0, 9], strict: true) => $then(),
                default => $done(self::failure($code, $err)),
            };
        });
    }

    /**
     * {@see rename()} onto nothing: the folder it lands in is listed, not the
     * name HEAD-asked — HEAD sees neither a folder nor a link to nothing
     * there ({@see ontoNothing()}). One on a disk that does not ignore case
     * is refused a move it could make — said, nothing lost — only when the
     * other spelling is there. Then RNFR and RNTO only, never {@see
     * replace()}'s set-aside and DELE: what a server refuses to move onto is
     * someone's, and stays.
     */
    #[\Override]
    public function renameOntoNothing(string $from, string $to, \Closure $done): void
    {
        $this->ontoNothing($from, $to, fn () => $this->quote($this->moving($from, $to), $done), $done);
    }

    /** {@see uploadNew()}: a file there is refused, not written over. */
    #[\Override]
    public function refusesOverwrite(): bool
    {
        return true;
    }

    /**
     * FTP lists one directory at a time, so the whole tree is listed
     * directory by directory, one after another — a server limits how many
     * connections it takes — and answered at once when the last is in.
     */
    #[\Override]
    public function walk(string $path, array $skip, \Closure $done): bool
    {
        return $this->walkSkipping($path, $skip, [], $done);
    }

    /** The walk, never listing a directory at one of $skipPaths: it is not even asked for. */
    #[\Override]
    public function walkSkipping(string $path, array $skip, array $skipPaths, \Closure $done): bool
    {
        $this->walkFrom([''], $path, [$skip, $skipPaths], [], $done);

        return true;
    }

    /**
     * @param list<string>                             $pending directories still to list, relative to $root
     * @param array{list<string>, list<string>}        $skip    the names, then the paths, not descended into
     * @param list<RemoteEntry>                        $found
     * @param \Closure(list<RemoteEntry>|string): void $done
     */
    private function walkFrom(array $pending, string $root, array $skip, array $found, \Closure $done): void
    {
        $dir = \array_shift($pending);
        if (null === $dir) {
            $done($found);

            return;
        }
        $this->curl(['-X', 'MLSD'], $this->directoryUrl(self::join($root, $dir)), function (int $code, string $out, string $err) use ($pending, $root, $skip, $found, $dir, $done): void {
            // A folder below the root the server will not open — another
            // user's — is passed over, as find passes it over on ssh: aborting
            // there threw the whole tree away for the session. Anything else
            // (the link, the root itself) still fails the walk.
            if (self::DIRECTORY_DENIED === $code && '' !== $dir) {
                $this->walkFrom($pending, $root, $skip, $found, $done);

                return;
            }
            if (0 !== $code) {
                $done(self::failure($code, $err));

                return;
            }
            foreach (self::entries(self::typed($out)) as $entry) {
                $relative = self::join($dir, $entry->name);
                if ($entry->isDir && (\in_array($entry->name, $skip[0], strict: true) || \in_array($relative, $skip[1], strict: true))) {
                    continue;
                }
                $found[] = new RemoteEntry($relative, $entry->isDir, $entry->stamp);
                if ($entry->isDir) {
                    $pending[] = $relative;
                }
            }
            $this->walkFrom($pending, $root, $skip, $found, $done);
        });
    }

    private static function join(string $dir, string $name): string
    {
        return '' === $dir ? $name : $dir.'/'.$name;
    }

    #[\Override]
    public function mkdir(string $path, \Closure $done): void
    {
        $this->quote(self::ancestry($this->spec->remotePath($path)), $done);
    }

    /**
     * {@see mkdir()} where nothing is: the folders above it made as they may
     * be, its own MKD not allowed to fail — a server refuses MKD over anything
     * there. Any other refusal is said the same: nothing made, nothing lost.
     */
    #[\Override]
    public function mkdirOntoNothing(string $path, \Closure $done): void
    {
        $remote = $this->spec->remotePath($path);
        $this->quote([...\array_slice(self::ancestry($remote), offset: 0, length: -1), 'MKD '.$remote], $done);
    }

    #[\Override]
    public function rename(string $from, string $to, \Closure $done): void
    {
        $this->quote($this->moving($from, $to), function (?string $error) use ($from, $to, $done): void {
            null === $error ? $done(null) : $this->replace($from, $to, $error, $done);
        });
    }

    /**
     * RNTO refused by the server (curl's 21: a quote command refused) onto
     * a file, as some servers refuse it: that set aside, the move made, and
     * what was set aside DELEd; put back if the move is not. Only a file — or
     * a link, on a server that types it so — onto a file or a link: DELE
     * never follows one. A folder onto a folder that holds something stays
     * refused, as most servers refuse it — many type a link to a folder as a
     * folder, and removing what is set aside would empty what it points at —
     * as does anything onto something of another kind, or from nothing. The
     * name set aside is listed: one the server would not put back is seen.
     *
     * @param \Closure(?string): void $done
     */
    private function replace(string $from, string $to, string $error, \Closure $done): void
    {
        $aside = (\str_contains($to, '/') ? \dirname($to).'/' : '').'.porta-replaced-'.\bin2hex(\random_bytes(4));
        $named = fn (string $one, string $other): array => ['RNFR '.$this->spec->remotePath($one), 'RNTO '.$this->spec->remotePath($other)];
        $refused = 1 === \preg_match('/^curl: \(21\)/', $error);
        $this->kindOf($refused ? $from : null, fn (?bool $source) => $this->kindOf(false === $source ? $to : null, function (?bool $isDir) use ($from, $to, $error, $done, $aside, $named): void {
            if (false !== $isDir) {
                $done($error);

                return;
            }
            $this->quote($named($to, $aside), function (?string $why) use ($from, $to, $error, $done, $aside, $named): void {
                if (null !== $why) {
                    $done($error);

                    return;
                }
                $this->quote($named($from, $to), function (?string $why) use ($to, $done, $aside, $named): void {
                    if (null === $why) {
                        $this->remove($aside, isDir: false, done: static fn () => $done(null)); // moved all the same: a leftover is listed

                        return;
                    }
                    $this->quote($named($aside, $to), static fn (?string $back) => $done(null === $back ? $why : $why.'; what was there is at '.$aside));
                });
            });
        }));
    }

    /**
     * Whether $path is a folder, as the folder it is in lists it: true for a
     * folder, false for anything else listed — a file, a link typed so —
     * and null for nothing there, a listing refused, or a null $path.
     *
     * @param \Closure(?bool): void $done
     */
    private function kindOf(?string $path, \Closure $done): void
    {
        if (null === $path) {
            $done(null);

            return;
        }
        $name = \basename($path);
        $this->mlsd(
            \str_contains($path, '/') ? \dirname($path) : '',
            /** @param list<array{string, RemoteEntry}>|string $typed */ static function (array|string $typed) use ($name, $done): void {
                $named = \array_values(\array_filter(\is_array($typed) ? $typed : [], static fn (array $entry): bool => $entry[1]->name === $name));
                $done([] === $named ? null : $named[0][1]->isDir); // a link is no folder: set aside, DELEd
            },
        );
    }

    /**
     * FTP deletes only an empty directory: what it holds goes first, one
     * entry at a time, listed as it goes.
     */
    /**
     * {@see remove()} of a file only where its size and time are $expected's:
     * someone's save since is refused, untouched. Gone, the DELE says so as
     * it did. Asked, then deleted: not one step on the server, as a stamped
     * put is not either. A file empty as it was is removed whatever its
     * time: nothing of anyone's goes with it, and a listing that marks an
     * empty file fetched may have read no time for it — MLSD's `modify` is
     * optional — where HEAD reads one.
     */
    #[\Override]
    public function removeUnchanged(string $path, RemoteStamp $expected, \Closure $done): void
    {
        $this->stamp($path, function (RemoteStamp|string|null $now) use ($path, $expected, $done): void {
            match (true) {
                \is_string($now) => $done($now),
                null !== $now && !\in_array(true, [$now->equals($expected), [0, 0] === [$now->size, $expected->size]], strict: true) => $done($path.' changed on the server: not removed'),
                default => $this->remove($path, false, $done),
            };
        });
    }

    #[\Override]
    // @mago-expect lint:no-boolean-flag-parameter -- the transport contract's own signature; FTP has a verb for each
    public function remove(string $path, bool $isDir, \Closure $done): void
    {
        if (!$isDir) {
            $this->quote(['DELE '.$this->spec->remotePath($path)], $done);

            return;
        }
        // Everything it holds, a link — DELEd, never followed — and a partial left by a cut too: not only what is listed.
        $this->mlsd(
            $path,
            /** @param list<array{string, RemoteEntry}>|string $typed */ function (array|string $typed) use ($path, $done): void {
                \is_string($typed) ? $done($typed) : $this->removeEach($path, \array_values(\array_map(static fn (array $entry): RemoteEntry => $entry[1], $typed)), $done);
            },
        );
    }

    /**
     * The curl command line for $options against $url, with the credentials
     * and the TLS the spec asks for.
     *
     * @param list<string> $options
     *
     * @return list<string>
     */
    public function command(array $options, string $url): array
    {
        $auth = null !== $this->netrc && \is_file($this->netrc) ? ['--netrc-file', $this->netrc] : [];
        $tls = 'ftps' === $this->spec->scheme ? ['--ssl-reqd'] : [];
        $limits = ['--connect-timeout', self::CONNECT_TIMEOUT, '--speed-limit', '1', '--speed-time', self::STALL_TIMEOUT];

        return [$this->curl, '--silent', '--show-error', ...$limits, ...$auth, ...$tls, ...$options, '--', $url];
    }

    /**
     * The URL of $path. FTP URLs are relative to the login directory, so an
     * absolute path starts with an encoded `/` — `%2F` — which curl reads as
     * "from the root".
     */
    public function url(string $path): string
    {
        $remote = $this->spec->remotePath($path);
        $segments = \array_map(\rawurlencode(...), \array_values(\array_filter(\explode('/', $remote), static fn (string $segment): bool => '' !== $segment && '.' !== $segment)));
        $segments = \str_starts_with($remote, '/') ? ['%2F', ...$segments] : $segments;
        $port = null === $this->spec->port ? '' : ':'.$this->spec->port;

        return 'ftp://'.$this->spec->host.$port.'/'.\implode('/', $segments);
    }

    /** The URL of directory $path: a trailing `/` is what tells curl it is one. */
    public function directoryUrl(string $path): string
    {
        $url = $this->url($path);

        return \str_ends_with($url, '/') ? $url : $url.'/';
    }

    /**
     * @param list<RemoteEntry>       $entries
     * @param \Closure(?string): void $done
     */
    private function removeEach(string $dir, array $entries, \Closure $done): void
    {
        $entry = \array_shift($entries);
        if (null === $entry) {
            $this->quote(['RMD '.$this->spec->remotePath($dir)], $done);

            return;
        }
        $this->remove($dir.'/'.$entry->name, $entry->isDir, function (?string $error) use ($dir, $entries, $done): void {
            null === $error ? $this->removeEach($dir, $entries, $done) : $done($error);
        });
    }

    /**
     * Upload to a partial name beside $path, then rename it over $path — the
     * renames run after the transfer, in the directory it went to — and
     * answer the stamp it then has.
     *
     * @param \Closure(RemoteStamp|string|null): void $done
     */
    private function upload(string $path, string $bytes, \Closure $done): void
    {
        $name = self::PARTIAL.$this->mark.'-'.\basename($path);
        $partial = (\str_contains($path, '/') ? \dirname($path).'/' : '').$name;
        $options = ['--ftp-create-dirs', '--upload-file', '-', '--quote', '-RNFR '.$name, '--quote', '-RNTO '.\basename($path)];
        $this->guarded([$path], $done, fn () => $this->exec($this->command($options, $this->url($partial)), $bytes, function (int $code, string $out, string $err) use ($path, $done): void {
            if (0 !== $code) {
                $done(self::failure($code, $err));

                return;
            }
            $this->stamp($path, static fn (RemoteStamp|string|null $stamp) => $done($stamp ?? 'the file was not there once written'));
        }));
    }

    /** @return list<string> the commands that move $from to $to, its folders made first */
    private function moving(string $from, string $to): array
    {
        $target = $this->spec->remotePath($to);

        return [...self::ancestry(\dirname($target)), 'RNFR '.$this->spec->remotePath($from), 'RNTO '.$target];
    }

    /**
     * Send FTP commands — `*`-prefixed ones may fail — before an empty
     * transfer of the root.
     *
     * @param list<string>            $commands
     * @param \Closure(?string): void $done
     */
    private function quote(array $commands, \Closure $done): void
    {
        $options = [];
        foreach ($commands as $command) {
            $options = [...$options, '--quote', $command];
        }
        $this->guarded($commands, $done, fn () => $this->curl([...$options, '--list-only', '--output', '/dev/null'], $this->directoryUrl(''), static function (
            int $code,
            string $out,
            string $err,
        ) use ($done): void {
            $done(0 === $code ? null : self::failure($code, $err));
        }));
    }

    /**
     * A line break in a name would end an FTP command early and start
     * another — the server's, not the user's — so a name holding one is
     * refused before anything is sent.
     *
     * @param list<string>     $words
     * @param \Closure(string): void $done
     * @param \Closure(): void $send
     */
    private function guarded(array $words, \Closure $done, \Closure $send): void
    {
        if ([] !== \array_filter($words, static fn (string $word): bool => 1 === \preg_match('/[\r\n]/', $word))) {
            $done('a name with a line break in it cannot be sent over FTP');

            return;
        }
        $send();
    }

    /**
     * $path's stamp, from the SIZE and MDTM curl asks for with `--head` — or
     * null when it is not there.
     *
     * @param \Closure(RemoteStamp|string|null): void $done
     */
    private function stamp(string $path, \Closure $done): void
    {
        $this->curl(['--head'], $this->url($path), static function (int $code, string $out, string $err) use ($done): void {
            [$length, $modified] = [[], []];
            $size = 1 === \preg_match('/^Content-Length:\s*(\d+)/mi', $out, $length) ? (int) $length[1] : null;
            $time = 1 === \preg_match('/^Last-Modified:\s*(.+?)\s*$/mi', $out, $modified) ? \strtotime($modified[1]) : false;
            $done(match (true) {
                \in_array($code, self::GONE, strict: true) => null,
                0 !== $code => self::failure($code, $err),
                null === $size || false === $time => 'the server did not say the size and time of the file',
                default => new RemoteStamp($size, $time),
            });
        });
    }

    /**
     * @param list<string>                         $options
     * @param \Closure(int, string, string): void $done
     */
    private function curl(array $options, string $url, \Closure $done): void
    {
        $this->exec($this->command($options, $url), stdin: null, done: $done);
    }

    /**
     * Run a curl, and say so when the server refused the login.
     *
     * @param list<string>                         $command
     * @param \Closure(int, string, string): void $done
     */
    private function exec(array $command, ?string $stdin, \Closure $done): void
    {
        $this->run($command, $stdin, function (int $code, string $out, string $err) use ($done): void {
            if (self::LOGIN_DENIED === $code && null !== $this->refused) {
                ($this->refused)();
            }
            $done($code, $out, $err);
        });
    }

    /**
     * The MKD for every directory down to $path — each allowed to fail,
     * since most are already there — so a deep one can be made at once.
     *
     * @return list<string>
     */
    private static function ancestry(string $path): array
    {
        $commands = [];
        $built = \str_starts_with($path, '/') ? '' : '.';
        foreach (\array_filter(\explode('/', $path), static fn (string $segment): bool => '' !== $segment && '.' !== $segment) as $segment) {
            $built .= '/'.$segment;
            $commands[] = '*MKD '.('.' === $built[0] ? \substr($built, offset: 2) : $built);
        }

        return $commands;
    }

    /**
     * An MLSD listing's files and folders, a partial left out.
     *
     * @param list<array{string, RemoteEntry}> $typed
     *
     * @return list<RemoteEntry>
     */
    private static function entries(array $typed): array
    {
        return \array_values(\array_map(
            static fn (array $entry): RemoteEntry => $entry[1],
            \array_filter($typed, static fn (array $typed): bool => \in_array($typed[0], ['file', 'dir'], strict: true) && !\str_starts_with($typed[1]->name, self::PARTIAL)),
        ));
    }

    /**
     * What an MLSD listing holds, `.` and `..` (`cdir`, `pdir`) left out:
     * `fact=value;…; name` per line, the type and size and modify facts
     * read — a link or anything else neither a file nor a folder.
     *
     * @return list<array{string, RemoteEntry}>
     */
    private static function typed(string $listing): array
    {
        $entries = [];
        foreach (\explode("\n", \str_replace("\r", replace: '', subject: $listing)) as $line) {
            $parts = \explode(' ', $line, limit: 2);
            if (2 !== \count($parts)) {
                continue;
            }
            /** @var array<string, string> $facts */
            $facts = [];
            foreach (\explode(';', $parts[0]) as $fact) {
                $pair = \explode('=', $fact, limit: 2);
                $facts[\strtolower($pair[0])] = $pair[1] ?? '';
            }
            $type = \strtolower($facts['type'] ?? '');
            if (\in_array($type, ['cdir', 'pdir', ''], strict: true) || \in_array($parts[1], ['.', '..'], strict: true)) { // by name too: never removed through
                continue;
            }
            $entries[] = [$type, new RemoteEntry($parts[1], 'dir' === $type, new RemoteStamp((int) ($facts['size'] ?? 0), self::time($facts['modify'] ?? '')))];
        }

        return $entries;
    }

    /** An MLSD `modify` fact — `YYYYMMDDHHMMSS[.sss]`, UTC — as a timestamp; 0 when it is not one. */
    private static function time(string $modify): int
    {
        $time = \DateTimeImmutable::createFromFormat('!YmdHis', \substr($modify, offset: 0, length: 14), new \DateTimeZone('UTC'));

        return false === $time ? 0 : $time->getTimestamp();
    }
}
