<?php

declare(strict_types=1);

namespace Porta\ReviewPlugin\Forge;

use Porta\DiffPlugin\DiffDocument;
use Porta\DiffPlugin\DiffHunk;
use Porta\DiffPlugin\DiffLine;
use Porta\ReviewPlugin\Json;
use Porta\ReviewPlugin\Model\Anchor;
use Porta\ReviewPlugin\Model\Comment;
use Porta\ReviewPlugin\Model\Review;
use Porta\ReviewPlugin\Model\Side;
use Porta\ReviewPlugin\Model\SourceKind;
use Porta\ReviewPlugin\Model\Thread;
use Porta\ReviewPlugin\Source\ReviewSource;

/**
 * A GitLab merge request as a {@see ReviewSource}, over the REST API.
 *
 * GitLab's unit is the DISCUSSION: a diff note's discussion is a line thread,
 * an individual note is one message of the review-level conversation, and a
 * threaded discussion that is not on a line joins the conversation as its
 * messages. System notes ("added 1 commit") are not conversation and are left
 * out.
 */
final readonly class GitLabSource implements ReviewSource
{
    /** The most GitLab answers in one page, of files as of discussions. */
    private const int PER_PAGE = 100;

    public function __construct(
        private RepoFacts $facts,
        private ForgeTransport $transport,
        /** the merge request asked for by number, or null for the branch's own */
        private ?int $number = null,
    ) {}

    #[\Override]
    public function key(): string
    {
        return $this->facts->reviewKey(SourceKind::GitLab, $this->number);
    }

    #[\Override]
    public function load(\Closure $onDone): void
    {
        $remote = $this->facts->remote;
        if (null === $remote) {
            $none = null;
            $onDone($none, $none); // no remote a forge could answer for

            return;
        }
        $project = 'projects/'.\rawurlencode($remote->path);
        if (null !== $this->number) {
            $this->read($project, $this->number, $onDone);

            return;
        }
        $this->transport->request('GET', $project.'/merge_requests?state=opened&per_page=1&source_branch='.\rawurlencode($this->facts->branch), body: null, onDone: function (
            ?Json $list,
            ?string $error,
        ) use ($project, $onDone): void {
            $iid = $list?->at(0, 'iid')->int();
            if (null === $iid) {
                $onDone(null, $error);

                return;
            }
            // The list leaves `diff_refs` out, and a new diff note has to quote them back.
            $this->read($project, $iid, $onDone);
        });
    }

    /** @param \Closure(?Review, ?string): void $onDone */
    private function read(string $project, int $iid, \Closure $onDone): void
    {
        $this->transport->request('GET', $project.'/merge_requests/'.$iid, body: null, onDone: function (?Json $mr, ?string $error) use ($project, $iid, $onDone): void {
            if (null === $mr) {
                $onDone(null, $error);

                return;
            }
            /** @param ?list<Json> $all */
            $read = function (?array $all, ?string $error) use ($mr, $onDone): void {
                $onDone(null === $all ? null : $this->review($mr, $all), $error);
            };
            $this->discussions($project.'/merge_requests/'.$iid, $read);
        });
    }

    /**
     * Every discussion of the merge request at $mr, all its pages: null and why when one failed.
     *
     * @param \Closure(?list<Json>, ?string): void $onDone
     * @param list<Json>                          $before the pages already read
     */
    private function discussions(string $mr, \Closure $onDone, array $before = [], int $page = 1): void
    {
        $this->transport->request('GET', $mr.'/discussions?per_page='.self::PER_PAGE.'&page='.$page, body: null, onDone: function (?Json $answer, ?string $error) use (
            $mr,
            $onDone,
            $before,
            $page,
        ): void {
            if (null === $answer || !$answer->isArray()) {
                $onDone(null, $error ?? ForgeTransport::INCOMPLETE);

                return;
            }
            $found = $answer->list();
            $all = [...$before, ...$found];
            \count($found) < self::PER_PAGE ? $onDone($all, $error) : $this->discussions($mr, $onDone, $all, $page + 1);
        });
    }

    #[\Override]
    public function reply(Review $review, Thread $thread, string $body, \Closure $onDone): void
    {
        $this->send('POST', $this->mr($review).'/discussions/'.$thread->id.'/notes', ['body' => $body], $onDone);
    }

    #[\Override]
    public function setResolved(Review $review, Thread $thread, bool $resolved, \Closure $onDone): void
    {
        $this->send('PUT', $this->mr($review).'/discussions/'.$thread->id, ['resolved' => $resolved], $onDone);
    }

    #[\Override]
    public function comment(Review $review, Anchor $anchor, string $body, \Closure $onDone): void
    {
        $this->diffOf($review, $anchor, function (?Json $file, ?string $unread) use ($review, $anchor, $body, $onDone): void {
            $position = [
                'base_sha' => (string) $review->baseSha,
                'start_sha' => (string) $review->startSha,
                'head_sha' => (string) $review->headSha,
                'old_path' => $file?->at('old_path')->string() ?? $anchor->path,
                'new_path' => $file?->at('new_path')->string() ?? $anchor->path,
            ];
            $path = $this->mr($review).'/discussions';
            $onLine = ['body' => $body, 'position' => ['position_type' => 'text', ...$position, ...self::lines($anchor, $file)]];
            // A line it has in no diff — of a file only renamed, or not in the merge request — GitLab
            // refuses, whatever its numbers. It takes the file, and the line is then said in words.
            $wholeFile = true;
            $onFile = ['body' => $anchor->onFile($body), 'position' => ['position_type' => 'file', ...$position]];
            $this->send('POST', $path, $onLine, fn (?string $error) => match (true) {
                !\str_contains((string) $error, 'line_code') => $onDone($error),
                // The numbers were a guess, then: the refusal, and why there was nothing better. A file
                // that has no diff has no numbers to guess.
                null !== $unread && '' !== $file?->at('diff')->string() => $onDone((string) $error.' (/diffs: '.$unread.')'),
                // The file no longer has a removed line, so its number would name another. And one with a
                // diff has a place for each: refused, the review is older than the merge request.
                Side::Old === $anchor->side, '' !== (string) $file?->at('diff')->string() => $onDone($error),
                default => $this->send('POST', $path, $onFile, static fn (?string $error) => $onDone($error, $wholeFile)),
            });
        });
    }

    /**
     * What the merge request says of the file $anchor is on: both its names
     * and its diff, which a new note has to quote. Null when it is not among
     * the changed ones, or GitLab would not say — before 15.7 it has no such
     * list. Whether the note will do without is then GitLab's to say.
     *
     * @param \Closure(?Json, ?string): void $onDone the file, and why the list could not be read
     */
    private function diffOf(Review $review, Anchor $anchor, \Closure $onDone): void
    {
        $versions = $this->mr($review).'/versions';
        $this->transport->request('GET', $versions.'?per_page='.self::PER_PAGE, body: null, onDone: function (?Json $answer, ?string $error) use ($review, $anchor, $onDone, $versions): void {
            $all = $answer?->list() ?? [];
            // One head has several when the target branch moved or was changed.
            $read = [$review->headSha, $review->baseSha, $review->startSha];
            $nth = \array_find_key(
                $all,
                static fn (Json $version): bool => [$version->at('head_commit_sha')->string(), $version->at('base_commit_sha')->string(), $version->at('start_commit_sha')->string()] === $read,
            );
            $why = $error ?? 'the merge request does not list the version you read';
            // The newest, which is first, is what /diffs is of. The numbers of a line in an earlier
            // one are that one's: with others GitLab refuses the note, or answers 500 and keeps it.
            match ($nth) {
                0 => $this->listed($review, $anchor, $onDone),
                null => $this->listed($review, $anchor, static fn (?Json $file, ?string $unread) => $onDone($file, $unread ?? $why)),
                default => $this->transport->request('GET', $versions.'/'.(string) $all[$nth]->at('id')->int(), body: null, onDone: static fn (
                    ?Json $version,
                    ?string $error,
                ) => true === $version?->at('diffs')->isArray()
                    ? $onDone(self::fileOf($version->at('diffs')->list(), $anchor), $error)
                    : $onDone(null, $error ?? ForgeTransport::INCOMPLETE)),
            };
        });
    }

    /** @param \Closure(?Json, ?string): void $onDone as {@see diffOf()}'s, from the list of what is changed now */
    private function listed(Review $review, Anchor $anchor, \Closure $onDone, int $page = 1): void
    {
        $this->transport->request('GET', $this->mr($review).'/diffs?per_page='.self::PER_PAGE.'&page='.$page, body: null, onDone: function (?Json $answer, ?string $error) use (
            $review,
            $anchor,
            $onDone,
            $page,
        ): void {
            if (null === $answer || !$answer->isArray()) {
                $onDone(null, $error ?? ForgeTransport::INCOMPLETE);

                return;
            }
            $files = $answer->list();
            $found = self::fileOf($files, $anchor);
            if (null !== $found || \count($files) < self::PER_PAGE) {
                $onDone($found, $error);

                return;
            }
            $this->listed($review, $anchor, $onDone, $page + 1);
        });
    }

    /** @param list<Json> $files */
    private static function fileOf(array $files, Anchor $anchor): ?Json
    {
        $found = \array_find($files, static fn (Json $file): bool => $anchor->path === $file->at('new_path')->string());

        // A removed line's file may be named by the name it had there.
        return $found ?? (Side::Old === $anchor->side ? \array_find($files, static fn (Json $file): bool => $anchor->path === $file->at('old_path')->string()) : null);
    }

    /**
     * The numbers GitLab wants of a line: a removed one's in the old file, an
     * added one's in the new, and of a line nobody touched both.
     *
     * @return array<string, int>
     */
    private static function lines(Anchor $anchor, ?Json $file): array
    {
        if (Side::Old === $anchor->side) {
            return ['old_line' => $anchor->line];
        }
        $diff = DiffDocument::parse((string) $file?->at('diff')->string());
        $lines = \array_merge(...\array_map(static fn (DiffHunk $hunk): array => $hunk->lines, $diff->hunks));
        $here = \array_find($lines, static fn (DiffLine $line): bool => $anchor->line === $line->newNo);
        $above = \array_filter($diff->hunks, static fn (DiffHunk $hunk): bool => $hunk->newStart < $anchor->line);
        $old = match (true) {
            null !== $here => $here->oldNo,
            // GitLab left the diff out — the file is too large: nothing is known.
            $diff->isEmpty() => null,
            default => $anchor->line + \array_sum(\array_map(static fn (DiffHunk $hunk): int => $hunk->oldCount - $hunk->newCount, $above)),
        };

        return [...(null === $old ? [] : ['old_line' => $old]), 'new_line' => $anchor->line];
    }

    #[\Override]
    public function converse(Review $review, string $body, \Closure $onDone): void
    {
        $this->send('POST', $this->mr($review).'/notes', ['body' => $body], $onDone);
    }

    private function mr(Review $review): string
    {
        $remote = $this->facts->remote;
        \assert(null !== $remote, description: 'a review was loaded, so the remote parsed');

        return 'projects/'.\rawurlencode($remote->path).'/merge_requests/'.$review->id;
    }

    /**
     * @param array<string, mixed>    $body
     * @param \Closure(?string): void $onDone
     */
    private function send(string $method, string $path, array $body, \Closure $onDone): void
    {
        $this->transport->request($method, $path, $body, static fn (?Json $answer, ?string $error) => $onDone($error));
    }

    /** @param list<Json> $discussions */
    private function review(Json $mr, array $discussions): Review
    {
        $head = $mr->at('diff_refs', 'head_sha')->string();
        $threads = [];
        $conversation = [];
        foreach ($discussions as $discussion) {
            $notes = \array_values(\array_filter($discussion->at('notes')->list(), static fn (Json $n): bool => $n->isArray() && !$n->at('system')->isTrue()));
            if ([] === $notes) {
                continue;
            }
            $comments = \array_map(self::note(...), $notes);
            $position = $notes[0]->at('position');
            $anchor = self::anchor($position);
            if (null === $anchor) {
                \array_push($conversation, ...$comments);

                continue;
            }
            $threads[] = new Thread(
                (string) $discussion->at('id')->string(),
                $anchor,
                $comments,
                $notes[0]->at('resolved')->isTrue(),
                // Written against an earlier head: the line it names is the old diff's. The file is still the file.
                !$anchor->wholeFile && null !== $head && ($position->at('head_sha')->string() ?? $head) !== $head,
            );
        }
        \usort($conversation, static fn (Comment $a, Comment $b): int => $a->createdAt <=> $b->createdAt);

        return new Review(
            SourceKind::GitLab,
            (string) $mr->at('iid')->int(),
            (string) $mr->at('title')->string(),
            $threads,
            $conversation,
            baseSha: $mr->at('diff_refs', 'base_sha')->string(),
            headSha: $head,
            url: $mr->at('web_url')->string(),
            startSha: $mr->at('diff_refs', 'start_sha')->string(),
            remote: $this->facts->remoteName,
        );
    }

    private static function anchor(Json $position): ?Anchor
    {
        $wholeFile = 'file' === $position->at('position_type')->string();
        $new = $wholeFile ? 1 : $position->at('new_line')->int();
        $line = $new ?? $position->at('old_line')->int();
        $path = null !== $new ? $position->at('new_path')->string() : $position->at('old_path')->string();

        return null !== $path && null !== $line ? new Anchor($path, $line, null !== $new ? Side::New : Side::Old, wholeFile: $wholeFile) : null;
    }

    private static function note(Json $note): Comment
    {
        return new Comment($note->at('author', 'username')->string() ?? '?', (string) $note->at('body')->string(), (string) $note->at('created_at')->string());
    }
}
