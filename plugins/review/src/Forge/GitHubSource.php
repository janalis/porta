<?php

declare(strict_types=1);

namespace Porta\ReviewPlugin\Forge;

use Porta\ReviewPlugin\Json;
use Porta\ReviewPlugin\Model\Anchor;
use Porta\ReviewPlugin\Model\Comment;
use Porta\ReviewPlugin\Model\Review;
use Porta\ReviewPlugin\Model\Side;
use Porta\ReviewPlugin\Model\SourceKind;
use Porta\ReviewPlugin\Model\Thread;
use Porta\ReviewPlugin\Source\ReviewSource;

/**
 * A GitHub pull request as a {@see ReviewSource}.
 *
 * GraphQL for reading, because only it says whether a thread is resolved, and
 * for replying and resolving, which only it can do on a thread. A new line
 * comment goes through REST: `pulls/{n}/comments` publishes at once, where the
 * GraphQL mutation leaves a pending review behind.
 */
final readonly class GitHubSource implements ReviewSource
{
    private const string AUTHOR = 'author { login }';
    private const string COMMENT = 'id author { login } body createdAt';
    private const string PAGE = 'pageInfo { hasNextPage endCursor } nodes';
    private const string THREAD = 'id isResolved isOutdated subjectType path line originalLine diffSide comments(first: 100) { '.self::PAGE.' { '.self::COMMENT.' } }';

    public function __construct(
        private RepoFacts $facts,
        private ForgeTransport $transport,
        /** the pull request asked for by number, or null for the branch's own */
        private ?int $number = null,
    ) {}

    #[\Override]
    public function key(): string
    {
        return $this->facts->reviewKey(SourceKind::GitHub, $this->transport->host, $this->number);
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
        [$declared, $open, $close] = null === $this->number
            ? ['$branch: String!', 'pullRequests(headRefName: $branch, states: [OPEN], first: 1, orderBy: {field: UPDATED_AT, direction: DESC}) { nodes {', '} }']
            : ['$number: Int!', 'pullRequest(number: $number) {', '}'];
        $query =
            'query($owner: String!, $name: String!, '
            .$declared
            .') { repository(owner: $owner, name: $name) { '
            .$open
            .' id number title url baseRefOid headRefOid '
            .self::AUTHOR
            .' comments(first: 100) { '
            .self::PAGE
            .' { '
            .self::COMMENT
            .' } } reviewThreads(first: 100) { '
            .self::PAGE
            .' { '
            .self::THREAD
            .' } } '
            .$close
            .' } }';
        $this->graphql(
            $query,
            ['owner' => $remote->owner(), 'name' => $remote->name(), ...(null === $this->number ? ['branch' => $this->facts->branch] : ['number' => $this->number])],
            function (
                ?Json $data,
                ?string $error,
            ) use ($onDone): void {
                $pr = null === $this->number ? $data?->at('repository', 'pullRequests', 'nodes', 0) : $data?->at('repository', 'pullRequest');
                if (null === $pr || !$pr->isArray()) {
                    $onDone(null, $error);

                    return;
                }
                $this->whole($pr, $onDone);
            },
        );
    }

    #[\Override]
    public function reply(Review $review, Thread $thread, string $body, \Closure $onDone): void
    {
        $this->mutate('addPullRequestReviewThreadReply(input: {pullRequestReviewThreadId: $id, body: $body}) { comment { id } }', ['id' => $thread->id, 'body' => $body], $onDone);
    }

    // @mago-expect lint:no-boolean-flag-parameter -- the bool IS the request: resolved or not.
    #[\Override]
    public function setResolved(Review $review, Thread $thread, bool $resolved, \Closure $onDone): void
    {
        $verb = $resolved ? 'resolveReviewThread' : 'unresolveReviewThread';
        $this->mutate($verb.'(input: {threadId: $id}) { thread { id } }', ['id' => $thread->id], $onDone);
    }

    #[\Override]
    public function comment(Review $review, Anchor $anchor, string $body, \Closure $onDone): void
    {
        $remote = $this->facts->remote;
        \assert(null !== $remote, description: 'a review was loaded, so the remote parsed');
        $path = \sprintf('repos/%s/pulls/%s/comments', $remote->path, $review->id);
        $on = ['commit_id' => (string) $review->headSha, 'path' => $anchor->path];
        $onLine = ['body' => $body, ...$on, 'line' => $anchor->line, 'side' => Side::Old === $anchor->side ? 'LEFT' : 'RIGHT'];
        $wholeFile = true;
        $onFile = ['body' => $anchor->onFile($body), ...$on, 'subject_type' => 'file'];
        $this->transport->request('POST', $path, $onLine, fn (?Json $answer, ?string $error) => match (true) {
            // It takes no comment at all there: the line is not what was wrong.
            \str_contains((string) $error, 'pull_request_review_thread.path') => $onDone('GitHub takes no comment on a file the pull request does not change'),
            // A line outside the diff, which it takes on the file. A removed line is no longer in the
            // file, so its number would name another.
            Side::New === $anchor->side && \str_contains((string) $error, 'pull_request_review_thread.line') => $this->transport->request(
                'POST',
                $path,
                $onFile,
                static fn (?Json $answer, ?string $error) => $onDone($error, $wholeFile),
            ),
            default => $onDone($error),
        });
    }

    #[\Override]
    public function converse(Review $review, string $body, \Closure $onDone): void
    {
        $this->mutate('addComment(input: {subjectId: $id, body: $body}) { commentEdge { node { id } } }', ['id' => $review->handle, 'body' => $body], $onDone);
    }

    /**
     * @param array<string, string>   $variables
     * @param \Closure(?string): void $onDone
     */
    private function mutate(string $field, array $variables, \Closure $onDone): void
    {
        $declared = ['$id: ID!'];
        if (\array_key_exists('body', $variables)) {
            $declared[] = '$body: String!';
        }
        $this->graphql('mutation('.\implode(', ', $declared).') { '.$field.' }', $variables, static fn (?Json $data, ?string $error) => $onDone($error));
    }

    /**
     * @param array<string, int|string>      $variables
     * @param \Closure(?Json, ?string): void $onDone the `data` object
     */
    private function graphql(string $query, array $variables, \Closure $onDone): void
    {
        $this->transport->request('POST', path: 'graphql', body: ['query' => $query, 'variables' => $variables], onDone: static function (?Json $answer, ?string $error) use ($onDone): void {
            $onDone($answer?->at('data'), $error);
        });
    }

    /**
     * The pull request with every page of its lists: the first came with it.
     *
     * @param \Closure(?Review, ?string): void $onDone
     */
    private function whole(Json $pr, \Closure $onDone): void
    {
        $id = (string) $pr->at('id')->string();
        $noError = null;
        /** @param list<Json> $said */
        $threads = fn (array $said) => $this->pages($id, 'PullRequest', 'reviewThreads', self::THREAD, $pr->at('reviewThreads'), $onDone, fn (array $found) => $this->replies(
            $found,
            $onDone,
            /** @param array<string, list<Json>> $replies */
            fn (array $replies) => $onDone($this->review($pr, $said, $found, $replies), $noError),
        ));
        $this->pages($id, 'PullRequest', 'comments', self::COMMENT, $pr->at('comments'), $onDone, $threads);
    }

    /**
     * The comments of the threads that have more than came with them, by thread id.
     *
     * @param list<Json>                                 $threads
     * @param \Closure(?Review, ?string): void           $onFail
     * @param \Closure(array<string, list<Json>>): void $onDone
     * @param array<string, list<Json>>                  $read
     */
    private function replies(array $threads, \Closure $onFail, \Closure $onDone, array $read = []): void
    {
        $thread = \array_find($threads, static fn (Json $t): bool => $t->at('comments', 'pageInfo', 'hasNextPage')->isTrue() && !\array_key_exists((string) $t->at('id')->string(), $read));
        if (null === $thread) {
            $onDone($read);

            return;
        }
        $id = (string) $thread->at('id')->string();
        $this->pages($id, 'PullRequestReviewThread', 'comments', self::COMMENT, $thread->at('comments'), $onFail, fn (array $all) => $this->replies($threads, $onFail, $onDone, [
            ...$read,
            $id => $all,
        ]));
    }

    /**
     * Every node of a list, whose first page is $page: the others are asked of the node it belongs to.
     * One that cannot be read fails the load, as half a review looks like a whole one.
     *
     * @param \Closure(?Review, ?string): void $onFail
     * @param \Closure(list<Json>): void       $onDone
     * @param list<Json>                       $before
     */
    private function pages(string $id, string $type, string $field, string $of, Json $page, \Closure $onFail, \Closure $onDone, array $before = []): void
    {
        $all = [...$before, ...$page->at('nodes')->list()];
        if (!$page->at('pageInfo', 'hasNextPage')->isTrue()) {
            $onDone($all);

            return;
        }
        $query = 'query($id: ID!, $after: String!) { node(id: $id) { ... on '.$type.' { '.$field.'(first: 100, after: $after) { '.self::PAGE.' { '.$of.' } } } } }';
        $this->graphql(
            $query,
            ['id' => $id, 'after' => (string) $page->at('pageInfo', 'endCursor')->string()],
            function (?Json $data, ?string $error) use ($id, $type, $field, $of, $onFail, $onDone, $all): void {
                $next = $data?->at('node', $field);
                null !== $next && $next->isArray() ? $this->pages($id, $type, $field, $of, $next, $onFail, $onDone, $all) : $onFail(null, $error ?? ForgeTransport::INCOMPLETE);
            },
        );
    }

    /**
     * @param list<Json>                $said    the conversation
     * @param list<Json>                $found   the threads
     * @param array<string, list<Json>> $replies a thread's comments, where they were more than a page
     */
    private function review(Json $pr, array $said, array $found, array $replies): Review
    {
        $threads = [];
        foreach ($found as $node) {
            $id = (string) $node->at('id')->string();
            $comments = self::comments($replies[$id] ?? $node->at('comments', 'nodes')->list());
            $wholeFile = 'FILE' === $node->at('subjectType')->string();
            $current = $wholeFile ? 1 : $node->at('line')->int();
            $line = $current ?? $node->at('originalLine')->int();
            $path = $node->at('path')->string();
            if ([] === $comments || null === $path || null === $line) {
                continue;
            }
            $threads[] = new Thread(
                $id,
                new Anchor($path, $line, 'LEFT' === $node->at('diffSide')->string() ? Side::Old : Side::New, wholeFile: $wholeFile),
                $comments,
                $node->at('isResolved')->isTrue(),
                // An outdated thread has no line in the current diff: GitHub answers `line: null`.
                $node->at('isOutdated')->isTrue() || null === $current,
            );
        }

        return new Review(
            SourceKind::GitHub,
            (string) $pr->at('number')->int(),
            (string) $pr->at('title')->string(),
            $threads,
            self::comments($said),
            baseSha: $pr->at('baseRefOid')->string(),
            headSha: $pr->at('headRefOid')->string(),
            url: $pr->at('url')->string(),
            handle: (string) $pr->at('id')->string(),
            remote: $this->facts->remoteName,
        );
    }

    /**
     * @param list<Json> $nodes
     *
     * @return list<Comment>
     */
    private static function comments(array $nodes): array
    {
        // A deleted account answers `author: null`; GitHub itself shows "ghost".
        return \array_map(
            static fn (Json $node): Comment => new Comment($node->at('author', 'login')->string() ?? 'ghost', (string) $node->at('body')->string(), (string) $node->at('createdAt')->string()),
            $nodes,
        );
    }
}
