<?php

declare(strict_types=1);

namespace Porta\ReviewPlugin\Console;

use Porta\Config\WorkspaceTrust;
use Porta\GitPlugin\Process\UntrustedConfig;
use Porta\ReviewPlugin\Model\Target;
use Porta\ReviewPlugin\Model\TargetKind;
use Symfony\Component\Process\Process;

/**
 * What the words after `porta review` ask to see: a number is a pull or merge
 * request, a branch or a tag what this branch has over it, anything else git
 * knows a commit.
 */
final readonly class TargetResolver
{
    public const array PULL_WORDS = ['pr', 'mr'];

    public function __construct(
        private string $root,
    ) {}

    /** @param list<string> $more the words after $first */
    public function words(string $first, array $more): ?Target
    {
        $pull = match (true) {
            [] === $more => $first,
            1 === \count($more) && \in_array($first, self::PULL_WORDS, strict: true) => $more[0],
            default => '',
        };

        return match (true) {
            \ctype_digit($pull) => new Target(TargetKind::Pull, $pull),
            [] === $more => $this->ref($first),
            default => null,
        };
    }

    /** $ref as git reads it, whatever it is called; null when git does not know it. */
    public function ref(string $ref): ?Target
    {
        $commit = $this->git('rev-parse', '--verify', '--quiet', '--end-of-options', $ref.'^{commit}');
        if ('' === $commit) {
            return null;
        }
        // A pattern also names what is under it, as `topic` does `topic/one`.
        $names = ['refs/heads/'.$ref, 'refs/remotes/'.$ref, 'refs/tags/'.$ref];
        $known = \explode("\n", $this->git('for-each-ref', '--format=%(refname)', ...$names));

        // A commit by its whole hash: `HEAD` is another one tomorrow.
        return [] === \array_intersect($names, $known) ? new Target(TargetKind::Commit, $commit) : new Target(TargetKind::Branch, $ref);
    }

    private function git(string ...$arguments): string
    {
        // The project may be one nobody has said to trust: its config runs
        // nothing, and a name it does not have is not asked of its remote.
        $overrides = WorkspaceTrust::fromEnvironment()->isTrusted($this->root) ? [] : UntrustedConfig::read('git', $this->root)->arguments;
        $git = new Process(['git', ...$overrides, ...$arguments], $this->root, ['GIT_NO_LAZY_FETCH' => '1']);
        $git->run();

        return $git->isSuccessful() ? \trim($git->getOutput()) : '';
    }
}
