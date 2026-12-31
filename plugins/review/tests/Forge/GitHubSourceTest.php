<?php

declare(strict_types=1);

namespace Porta\ReviewPlugin\Tests\Forge;

use PHPUnit\Framework\TestCase;
use Porta\ReviewPlugin\Forge\GitHubSource;
use Porta\ReviewPlugin\Forge\RemoteUrl;
use Porta\ReviewPlugin\Forge\RepoFacts;
use Porta\ReviewPlugin\Model\Anchor;
use Porta\ReviewPlugin\Model\Comment;
use Porta\ReviewPlugin\Model\Review;
use Porta\ReviewPlugin\Model\Side;
use Porta\ReviewPlugin\Model\SourceKind;
use Porta\ReviewPlugin\Model\Thread;
use Porta\ReviewPlugin\Tests\Support\FakeForge;
use Porta\ReviewPlugin\Tests\Support\UsesFakeForge;
use Porta\Tests\Support\PumpsLoop;

/**
 * A pull request read from `gh api graphql` and answered through it. The
 * fixture is a real answer from GitHub's API — the shape, the nulls, a thread
 * gone outdated — with the people and their words replaced, plus two threads
 * in the same shape: one current, one on the LEFT side by a deleted account.
 */
final class GitHubSourceTest extends TestCase
{
    use PumpsLoop;
    use UsesFakeForge;

    private FakeForge $forge;

    private function source(?string $remote = 'git@github.com:acme/app.git'): GitHubSource
    {
        $this->forge = new FakeForge();

        return new GitHubSource(new RepoFacts('feature/tidy', null === $remote ? null : RemoteUrl::parse($remote)), $this->forge->transport());
    }

    private function load(GitHubSource $source): ?Review
    {
        $done = false;
        $review = null;
        $source->load(static function (?Review $r, ?string $error) use (&$done, &$review): void {
            $done = true;
            $review = $r;
        });
        $this->await(static function () use (&$done): bool {
            return $done;
        }, what: 'the load');

        return $review;
    }

    /** @param \Closure(\Closure(?string): void): void $verb */
    private function write(\Closure $verb): ?string
    {
        $done = false;
        $error = null;
        $verb(static function (?string $e) use (&$done, &$error): void {
            $done = true;
            $error = $e;
        });
        $this->await(static function () use (&$done): bool {
            return $done;
        }, what: 'the write');

        return $error;
    }

    public function testThePullRequestOfTheBranchIsReadWhole(): void
    {
        $source = $this->source();
        $this->forge->answerFixture('github-pull-request.json');

        $review = $this->load($source);

        $this->assertInstanceOf(Review::class, $review);
        $this->assertSame([SourceKind::GitHub, '12', 'Tidy the dumper', 'PR #12'], [$review->kind, $review->id, $review->title, $review->label()]);
        $this->assertSame('https://github.com/acme/app/pull/12', $review->url);
        $this->assertSame(['f8e2d141185d86c0db4d833b0ee23af9a379ff47', 'e25895125a800deba1db2e7f3274ccb2eecde3e1'], [$review->baseSha, $review->headSha]);
        $this->assertSame('PR_kwDOAAb9Ss8AAAABFgX71A', $review->handle, 'the node id a review-level comment is addressed to');
        $this->assertCount(3, $review->conversation);
        $this->assertSame(['bob', "Comment 1.\nSecond line.", '2026-09-28T17:59:54Z'], [$review->conversation[0]->author, $review->conversation[0]->body, $review->conversation[0]->createdAt]);

        [$outdated, $current, $left] = $review->threads;
        $this->assertTrue($outdated->resolved);
        $this->assertTrue($outdated->outdated, '`line: null` — GitHub no longer places it');
        $this->assertSame(1555, $outdated->anchor->line, 'so it keeps the line it was written on');
        $this->assertSame(['PRRT_current', 42, Side::New, false, false], [$current->id, $current->anchor->line, $current->anchor->side, $current->resolved, $current->outdated]);
        $this->assertSame('bob: Rename this. · 2', $current->summary());
        $this->assertSame([Side::Old, 'ghost'], [$left->anchor->side, $left->first()->author], 'LEFT is the old side; a deleted account is "ghost", as on GitHub');

        $call = $this->forge->calls()[0];
        $this->assertSame('graphql', $call['argv'][3]);
        $this->assertSame(['owner' => 'acme', 'name' => 'app', 'branch' => 'feature/tidy'], $this->forge->body(0)['variables']);
    }

    public function testAThreadWithoutACommentAPathOrALineIsLeftOut(): void
    {
        $source = $this->source();
        $node = static fn (array $over): array => [
            ...['id' => 'x', 'path' => 'a.php', 'line' => 1, 'diffSide' => 'RIGHT', 'comments' => ['nodes' => [['author' => ['login' => 'a'], 'body' => 'b', 'createdAt' => '']]]],
            ...$over,
        ];
        $this->forge->answerJson([
            'data' => [
                'repository' => [
                    'pullRequests' => [
                        'nodes' => [[
                            'number' => 1,
                            'title' => 't',
                            'reviewThreads' => ['nodes' => [
                                $node(['comments' => ['nodes' => []]]),
                                $node(['path' => null]),
                                $node(['line' => null, 'originalLine' => null]),
                                $node(['id' => 'kept']),
                                $node(['id' => 'file', 'subjectType' => 'FILE', 'line' => null]),
                            ]],
                        ]],
                    ],
                ],
            ],
        ]);

        $review = $this->load($source);

        $this->assertSame(['kept', 'file'], \array_map(static fn (Thread $t): string => $t->id, $review->threads ?? []));
        $this->assertSame(
            [true, 1, false],
            [$review?->threads[1]->anchor->wholeFile, $review?->threads[1]->anchor->line, $review?->threads[1]->outdated],
            'one on the whole file is on its first line',
        );
        $this->assertSame([], $review?->conversation, 'no comments connection: no conversation');
    }

    /**
     * @param list<array<string, mixed>> $nodes
     *
     * @return array<string, mixed>
     */
    private static function page(array $nodes, ?string $next = null): array
    {
        return ['pageInfo' => ['hasNextPage' => null !== $next, 'endCursor' => $next ?? 'last'], 'nodes' => $nodes];
    }

    /** @return array<string, mixed> */
    private static function said(string $body): array
    {
        return ['author' => ['login' => 'a'], 'body' => $body, 'createdAt' => ''];
    }

    /**
     * @param array<string, mixed> $comments
     *
     * @return array<string, mixed>
     */
    private static function thread(string $id, array $comments): array
    {
        return ['id' => $id, 'path' => 'a.php', 'line' => 1, 'diffSide' => 'RIGHT', 'comments' => $comments];
    }

    /** @return array<string, mixed> a pull request with more of everything than its first answer holds */
    private static function long(): array
    {
        return [
            'data' => [
                'repository' => [
                    'pullRequests' => [
                        'nodes' => [[
                            'id' => 'PR_1',
                            'number' => 1,
                            'title' => 't',
                            'comments' => self::page([self::said('c1')], next: 'C1'),
                            'reviewThreads' => self::page([self::thread('T1', self::page([self::said('r1')], next: 'R1'))], next: 'T1c'),
                        ]],
                    ],
                ],
            ],
        ];
    }

    public function testEveryPageOfTheConversationTheThreadsAndTheirRepliesIsRead(): void
    {
        $source = $this->source();
        $this->forge
            ->answerJson(self::long())
            ->answerJson(['data' => ['node' => ['comments' => self::page([self::said('c2')], next: 'C2')]]])
            ->answerJson(['data' => ['node' => ['comments' => self::page([self::said('c3')])]]])
            ->answerJson(['data' => ['node' => ['reviewThreads' => self::page([self::thread('T2', self::page([self::said('s1')])), self::thread('T3', self::page([self::said('u1')], next: 'U1'))])]]])
            ->answerJson(['data' => ['node' => ['comments' => self::page([self::said('r2')])]]])
            ->answerJson(['data' => ['node' => ['comments' => self::page([self::said('u2')])]]]);

        $review = $this->load($source);

        $bodies = static fn (array $comments): array => \array_map(static fn (Comment $c): string => $c->body, $comments);
        $this->assertSame(['c1', 'c2', 'c3'], $bodies($review->conversation ?? []));
        $this->assertSame(
            [['T1', ['r1', 'r2']], ['T2', ['s1']], ['T3', ['u1', 'u2']]],
            \array_map(static fn (Thread $t): array => [$t->id, $bodies($t->comments)], $review->threads ?? []),
        );
        $this->assertSame(
            [['PR_1', 'C1'], ['PR_1', 'C2'], ['PR_1', 'T1c'], ['T1', 'R1'], ['T3', 'U1']],
            \array_map(fn (int $i): array => \array_values($this->forge->body($i)['variables']), \range(1, end: 5)),
        );
    }

    /** Not the last page: the threads after it would be missing, and nothing would say so. */
    public function testAPageThatComesBackEmptyFailsTheLoad(): void
    {
        foreach (['', '{"data":{"node":null}}'] as $empty) {
            $source = $this->source();
            $this->forge->answerJson(self::long())->answer($empty);

            $this->assertSame(
                'The server left out part of the review',
                $this->write(static fn (\Closure $done) => $source->load(static fn (?Review $r, ?string $e) => $done(null === $r ? $e : 'half a review'))),
            );
        }
    }

    public function testAPageThatCannotBeReadFailsTheLoad(): void
    {
        $source = $this->source();
        $this->forge->answerJson(self::long())->answer('{"message":"timeout"}', code: 1);

        $this->assertSame('timeout', $this->write(static fn (\Closure $done) => $source->load(static fn (?Review $r, ?string $e) => $done(null === $r ? $e : 'half a review'))));
    }

    public function testNoPullRequestNoRemoteAndAFailureAreThreeAnswers(): void
    {
        $source = $this->source();
        $this->forge->answerJson(['data' => ['repository' => ['pullRequests' => ['nodes' => []]]]]);
        $this->assertNull($this->load($source), 'no open pull request for the branch');

        $this->assertNull($this->load($this->source(null)), 'no remote: nothing asked');
        $this->assertSame([], $this->forge->calls());

        $source = $this->source();
        $this->forge->answer('{"message":"Bad credentials"}', code: 1);
        $error = 'unset';
        $done = false;
        $source->load(static function (?Review $r, ?string $e) use (&$error, &$done): void {
            $error = $e;
            $done = true;
        });
        $this->await(static function () use (&$done): bool {
            return $done;
        });
        $this->assertSame('Bad credentials', $error);
    }

    public function testEachWriteIsTheMutationOrRequestItNeeds(): void
    {
        $source = $this->source();
        $this->forge->answerFixture('github-pull-request.json');
        $review = $this->load($source);
        \assert(null !== $review, description: 'loaded');
        $thread = $review->threads[1];
        foreach (\range(start: 1, end: 5) as $ignored) {
            $this->forge->answerJson(['data' => []]);
        }

        $this->assertNull($this->write(static fn (\Closure $done) => $source->reply($review, $thread, body: 'Fixed.', onDone: $done)));
        $this->assertStringContainsString('addPullRequestReviewThreadReply', (string) $this->forge->body(1)['query']);
        $this->assertSame(['id' => 'PRRT_current', 'body' => 'Fixed.'], $this->forge->body(1)['variables']);

        $this->write(static fn (\Closure $done) => $source->setResolved($review, $thread, resolved: true, onDone: $done));
        $this->assertStringContainsString('resolveReviewThread(input: {threadId: $id})', (string) $this->forge->body(2)['query']);
        $this->assertStringNotContainsString('$body', (string) $this->forge->body(2)['query'], 'no body declared when none is sent');
        $this->write(static fn (\Closure $done) => $source->setResolved($review, $thread, resolved: false, onDone: $done));
        $this->assertStringContainsString('unresolveReviewThread', (string) $this->forge->body(3)['query']);

        $this->write(static fn (\Closure $done) => $source->converse($review, body: 'Ready?', onDone: $done));
        $this->assertStringContainsString('addComment', (string) $this->forge->body(4)['query']);
        $this->assertSame(['id' => 'PR_kwDOAAb9Ss8AAAABFgX71A', 'body' => 'Ready?'], $this->forge->body(4)['variables']);

        $this->write(static fn (\Closure $done) => $source->comment($review, new Anchor('src/A.php', 9, Side::Old), body: 'Why?', onDone: $done));
        $this->assertSame(['api', '--method', 'POST', 'repos/acme/app/pulls/12/comments'], \array_slice($this->forge->calls()[5]['argv'], offset: 0, length: 4));
        $this->assertSame(['body' => 'Why?', 'commit_id' => 'e25895125a800deba1db2e7f3274ccb2eecde3e1', 'path' => 'src/A.php', 'line' => 9, 'side' => 'LEFT'], $this->forge->body(5));
    }

    public function testANewCommentOnTheNewSideIsRight(): void
    {
        $source = $this->source();
        $this->forge->answerFixture('github-pull-request.json')->answer('{"message":"Unprocessable"}', code: 1);
        $review = $this->load($source);
        \assert(null !== $review, description: 'loaded');

        $error = $this->write(static fn (\Closure $done) => $source->comment($review, new Anchor('src/A.php', 3), body: 'Hm', onDone: $done));

        $this->assertSame('RIGHT', $this->forge->body(1)['side']);
        $this->assertSame('Unprocessable', $error, 'a refused write says why');
    }

    /** GitHub's answers of 2026-12-31, to a line outside the diff and to a file outside the pull request. */
    private static function refusal(string $field): string
    {
        return '{"message":"Validation Failed","errors":[{"resource":"PullRequestReviewComment","code":"custom","field":"pull_request_review_thread.'.$field.'","message":"could not be resolved"}]}';
    }

    public function testALineOutsideTheDiffIsACommentOnTheFileThatSaysTheLine(): void
    {
        $source = $this->source();
        $this->forge->answerFixture('github-pull-request.json')->answer(self::refusal('line'), code: 1)->answerJson(['id' => 1]);
        $review = $this->load($source);
        \assert(null !== $review, description: 'the fixture is a review');

        $onFile = null;
        $this->assertNull($this->write(static function (\Closure $done) use ($source, $review, &$onFile): void {
            $source->comment($review, new Anchor('src/A.php', 28), body: 'Why?', onDone: static function (
                ?string $error,
                bool $wholeFile = false,
            ) use ($done, &$onFile): void {
                $onFile = $wholeFile;
                $done($error);
            });
        }));
        $this->assertTrue($onFile, 'and says that is where it went');
        $this->assertSame(28, $this->forge->body(1)['line'] ?? null, 'the line is asked for first');
        $this->assertSame(['body' => '`L28` Why?', 'commit_id' => $review->headSha, 'path' => 'src/A.php', 'subject_type' => 'file'], $this->forge->body(2));
    }

    public function testARefusalIsTheAnswerWhereTheFileWouldBeTheWrongPlace(): void
    {
        $source = $this->source();
        $this->forge
            ->answerFixture('github-pull-request.json')
            ->answer(self::refusal('line'), code: 1)
            ->answer(self::refusal('path'), code: 1)
            ->answer('{"message":"Not Found"}', code: 1);
        $review = $this->load($source);
        \assert(null !== $review, description: 'the fixture is a review');
        $said = [];
        foreach ([Side::Old, Side::New, Side::New] as $side) {
            $said[] = $this->write(static fn (\Closure $done) => $source->comment($review, new Anchor('src/A.php', 28, $side), body: 'Why?', onDone: $done));
        }

        $this->assertSame(
            [
                'Validation Failed: pull_request_review_thread.line could not be resolved',
                'GitHub takes no comment on a file the pull request does not change',
                'Not Found',
            ],
            $said,
        );
        $this->assertCount(4, $this->forge->calls(), 'nothing was sent again');
    }

    public function testAPullRequestAskedForByNumberIsReadWhateverTheBranch(): void
    {
        $this->forge = new FakeForge();
        $source = new GitHubSource(new RepoFacts('', RemoteUrl::parse('git@github.com:acme/app.git'), 'upstream'), $this->forge->transport(), number: 42);
        $this->forge->answerJson(['data' => ['repository' => ['pullRequest' => ['number' => 42, 'title' => 'Theirs']]]]);

        $review = $this->load($source);

        $this->assertSame(['PR #42', 'Theirs', 'upstream'], [$review?->label(), $review?->title, $review?->remote]);
        $body = $this->forge->body(0);
        $this->assertSame(['owner' => 'acme', 'name' => 'app', 'number' => 42], $body['variables']);
        $this->assertIsString($body['query']);
        $this->assertStringContainsString('query($owner: String!, $name: String!, $number: Int!)', $body['query']);
        $this->assertStringContainsString('pullRequest(number: $number)', $body['query']);
        $this->assertSame(\substr_count($body['query'], needle: '{'), \substr_count($body['query'], needle: '}'), 'every brace closed');
    }
}
