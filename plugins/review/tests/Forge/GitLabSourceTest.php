<?php

declare(strict_types=1);

namespace Porta\ReviewPlugin\Tests\Forge;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Porta\ReviewPlugin\Forge\GitLabSource;
use Porta\ReviewPlugin\Forge\RemoteUrl;
use Porta\ReviewPlugin\Forge\RepoFacts;
use Porta\ReviewPlugin\Model\Anchor;
use Porta\ReviewPlugin\Model\Comment;
use Porta\ReviewPlugin\Model\Review;
use Porta\ReviewPlugin\Model\Side;
use Porta\ReviewPlugin\Model\SourceKind;
use Porta\ReviewPlugin\Tests\Support\FakeForge;
use Porta\ReviewPlugin\Tests\Support\UsesFakeForge;
use Porta\Tests\Support\PumpsLoop;

/**
 * A merge request read from `glab api` — three requests, since the list leaves
 * out the diff refs a new note must quote — and answered through it. The
 * fixtures are a real merge request and its 31 discussions from GitLab's API,
 * with the people and their words replaced: system notes, individual notes and
 * two diff-note threads, one written against an earlier head.
 */
final class GitLabSourceTest extends TestCase
{
    use PumpsLoop;
    use UsesFakeForge;

    private FakeForge $forge;

    private function source(?string $remote = 'git@gitlab.com:acme/tools/app.git'): GitLabSource
    {
        $this->forge = new FakeForge();

        return new GitLabSource(new RepoFacts('feature/x y', null === $remote ? null : RemoteUrl::parse($remote)), $this->forge->transport('gitlab.com'));
    }

    /** @return array{0: ?Review, 1: ?string} */
    private function load(GitLabSource $source): array
    {
        $answer = null;
        $source->load(static function (?Review $r, ?string $error) use (&$answer): void {
            $answer = [$r, $error];
        });
        $this->await(static function () use (&$answer): bool {
            return null !== $answer;
        }, what: 'the load');
        \assert(\is_array($answer), description: 'answered');

        return $answer;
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

    private function loaded(GitLabSource $source): Review
    {
        $this->forge
            ->answerJson([['iid' => 7]])
            ->answerFixture('gitlab-merge-request.json')
            ->answerFixture('gitlab-discussions.json');
        [$review] = $this->load($source);
        \assert(null !== $review, description: 'loaded');

        return $review;
    }

    public function testTheMergeRequestOfTheBranchIsReadWhole(): void
    {
        $source = $this->source();
        $review = $this->loaded($source);

        $this->assertSame([SourceKind::GitLab, '7', 'Tidy the dumper', 'MR !7'], [$review->kind, $review->id, $review->title, $review->label()]);
        $this->assertSame('https://gitlab.com/acme/app/-/merge_requests/7', $review->url);
        $this->assertNotNull($review->startSha, 'the start sha a new diff note quotes back');
        $this->assertCount(2, $review->threads, 'the two diff notes; every other discussion is conversation or system');
        $this->assertCount(6, $review->conversation, 'the notes a person wrote, system notes left out');
        $sorted = \array_map(static fn (Comment $c): string => $c->createdAt, $review->conversation);
        $copy = $sorted;
        \sort($copy);
        $this->assertSame($copy, $sorted, 'oldest first');

        [$first] = $review->threads;
        $this->assertSame([Side::New, 'src/Dumper.php', 320, true], [$first->anchor->side, $first->anchor->path, $first->anchor->line, $first->resolved]);
        $this->assertFalse($first->outdated, 'written against the head the merge request still has');

        $argv = \array_map(static fn (array $c): string => $c['argv'][3], $this->forge->calls());
        $this->assertSame(
            [
                'projects/acme%2Ftools%2Fapp/merge_requests?state=opened&per_page=1&source_branch=feature%2Fx%20y',
                'projects/acme%2Ftools%2Fapp/merge_requests/7',
                'projects/acme%2Ftools%2Fapp/merge_requests/7/discussions?per_page=100&page=1',
            ],
            $argv,
        );
    }

    public function testEachStepCanComeBackEmptyOrFailed(): void
    {
        $source = $this->source();
        $this->forge->answerJson([]);
        $this->assertSame([null, null], $this->load($source), 'no open merge request for the branch');

        $source = $this->source();
        $this->forge->answerJson([['iid' => 7]])->answer('{"message":"403 Forbidden"}', code: 1);
        $this->assertSame([null, '403 Forbidden'], $this->load($source));

        $source = $this->source();
        $this->forge
            ->answerJson([['iid' => 7]])
            ->answerFixture('gitlab-merge-request.json')
            ->answer('{"error":"timeout"}', code: 1);
        $this->assertSame([null, 'timeout'], $this->load($source));

        $this->assertSame([null, null], $this->load($this->source(null)), 'no remote: nothing asked');
    }

    public function testAnOldSideNoteAndAThreadedDiscussionOffTheDiff(): void
    {
        $source = $this->source();
        $this->forge
            ->answerJson([['iid' => 7]])
            ->answerFixture('gitlab-merge-request.json')
            ->answerJson([
                [
                    'id' => 'd1',
                    'notes' => [[
                        'type' => 'DiffNote',
                        'author' => ['username' => 'bob'],
                        'body' => 'Gone?',
                        'created_at' => '1',
                        'position' => ['old_path' => 'a.php', 'new_path' => 'a.php', 'old_line' => 4, 'new_line' => null, 'head_sha' => '93f955032715667fdad584fdb8ea7b5d57692c08'],
                    ]],
                ],
                [
                    'id' => 'd2',
                    'notes' => [
                        ['type' => 'DiscussionNote', 'author' => ['username' => 'carol'], 'body' => 'Overall fine', 'created_at' => '2'],
                        ['type' => 'DiscussionNote', 'body' => 'Thanks', 'created_at' => '3'],
                    ],
                ],
                'not a discussion',
            ]);

        [$review] = $this->load($source);

        \assert(null !== $review, description: 'loaded');
        $this->assertSame([Side::Old, 4, 'a.php'], [$review->threads[0]->anchor->side, $review->threads[0]->anchor->line, $review->threads[0]->anchor->path]);
        $this->assertTrue($review->threads[0]->outdated, 'written against a head the merge request has moved past');
        $this->assertSame(['carol', '?'], \array_map(static fn (Comment $c): string => $c->author, $review->conversation), 'a threaded discussion off the diff joins the conversation');
    }

    public function testEachWriteIsTheRequestItNeeds(): void
    {
        $source = $this->source();
        $review = $this->loaded($source);
        $thread = $review->threads[1];
        foreach (\range(start: 1, end: 3) as $ignored) {
            $this->forge->answerJson([]);
        }
        $mr = 'projects/acme%2Ftools%2Fapp/merge_requests/7';

        $this->assertNull($this->write(static fn (\Closure $done) => $source->reply($review, $thread, body: 'Fixed.', onDone: $done)));
        $this->assertSame(['POST', $mr.'/discussions/'.$thread->id.'/notes'], \array_slice($this->forge->calls()[3]['argv'], offset: 2, length: 2));
        $this->assertSame(['body' => 'Fixed.'], $this->forge->body(3));

        $this->write(static fn (\Closure $done) => $source->setResolved($review, $thread, resolved: true, onDone: $done));
        $this->assertSame(['PUT', $mr.'/discussions/'.$thread->id], \array_slice($this->forge->calls()[4]['argv'], offset: 2, length: 2));
        $this->assertSame(['resolved' => true], $this->forge->body(4));

        $this->write(static fn (\Closure $done) => $source->converse($review, body: 'Ready?', onDone: $done));
        $this->assertSame(['POST', $mr.'/notes'], \array_slice($this->forge->calls()[5]['argv'], offset: 2, length: 2));
    }

    /** The newest first: the fixture's head, and one before it. */
    private const array VERSIONS = [
        [
            'id' => 9,
            'head_commit_sha' => '315028906e2a7ad27ce6bce3b4d72f4f5c142633',
            'base_commit_sha' => 'c1c0a9f1f0fd33d96b9aa47c690734e8628c6847',
            'start_commit_sha' => 'c1c0a9f1f0fd33d96b9aa47c690734e8628c6847',
        ],
        ['id' => 7, 'head_commit_sha' => 'earlier', 'base_commit_sha' => 'other', 'start_commit_sha' => 'start'],
        ['id' => 6, 'head_commit_sha' => 'earlier', 'base_commit_sha' => 'base', 'start_commit_sha' => 'other'],
        ['id' => 8, 'head_commit_sha' => 'earlier', 'base_commit_sha' => 'base', 'start_commit_sha' => 'start'],
    ];

    private const array FILES = [
        ['old_path' => 'src/B.php', 'new_path' => 'src/B.php', 'diff' => "@@ -1 +1 @@\n-x\n+y\n"],
        [
            'old_path' => 'src/Was.php',
            'new_path' => 'src/A.php',
            'diff' => "@@ -4,3 +4,4 @@ class A\n a\n-b\n+c\n+d\n e\n@@ -20,3 +21,2 @@\n f\n-g\n h\n",
        ],
        ['old_path' => 'src/Old.php', 'new_path' => 'src/Moved.php', 'diff' => '', 'renamed_file' => true],
        ['old_path' => 'src/Old2.php', 'new_path' => 'src/Collapsed.php', 'diff' => '', 'collapsed' => true],
        ['old_path' => 'src/Old3.php', 'new_path' => 'src/Huge.php', 'diff' => '', 'too_large' => true],
        ['old_path' => 'src/Large.php', 'new_path' => 'src/Large.php', 'diff' => '', 'too_large' => true],
    ];

    /** @return iterable<string, array{Anchor, array{string, string}, array<string, int>}> */
    public static function linesOfAMergeRequest(): iterable
    {
        $names = ['src/Was.php', 'src/A.php'];
        yield 'an added line has a number in the new file alone' => [new Anchor('src/A.php', 6), $names, ['new_line' => 6]];
        yield 'a removed one in the old alone, under the new name' => [new Anchor('src/A.php', 5, Side::Old), $names, ['old_line' => 5]];
        yield 'and under the one it had' => [new Anchor('src/Was.php', 5, Side::Old), $names, ['old_line' => 5]];
        yield 'an untouched one has both' => [new Anchor('src/A.php', 7), $names, ['old_line' => 6, 'new_line' => 7]];
        yield 'above every hunk they are the same' => [new Anchor('src/A.php', 2), $names, ['old_line' => 2, 'new_line' => 2]];
        yield 'between two, moved by the first' => [new Anchor('src/A.php', 12), $names, ['old_line' => 11, 'new_line' => 12]];
        yield 'below them all, by all of them' => [new Anchor('src/A.php', 30), $names, ['old_line' => 30, 'new_line' => 30]];
        yield 'of a file too large nothing more is known' => [new Anchor('src/Large.php', 9), ['src/Large.php', 'src/Large.php'], ['new_line' => 9]];
        yield 'nor of one renamed as well' => [new Anchor('src/Huge.php', 9), ['src/Old3.php', 'src/Huge.php'], ['new_line' => 9]];
        yield 'or left out until asked for' => [new Anchor('src/Collapsed.php', 9), ['src/Old2.php', 'src/Collapsed.php'], ['new_line' => 9]];
    }

    /**
     * @param array{string, string} $names
     * @param array<string, int>    $lines
     */
    #[DataProvider('linesOfAMergeRequest')]
    public function testACommentQuotesBothNamesOfTheFileAndTheNumbersOfItsLine(Anchor $anchor, array $names, array $lines): void
    {
        $source = $this->source();
        $review = $this->loaded($source);
        $this->forge->answerJson(self::VERSIONS)->answerJson(self::FILES)->answerJson([]);

        $this->assertNull($this->write(static fn (\Closure $done) => $source->comment($review, $anchor, body: 'Why?', onDone: $done)));

        $mr = 'projects/acme%2Ftools%2Fapp/merge_requests/7';
        $this->assertSame($mr.'/diffs?per_page=100&page=1', $this->forge->calls()[4]['argv'][3]);
        $this->assertSame(['POST', $mr.'/discussions'], \array_slice($this->forge->calls()[5]['argv'], offset: 2, length: 2));
        $this->assertSame(
            [
                'body' => 'Why?',
                'position' => [
                    'position_type' => 'text',
                    'base_sha' => $review->baseSha,
                    'start_sha' => $review->startSha,
                    'head_sha' => $review->headSha,
                    'old_path' => $names[0],
                    'new_path' => $names[1],
                    ...$lines,
                ],
            ],
            $this->forge->body(5),
        );
    }

    /** @return iterable<string, array{string, string}> the file commented on, and its old name */
    public static function filesWithoutLines(): iterable
    {
        yield 'only renamed' => ['src/Moved.php', 'src/Old.php'];
        yield 'not in the merge request' => ['src/Else.php', 'src/Else.php'];
    }

    /** GitLab answers 400 to a line of these, whichever numbers it is given: its answer is quoted here. */
    #[DataProvider('filesWithoutLines')]
    public function testWhereGitLabHasNoLinesTheCommentIsOnTheFileAndSaysTheLine(string $path, string $old): void
    {
        $refusal = '{"message":"400 Bad request - Note {:line_code=>[\\"can\'t be blank\\", \\"must be a valid line code\\"]}"}';
        $source = $this->source();
        $review = $this->loaded($source);
        $calls = 3;
        foreach ([
            'Why?' => '`L9` Why?',
            "```php\nfoo();\n```" => "`L9`\n\n```php\nfoo();\n```",
            '/assign @bob' => "`L9`\n\n/assign @bob",
            '1. One' => "`L9`\n\n1. One",
            'Été' => '`L9` Été',
        ] as $body => $said) {
            $this->forge->answerJson(self::VERSIONS)->answerJson(self::FILES)->answer($refusal, code: 1)->answerJson([]);
            $onFile = null;
            $this->assertNull($this->write(static function (\Closure $done) use ($source, $review, $path, $body, &$onFile): void {
                $source->comment($review, new Anchor($path, 9), $body, static function (?string $error, bool $wholeFile = false) use ($done, &$onFile): void {
                    $onFile = $wholeFile;
                    $done($error);
                });
            }));
            $this->assertTrue($onFile, 'and says that is where it went');

            $this->assertSame('text', $this->forge->body($calls + 2)['position']['position_type'] ?? null, 'the line is asked for first');
            $sent = $this->forge->body($calls + 3);
            $this->assertSame($said, $sent['body'] ?? null);
            $this->assertSame(
                ['position_type' => 'file', 'base_sha' => $review->baseSha, 'start_sha' => $review->startSha, 'head_sha' => $review->headSha, 'old_path' => $old, 'new_path' => $path],
                $sent['position'] ?? null,
            );
            $calls += 4;
        }

        $this->forge->answerJson(self::VERSIONS)->answerJson(self::FILES)->answer('{"message":"403 Forbidden"}', code: 1);
        $this->assertSame('403 Forbidden', $this->write(static fn (\Closure $done) => $source->comment($review, new Anchor($path, 9), body: 'Why?', onDone: $done)), 'any other refusal is the answer');
    }

    /** Said, not sent elsewhere: with no list the numbers were a guess, and a removed line's would name another. */
    public function testARefusalIsTheAnswerWhereTheFileWouldBeTheWrongPlace(): void
    {
        $refusal = '{"message":"400 Bad request - Note {:line_code=>[]}"}';
        $source = $this->source();
        $review = $this->loaded($source);
        $this->forge
            ->answerJson(self::VERSIONS)
            ->answer('{"error":"timeout"}', code: 1)
            ->answer($refusal, code: 1)
            ->answerJson(self::VERSIONS)
            ->answer('')
            ->answer($refusal, code: 1)
            ->answerJson(self::VERSIONS)
            ->answerJson(self::FILES)
            ->answer($refusal, code: 1)
            ->answerJson(self::VERSIONS)
            ->answerJson(self::FILES)
            ->answer($refusal, code: 1);
        foreach ([
            [new Anchor('src/A.php', 12), ' (/diffs: timeout)'],
            [new Anchor('src/A.php', 12), ' (/diffs: The server left out part of the review)'],
            [new Anchor('src/Moved.php', 40, Side::Old), ''],
            [new Anchor('src/A.php', 12), ''], // it has a diff: the review is what is out of date
        ] as [$anchor, $why]) {
            $error = $this->write(static fn (\Closure $done) => $source->comment($review, $anchor, body: 'Why?', onDone: $done));
            $this->assertSame('400 Bad request - Note {:line_code=>[]}'.$why, $error);
        }
        $this->assertCount(15, $this->forge->calls());
    }

    public function testEveryPageOfDiscussionsIsReadAndOneOnAFileIsAThreadOfIt(): void
    {
        $note = static fn (int $n): array => ['id' => 'd'.$n, 'notes' => [['body' => 'n'.$n, 'created_at' => (string) $n]]];
        $source = $this->source();
        $this->forge
            ->answerJson([['iid' => 7]])
            ->answerFixture('gitlab-merge-request.json')
            ->answerJson(\array_map($note, \range(start: 1, end: 100)))
            ->answerJson([['id' => 'file', 'notes' => [['body' => 'Why move it?', 'position' => ['position_type' => 'file', 'old_path' => 'a.php', 'new_path' => 'b.php', 'head_sha' => 'earlier']]]]]);
        [$review] = $this->load($source);
        $this->assertCount(100, $review->conversation ?? []);
        $anchor = $review?->threads[0]->anchor;
        $this->assertSame(['b.php', 1, Side::New, true], [$anchor?->path, $anchor?->line, $anchor?->side, $anchor?->wholeFile]);
        $this->assertFalse($review?->threads[0]->outdated, 'it has no line to have lost');

        $source = $this->source();
        $this->forge
            ->answerJson([['iid' => 7]])
            ->answerFixture('gitlab-merge-request.json')
            ->answerJson(\array_map($note, \range(start: 1, end: 100)))
            ->answer('{"error":"timeout"}', code: 1);
        $this->assertSame([null, 'timeout'], $this->load($source), 'half of them would pass for all');

        $source = $this->source();
        $this->forge
            ->answerJson([['iid' => 7]])
            ->answerFixture('gitlab-merge-request.json')
            ->answerJson(\array_map($note, \range(start: 1, end: 100)))
            ->answer('');
        $this->assertSame([null, 'The server left out part of the review'], $this->load($source), 'nothing is not an empty page');
    }

    public function testTheFileIsLookedForOnEveryPageAndAServerWithoutTheListIsStillSentTheComment(): void
    {
        $page = \array_map(static fn (int $n): array => ['old_path' => 'f'.$n, 'new_path' => 'f'.$n, 'diff' => ''], \range(start: 1, end: 100));
        $source = $this->source();
        $review = $this->loaded($source);
        $this->forge->answerJson(self::VERSIONS)->answerJson($page)->answerJson(self::FILES)->answerJson([]);
        $this->write(static fn (\Closure $done) => $source->comment($review, new Anchor('src/A.php', 6), body: 'Why?', onDone: $done));
        $this->assertStringEndsWith('page=2', $this->forge->calls()[5]['argv'][3]);
        $this->assertSame('src/Was.php', $this->forge->body(6)['position']['old_path'] ?? null);

        $source = $this->source();
        $review = $this->loaded($source);
        $this->forge->answer('{"error":"404 Not Found"}', code: 1)->answer('{"error":"404 Not Found"}', code: 1)->answerJson([]);
        $this->assertNull($this->write(static fn (\Closure $done) => $source->comment($review, new Anchor('src/A.php', 6), body: 'Why?', onDone: $done)));
        $position = $this->forge->body(5)['position'] ?? [];
        \assert(\is_array($position), description: 'a comment on a line has one');
        $this->assertSame(['old_path' => 'src/A.php', 'new_path' => 'src/A.php', 'new_line' => 6], \array_slice($position, offset: 4));
    }

    /** The commits pushed since move its lines, and the newest diff would number them wrongly. */
    public function testACommentOnAnEarlierVersionIsNumberedByThatVersionsDiff(): void
    {
        $source = $this->source();
        $now = $this->loaded($source);
        $review = new Review($now->kind, $now->id, $now->title, baseSha: 'base', headSha: 'earlier', startSha: 'start');
        $this->forge
            ->answerJson(self::VERSIONS)
            ->answerJson(['id' => 8, 'diffs' => self::FILES])
            ->answerJson([])
            ->answerJson(self::VERSIONS)
            ->answer('{"error":"timeout"}', code: 1)
            ->answer('{"message":"400 line_code"}', code: 1);

        $this->assertNull($this->write(static fn (\Closure $done) => $source->comment($review, new Anchor('src/A.php', 12), body: 'Why?', onDone: $done)));

        $this->assertSame('projects/acme%2Ftools%2Fapp/merge_requests/7/versions/8', $this->forge->calls()[4]['argv'][3]);
        $this->assertSame(
            [
                'position_type' => 'text',
                'base_sha' => 'base',
                'start_sha' => 'start',
                'head_sha' => 'earlier',
                'old_path' => 'src/Was.php',
                'new_path' => 'src/A.php',
                'old_line' => 11,
                'new_line' => 12,
            ],
            $this->forge->body(5)['position'] ?? null,
        );

        $error = $this->write(static fn (\Closure $done) => $source->comment($review, new Anchor('src/A.php', 12), body: 'Why?', onDone: $done));
        $this->assertSame('400 line_code (/diffs: timeout)', $error, 'the numbers were a guess');
    }

    /** Whichever it was that could not be read, the numbers were a guess, and the refusal says so. */
    public function testAVersionThatCannotBeReadIsSaidWithTheRefusal(): void
    {
        $refusal = '{"message":"400 line_code"}';
        $source = $this->source();
        $review = $this->loaded($source);
        $earlier = new Review($review->kind, $review->id, $review->title, baseSha: 'base', headSha: 'earlier', startSha: 'start');
        $gone = new Review($review->kind, $review->id, $review->title, baseSha: 'base', headSha: 'gone', startSha: 'start');
        $this->forge
            ->answer('{"error":"timeout"}', code: 1)
            ->answerJson(self::FILES)
            ->answer($refusal, code: 1)
            ->answerJson(self::VERSIONS)
            ->answerJson(self::FILES)
            ->answer($refusal, code: 1)
            ->answerJson(self::VERSIONS)
            ->answer('')
            ->answer($refusal, code: 1);

        foreach ([
            [$review,  'timeout'],
            [$gone,    'the merge request does not list the version you read'],
            [$earlier, 'The server left out part of the review'],
        ] as [$read, $why]) {
            $error = $this->write(static fn (\Closure $done) => $source->comment($read, new Anchor('src/A.php', 12), body: 'Why?', onDone: $done));
            $this->assertSame('400 line_code (/diffs: '.$why.')', $error);
        }

        // Only renamed, it has no line to be wrong about.
        $this->forge->answer('{"error":"timeout"}', code: 1)->answerJson(self::FILES)->answer($refusal, code: 1)->answerJson([]);
        $this->assertNull($this->write(static fn (\Closure $done) => $source->comment($review, new Anchor('src/Moved.php', 9), body: 'Why?', onDone: $done)));
        $calls = $this->forge->calls();
        $this->assertStringContainsString('`L9` Why?', $calls[\count($calls) - 1]['stdin']);
    }

    public function testAMergeRequestAskedForByNumberIsReadWithoutLookingItUp(): void
    {
        $this->forge = new FakeForge();
        $source = new GitLabSource(new RepoFacts('', RemoteUrl::parse('git@gitlab.com:acme/app.git'), 'upstream'), $this->forge->transport('gitlab.com'), number: 7);
        $this->forge->answerFixture('gitlab-merge-request.json')->answerFixture('gitlab-discussions.json');

        [$review] = $this->load($source);

        $this->assertSame(['MR !7', 'upstream'], [$review?->label(), $review?->remote]);
        $this->assertSame(
            ['projects/acme%2Fapp/merge_requests/7', 'projects/acme%2Fapp/merge_requests/7/discussions?per_page=100&page=1'],
            \array_map(static fn (array $c): string => $c['argv'][3], $this->forge->calls()),
        );
    }
}
