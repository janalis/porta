<?php

declare(strict_types=1);

namespace Porta\Filesystem;

/**
 * What a server says about a file without sending it: its size and when it
 * last changed, in whole seconds — the resolution every transport can give
 * (FTP's MDTM is seconds, and `find -printf %T@` is truncated to match).
 *
 * Two stamps that differ mean the file changed; two that agree are trusted to
 * mean it did not, which is the same bet the local reconciler makes with
 * `filemtime()` and `filesize()`.
 *
 * One stamp is no file's: {@see absent()}, what an upload is sent against
 * when there must be nothing at its name yet.
 */
final readonly class RemoteStamp
{
    public function __construct(
        public int $size,
        public int $mtime,
    ) {}

    /**
     * The stamp of nothing: a put sent against it must find no file there
     * — only to a transport whose {@see RemoteTransport::refusesOverwrite()}
     * says it checks.
     */
    public static function absent(): self
    {
        return new self(size: -1, mtime: -1);
    }

    public function isAbsent(): bool
    {
        return -1 === $this->size;
    }

    public function equals(self $other): bool
    {
        return $this->size === $other->size && $this->mtime === $other->mtime;
    }
}
