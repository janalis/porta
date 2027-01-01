<?php

declare(strict_types=1);

namespace Porta\ReviewPlugin\Forge;

use Porta\GitPlugin\Process\GitProcessRunner;
use Porta\ReviewPlugin\Model\SourceKind;

/**
 * What finding the branch's review takes from git: the branch the review was
 * opened FROM — the upstream's name when there is one, since a local branch may
 * track a differently named remote one — and the remote that upstream lives on.
 * On a detached HEAD the branch is '' and the remote is `origin`: no branch to
 * look a review up by, but one asked for by its number is still there to read.
 */
final readonly class RepoFacts
{
    public function __construct(
        public string $branch,
        public ?RemoteUrl $remote,
        /** the remote's own name, to fetch from */
        public string $remoteName = 'origin',
    ) {}

    /** Names the pull or merge request asked for by number, or else the branch's own, on the $host that is asked. */
    public function reviewKey(SourceKind $forge, string $host, ?int $number): string
    {
        return \implode(' ', [$forge->value, $host, (string) $this->remote?->path, null === $number ? $this->branch : '#'.$number]);
    }

    /** @param \Closure(?self): void $onDone null outside a repository, or in one with no commit */
    public static function read(GitProcessRunner $git, \Closure $onDone): void
    {
        $git->run(['rev-parse', '--abbrev-ref', 'HEAD'], static function (string $head) use ($git, $onDone): void {
            $branch = \trim($head);
            if ('' === $branch) {
                $onDone(null);

                return;
            }
            $branch = 'HEAD' === $branch ? '' : $branch;
            $git->run(['rev-parse', '--abbrev-ref', '--symbolic-full-name', '@{upstream}'], static function (string $upstream) use ($git, $branch, $onDone): void {
                $upstream = \trim($upstream);
                $slash = \strpos($upstream, needle: '/');
                $remote = false === $slash ? 'origin' : \substr($upstream, offset: 0, length: $slash);
                $tracked = false === $slash ? $branch : \substr($upstream, $slash + 1);
                $git->run(['remote', 'get-url', $remote], static function (string $url) use ($tracked, $remote, $onDone): void {
                    $onDone(new self($tracked, RemoteUrl::parse($url), $remote));
                });
            });
        });
    }
}
