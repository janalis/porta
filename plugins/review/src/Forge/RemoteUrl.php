<?php

declare(strict_types=1);

namespace Porta\ReviewPlugin\Forge;

/**
 * A git remote URL taken apart into the two things a forge API wants: the host
 * and the project path (`owner/repo`, or a GitLab `group/sub/repo`).
 *
 * The three spellings git accepts — `https://host/path`, `ssh://user@host:port/path`
 * and the scp-like `user@host:path` — plus the `.git` suffix any of them may
 * carry. A local path or a `file://` URL is no forge, and parses to null.
 */
final readonly class RemoteUrl
{
    private function __construct(
        public string $host,
        public string $path,
        /** The web server an http(s) remote names: the host, with its port unless that is the usual one. Null for another scheme, whose port says nothing of it. */
        public ?string $web,
    ) {}

    public static function parse(string $url): ?self
    {
        $url = \trim($url);
        $m = [];
        if (1 === \preg_match('#^(?:https?|ssh|git)://(?:[^@/]+@)?([^/:]+)(?::\d+)?/(.+)$#i', $url, $m) || 1 === \preg_match('#^(?:[^@/]+@)?([^/:]+):(?!/)(.+)$#', $url, $m)) {
            $path = \trim(\preg_replace('#\.git$#', replacement: '', subject: \trim($m[2], characters: '/')) ?? '', characters: '/');

            $host = \strtolower($m[1]);
            $port = [];
            $web = match (true) {
                1 !== \preg_match('#^https?://#i', $url) => null,
                1 === \preg_match('#^https?://[^/]*(:\d+)/#i', $url, $port) && 1 !== \preg_match('#^(?:https://[^/]*:443|http://[^/]*:80)/#i', $url) => $host.$port[1],
                default => $host,
            };

            return \str_contains($path, '/') ? new self($host, $path, $web) : null;
        }

        return null;
    }

    /** The owner — everything before the last segment. */
    public function owner(): string
    {
        return \substr($this->path, offset: 0, length: (int) \strrpos($this->path, needle: '/'));
    }

    /** The repository's own name — the last segment. */
    public function name(): string
    {
        return \substr($this->path, (int) \strrpos($this->path, needle: '/') + 1);
    }
}
