<?php

declare(strict_types=1);

namespace Porta\ReviewPlugin\Source;

use Porta\DiffPlugin\DiffDocument;
use Porta\DiffPlugin\DiffLine;
use Porta\GitPlugin\Process\GitProcessRunner;
use Porta\GitPlugin\Process\GitRemote;
use Porta\GitPlugin\Process\UntrustedConfig;
use Porta\Plugin\Api\PluginApi;
use Porta\ReviewPlugin\Editor\EditorPublisher;
use Porta\ReviewPlugin\Model\Changeset;
use Porta\ReviewPlugin\Model\Review;
use Porta\ReviewPlugin\Model\SourceKind;
use Porta\ReviewPlugin\Model\Target;
use Porta\ReviewPlugin\Model\TargetKind;
use Porta\ReviewPlugin\Model\Thread;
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

    /** @var array<string, list<\Closure(?string): void>> by reviewed commit being fetched: who waits for it, told why it did not come */
    private array $fetching = [];

    /** @var array<string, string> by reviewed commit that could not be had: why. Not asked for again at every refresh, only at {@see retry()} */
    private array $refused = [];

    public function __construct(
        private readonly PluginApi $api,
        private readonly GitProcessRunner $git,
        private readonly GitRemote $remote,
        /** @var \Closure(): void told when commits have arrived, which others may have looked for in vain */
        private readonly \Closure $onFetched,
    ) {}

    /** The user asks again: what the remote refused before is worth another try. */
    public function retry(): void
    {
        $this->refused = [];
    }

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
            TargetKind::Local === $target->kind => $this->uncommitted($settle),
            null !== $review => $this->review($review, $settle),
            // Asked for by number and not found: anything else in its place would be read as it.
            TargetKind::Pull === $target->kind => $this->absent($target->value, $settle),
            default => $this->local($settle),
        };
    }

    /** @param \Closure(?Changeset, ?string): void $settle */
    private function uncommitted(\Closure $settle): void
    {
        $this->git->isAvailable()
            ? $this->workingCopy('HEAD', key: 'local', title: $this->api->trans('Local changes'), settle: $settle)
            : $settle(null, $this->api->trans('This project is not a git repository'));
    }

    /** @param \Closure(?Changeset, ?string): void $settle */
    private function local(\Closure $settle): void
    {
        $this->uncommitted(function (?Changeset $changeset, ?string $error) use ($settle): void {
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
        $settle = static fn (?Changeset $changeset, ?string $error) => $settle(
            $changeset ?? new Changeset($key, $title, [], live: SourceKind::Local === $review->kind, commit: $review->headSha),
            $error,
        );
        if (SourceKind::Local === $review->kind || null === $review->headSha) {
            // Outside a repository a local review still has its conversations to show.
            $this->git->isAvailable()
                ? $this->workingCopy($review->baseSha ?? 'HEAD', $key, $title, $settle)
                : self::found($settle, new Changeset($key, $title, [], live: true));

            return;
        }
        $head = $review->headSha;
        $settle = fn (?Changeset $changeset, ?string $error) => null === $changeset ? $settle(null, $error) : $this->withTexts($changeset, $review, $settle);
        $range = (string) $review->baseSha.'...'.$head;
        $this->range($range, $key, $title, function (?Changeset $changeset, ?string $error) use ($review, $head, $range, $key, $title, $settle): void {
            if (null !== $changeset || '' === $review->remote || \array_key_exists($head, $this->refused)) {
                $settle($changeset, null === $changeset ? $this->refused[$head] ?? $error : null);

                return;
            }
            $this->fetch($review, $head, function (?string $why) use ($head, $range, $key, $title, $settle): void {
                if (null !== $why) {
                    $settle(null, $why);

                    return;
                }
                $this->range($range, $key, $title, function (?Changeset $changeset, ?string $error) use ($head, $settle): void {
                    if (null !== $error) {
                        $this->refused[$head] = $error;
                    }
                    $settle($changeset, $error);
                });
            });
        });
    }

    /**
     * $changeset with the files its conversations are on and it does not
     * hold, as they are in the commit under review.
     *
     * @param \Closure(?Changeset, ?string): void $settle
     */
    private function withTexts(Changeset $changeset, Review $review, \Closure $settle): void
    {
        $elsewhere = \array_filter($review->threads, static fn (Thread $thread): bool => null === $changeset->fileOf($thread->anchor));
        $paths = \array_values(\array_unique(\array_map(static fn (Thread $thread): string => $thread->anchor->path, $elsewhere)));
        $head = (string) $review->headSha;
        /** @param array<array-key, list<string>> $texts */
        $with = static fn (array $texts): Changeset => new Changeset($changeset->key, $changeset->title, $changeset->files, commit: $head, texts: $texts);
        if ([] === $paths) {
            self::found($settle, $with([]));

            return;
        }
        // Against nothing, every line of them is there, and one git call reads them all: those too
        // that .gitattributes says are not to be diffed.
        $this->git->runStatus(['diff', '--text', ...DiffParser::OPTIONS, '--end-of-options', UntrustedConfig::EMPTY_TREE, $head, '--', ...$paths], static function (int $code, string $raw) use (
            $settle,
            $with,
        ): void {
            $texts = [];
            foreach (0 === $code ? DiffParser::parse($raw) : [] as $file) {
                // All but git's word on a last line that does not end.
                $lines = \array_filter($file->diff->hunks[0]->lines ?? [], static fn (DiffLine $line): bool => '+' === $line->origin);
                $text = \array_values(\array_map(static fn (DiffLine $line): string => $line->text, $lines));
                // A picture has no lines to show, and its bytes would be the terminal's to obey.
                $texts[$file->path] = \array_any($text, static fn (string $line): bool => \str_contains($line, "\0")) ? [] : $text;
            }
            self::found($settle, $with($texts));
        });
    }

    /**
     * The line of the file on disk that $line of $changeset's is; a line that
     * is gone is the start of what replaced it, and one git cannot follow itself.
     *
     * @param \Closure(int): void $then
     */
    public function lineNow(Changeset $changeset, string $path, int $line, \Closure $then): void
    {
        if (null === $changeset->commit) {
            $then($line);

            return;
        }
        $this->git->runStatus(['diff', ...EditorPublisher::ONLY_CHANGES, $changeset->commit.':./'.$path, '--', './'.$path], static fn (int $code, string $diff) => $then(
            0 === $code ? DiffDocument::parse($diff)->nearestLineNow($line) : $line,
        ));
    }

    /**
     * Bring the reviewed commits here, once however many ask while it runs: a
     * refresh during the fetch waits for it too, and is not an error.
     *
     * @param \Closure(?string): void $then told why they did not come, or null
     */
    private function fetch(Review $review, string $head, \Closure $then): void
    {
        $this->fetching[$head][] = $then;
        if (\count($this->fetching[$head]) > 1) {
            return;
        }
        $this->remote->fetchCommits($review->remote, [(string) $review->baseSha, $head], function (Outcome $ok, string $said) use ($head): void {
            $why = Outcome::Ok === $ok ? null : $this->api->trans('The commits under review are not here, and could not be fetched: %reason%', ['%reason%' => $said]);
            $waiting = $this->fetching[$head] ?? [];
            unset($this->fetching[$head]);
            if (null !== $why) {
                $this->refused[$head] = $why;
            }
            if (Outcome::Ok === $ok) {
                ($this->onFetched)();
            }
            foreach ($waiting as $told) {
                $told($why);
            }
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
                ? self::found($settle, new Changeset($key, $title, DiffParser::parse($raw), commit: 'HEAD'))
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
                ? self::found($settle, new Changeset('commit:'.$parts[0], $parts[1].' '.$parts[2], DiffParser::parse($parts[3]), commit: $parts[0]))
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
