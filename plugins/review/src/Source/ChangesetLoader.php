<?php

declare(strict_types=1);

namespace Porta\ReviewPlugin\Source;

use Porta\GitPlugin\Process\GitProcessRunner;
use Porta\GitPlugin\Process\GitRemote;
use Porta\GitPlugin\Process\UntrustedConfig;
use Porta\Plugin\Api\PluginApi;
use Porta\ReviewPlugin\Model\Changeset;
use Porta\ReviewPlugin\Model\Review;
use Porta\ReviewPlugin\Model\SourceKind;
use Porta\ReviewPlugin\Model\Target;
use Porta\ReviewPlugin\Model\TargetKind;
use Porta\Support\Outcome;

/**
 * Reads what a review is about: every changed file with its diff, in one git
 * run for the whole range.
 *
 * Which range is the target's to say, or the review's; with neither, the local
 * changes — and on a clean tree the last commit, so there is always something
 * to read. An answer overtaken by a later question is dropped, by generation,
 * as {@see ReviewStore} drops its own.
 */
final class ChangesetLoader
{
    private int $generation = 0;

    /** @var array<string, true> the reviewed commits already asked of the remote: once each, or a refusal would be asked for at every refresh */
    private array $fetched = [];

    public function __construct(
        private readonly PluginApi $api,
        private readonly GitProcessRunner $git,
        private readonly GitRemote $remote,
    ) {}

    /** Whatever is being read is no longer wanted. */
    public function forget(): void
    {
        ++$this->generation;
    }

    /** @param \Closure(?Changeset, ?string): void $onDone the changeset, and why its files are missing — a review's is then empty, any other null; not called when overtaken */
    public function load(Target $target, ?Review $review, \Closure $onDone): void
    {
        $generation = ++$this->generation;
        $settle = function (?Changeset $changeset, ?string $error) use ($generation, $onDone): void {
            if ($generation === $this->generation) {
                $onDone($changeset, $error);
            }
        };
        match (true) {
            TargetKind::Commit === $target->kind => $this->commit($target->value, $settle),
            TargetKind::Branch === $target->kind => $this->branch($target->value, $settle),
            null !== $review => $this->review($review, $settle),
            // Asked for by number and not found: anything else in its place would be read as it.
            TargetKind::Pull === $target->kind => $this->absent($target->value, $settle),
            default => $this->local($settle),
        };
    }

    /** @param \Closure(?Changeset, ?string): void $settle */
    private function local(\Closure $settle): void
    {
        if (!$this->git->isAvailable()) {
            $settle(null, $this->api->trans('This project is not a git repository'));

            return;
        }
        $this->workingCopy('HEAD', key: 'local', title: $this->api->trans('Local changes'), settle: function (?Changeset $changeset, ?string $error) use ($settle): void {
            if (null === $changeset || [] !== $changeset->files) {
                $settle($changeset, $error);

                return;
            }
            // A clean tree: what was committed last is what there is to read —
            // or, in a repository with no commit yet, nothing.
            $this->commit('HEAD', static fn (?Changeset $last, ?string $why) => $settle($last ?? $changeset, $error));
        });
    }

    /** @param \Closure(?Changeset, ?string): void $settle */
    private function review(Review $review, \Closure $settle): void
    {
        $key = 'review:'.$review->label();
        $title = $review->label() === $review->title ? $review->title : $review->label().' · '.$review->title;
        // With its files out of reach a review still has conversations to show.
        $settle = static fn (?Changeset $changeset, ?string $error) => $settle($changeset ?? new Changeset($key, $title, []), $error);
        if (SourceKind::Local === $review->kind || null === $review->headSha) {
            // Outside a repository a local review still has its conversations to show.
            $this->git->isAvailable()
                ? $this->workingCopy($review->baseSha ?? 'HEAD', $key, $title, $settle)
                : self::found($settle, new Changeset($key, $title, [], live: true));

            return;
        }
        $this->range((string) $review->baseSha.'...'.$review->headSha, $key, $title, function (?Changeset $changeset, ?string $error) use ($review, $key, $title, $settle): void {
            $head = $review->headSha;
            if (null !== $changeset || '' === $review->remote || \array_key_exists($head, $this->fetched)) {
                $settle($changeset, $error);

                return;
            }
            $this->fetched[$head] = true;
            $this->remote->fetchCommits($review->remote, [(string) $review->baseSha, $head], function (Outcome $ok, string $said) use ($review, $key, $title, $settle): void {
                Outcome::Ok === $ok
                    ? $this->range((string) $review->baseSha.'...'.$review->headSha, $key, $title, $settle)
                    : $settle(null, $this->api->trans('The commits under review are not here, and could not be fetched: %reason%', ['%reason%' => $said]));
            });
        });
    }

    /** @param \Closure(?Changeset, ?string): void $settle */
    private function absent(string $number, \Closure $settle): void
    {
        $settle(null, $this->api->trans('Pull or merge request %number% could not be read', ['%number%' => $number]));
    }

    /** @param \Closure(?Changeset, ?string): void $settle */
    private function branch(string $ref, \Closure $settle): void
    {
        $this->range($ref.'...HEAD', 'branch:'.$ref, $this->api->trans('This branch against %ref%', ['%ref%' => $ref]), $settle);
    }

    /** @param \Closure(?Changeset, ?string): void $settle */
    private function range(string $range, string $key, string $title, \Closure $settle): void
    {
        $this->git->runStatus(['diff', ...DiffParser::OPTIONS, '--end-of-options', $range, '--'], function (int $code, string $raw) use ($range, $key, $title, $settle): void {
            0 === $code
                ? self::found($settle, new Changeset($key, $title, DiffParser::parse($raw)))
                : $settle(null, $this->unreadable($range));
        });
    }

    /**
     * One commit against its first parent — a merge as what it brought in, a
     * root commit as all new.
     *
     * @param \Closure(?Changeset, ?string): void $settle
     */
    private function commit(string $ref, \Closure $settle): void
    {
        $this->git->runStatus(['show', ...DiffParser::OPTIONS, '--first-parent', '--format=%H%x00%h%x00%s%x00', '--end-of-options', $ref, '--'], function (int $code, string $out) use (
            $ref,
            $settle,
        ): void {
            $parts = \explode("\0", $out, limit: 4);
            0 === $code && 4 === \count($parts)
                ? self::found($settle, new Changeset('commit:'.$parts[0], $parts[1].' '.$parts[2], DiffParser::parse($parts[3])))
                : $settle(null, $this->unreadable($ref));
        });
    }

    /**
     * $base against the files as they are on disk, the untracked ones among them.
     *
     * @param \Closure(?Changeset, ?string): void $settle
     */
    private function workingCopy(string $base, string $key, string $title, \Closure $settle): void
    {
        $this->git->runStatus(['diff', ...DiffParser::OPTIONS, '--end-of-options', $base, '--'], function (int $code, string $raw) use ($base, $key, $title, $settle): void {
            if (0 !== $code && 'HEAD' === $base) {
                // No commit yet: everything in the index is new.
                $this->workingCopy(UntrustedConfig::EMPTY_TREE, $key, $title, $settle);

                return;
            }
            if (0 !== $code) {
                $settle(null, $this->unreadable($base));

                return;
            }
            $this->git->run(['ls-files', '--others', '--exclude-standard', '-z'], function (string $listed) use ($raw, $key, $title, $settle): void {
                $new = new NewFiles($this->api->projectRoot())->read(\explode("\0", $listed));
                self::found($settle, new Changeset($key, $title, [...DiffParser::parse($raw), ...$new], live: true));
            });
        });
    }

    private function unreadable(string $range): string
    {
        return $this->api->trans('git could not read %range%', ['%range%' => $range]);
    }

    /** @param \Closure(?Changeset, ?string): void $settle */
    private static function found(\Closure $settle, Changeset $changeset): void
    {
        // @mago-expect lint:literal-named-argument -- a closure's parameters have no names to pass it by
        $settle($changeset, null);
    }
}
