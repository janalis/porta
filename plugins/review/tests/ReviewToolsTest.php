<?php

declare(strict_types=1);

namespace Porta\ReviewPlugin\Tests;

use PHPUnit\Framework\TestCase;
use Porta\GitPlugin\Process\GitProcessRunner;
use Porta\Plugin\Api\PluginApi;
use Porta\Plugin\Runtime\PluginManager;
use Porta\Plugin\Runtime\PluginSettings;
use Porta\ReviewPlugin\Editor\EditorDisplay;
use Porta\ReviewPlugin\Editor\EditorPublisher;
use Porta\ReviewPlugin\Model\Anchor;
use Porta\ReviewPlugin\Model\Comment;
use Porta\ReviewPlugin\Model\Review;
use Porta\ReviewPlugin\Model\SourceKind;
use Porta\ReviewPlugin\Model\Thread;
use Porta\ReviewPlugin\ReviewTools;
use Porta\ReviewPlugin\Source\ReviewSource;
use Porta\ReviewPlugin\Source\ReviewStore;
use Porta\ReviewPlugin\Tests\Support\StubSource;
use Porta\Tests\Support\CallsTools;
use Porta\Tests\Support\GitBinary;
use Porta\Tests\Support\PumpsLoop;
use Porta\Tests\Support\TempProject;
use Porta\Tests\Support\TestPluginRuntime;
use Porta\Widget\CodeEditorWidget;
use Porta\Widget\StatusBarWidget;
use Revolt\EventLoop;
use Symfony\Component\EventDispatcher\EventDispatcher;

/** `review_threads`, `review_reply` and `review_comment`, over a stub source. */
final class ReviewToolsTest extends TestCase
{
    use CallsTools;
    use GitBinary;
    use PumpsLoop;

    private StubSource $source;

    private ReviewStore $store;

    private PluginApi $api;

    #[\Override]
    protected function setUp(): void
    {
        $this->source = new StubSource();
        $source = $this->source;
        $this->store = new ReviewStore(static fn (\Closure $onDone) => $onDone($source));
        $this->api = self::apiOf('/p');
        self::tools($this->api, $this->store)->register();
    }

    /** @param array<string, string> $open the files open in the editor, each with its text */
    private static function apiOf(string $root, array $open = []): PluginApi
    {
        $settings = new PluginSettings($root, []);
        $manager = new PluginManager(new EventDispatcher(), $settings);
        $runtime = TestPluginRuntime::create(new CodeEditorWidget(), new StatusBarWidget());
        foreach ($open as $path => $text) {
            $runtime->buffers->open($path, $text);
        }
        $manager->wireRuntime($runtime);

        return $manager->api('review', rootDir: $root, settings: $settings);
    }

    private static function tools(PluginApi $api, ReviewStore $store, float $loadTimeout = 30.0): ReviewTools
    {
        $publisher = new EditorPublisher($api, $store, new GitProcessRunner($api->projectRoot()), static fn (): EditorDisplay => EditorDisplay::Off, static fn (): bool => false);

        return new ReviewTools($api, $store, $publisher, $loadTimeout);
    }

    private function load(?Review $review, ?string $error = null): void
    {
        $this->store->refresh();
        $this->source->answer($review, $error);
    }

    private static function review(): Review
    {
        return new Review(
            SourceKind::GitHub,
            '42',
            'Cart totals',
            [
                // Resolved FIRST: leaving it out must not end the list.
                new Thread('closed', new Anchor('src/Cart.php', 20), [new Comment('alice', 'Typo.')], resolved: true, outdated: true),
                new Thread('open', new Anchor('src/Cart.php', 9), [new Comment('alice', 'Use array_sum.', '2026-09-28T10:00:00Z'), new Comment('bob', 'Done.')]),
            ],
            [new Comment('carol', 'Overall fine.')],
            url: 'https://example.test/pull/42',
        );
    }

    /** @param array<string, mixed> $arguments */
    private function refused(string $tool, array $arguments, string $says): void
    {
        try {
            $this->callTool($this->api, $tool, $arguments);
            $this->fail($tool.' should have refused');
        } catch (\RuntimeException|\InvalidArgumentException $e) {
            $this->assertSame($says, $e->getMessage());
        }
    }

    public function testAReviewThatCouldNotBeReadAgainIsNotPassedOffAsFresh(): void
    {
        $this->load(self::review());
        $this->store->refresh();
        $this->source->answer(null, error: 'The network is down');

        $this->assertInstanceOf(Review::class, $this->store->review, 'the screen keeps it');
        $this->refused('threads', [], says: 'The network is down');
    }

    public function testAThreadOnTheWholeFileHasNoLine(): void
    {
        $this->load(new Review(SourceKind::GitHub, '1', 't', [new Thread('f', new Anchor('a.php', 1, wholeFile: true), [new Comment('a', 'Split it?', '')])], []));

        $threads = $this->callTool($this->api, id: 'threads')['threads'];
        $this->assertSame(['a.php', null], [$threads[0]['path'], $threads[0]['line']], 'not a remark about line 1');
    }

    public function testThreadsLeaveTheResolvedOutUnlessAsked(): void
    {
        $this->load(self::review());

        $this->assertSame(
            [
                'review' => self::review()->label(),
                'title' => 'Cart totals',
                'url' => 'https://example.test/pull/42',
                'threads' => [[
                    'id' => 'open',
                    'path' => 'src/Cart.php',
                    'line' => 9,
                    'resolved' => false,
                    'outdated' => false,
                    'comments' => [
                        ['author' => 'alice', 'body' => 'Use array_sum.', 'createdAt' => '2026-09-28T10:00:00Z'],
                        ['author' => 'bob', 'body' => 'Done.', 'createdAt' => ''],
                    ],
                ]],
                'conversation' => [['author' => 'carol', 'body' => 'Overall fine.', 'createdAt' => '']],
            ],
            $this->callTool($this->api, id: 'threads'),
        );

        $all = $this->callTool($this->api, id: 'threads', arguments: ['includeResolved' => true]);
        $this->assertIsArray($all);
        $this->assertSame(['closed', 'open'], \array_column($all['threads'], 'id'));
        $this->assertTrue($all['threads'][0]['outdated']);
    }

    public function testWithoutAReviewItSaysWhy(): void
    {
        $this->load(null, error: 'gh is not signed in');
        $this->refused('threads', [], says: 'gh is not signed in');

        $empty = new ReviewStore(static fn (\Closure $onDone) => $onDone(null));
        $empty->refresh();
        $settings = new PluginSettings('/p', []);
        $this->api = new PluginManager(new EventDispatcher(), $settings)->api('review', rootDir: '/p', settings: $settings);
        self::tools($this->api, $empty)->register();
        $this->refused('threads', [], says: 'This branch has no review');
        $this->refused('comment', ['path' => 'a', 'line' => 1, 'body' => 'x'], says: 'This branch has no review');
    }

    public function testACallDuringALoadWaitsForItToSettle(): void
    {
        $this->store->refresh();
        $source = $this->source;
        EventLoop::delay(0.02, static fn () => $source->answer(self::review()));

        $threads = $this->callTool($this->api, id: 'threads');

        $this->assertIsArray($threads);
        $this->assertSame('Cart totals', $threads['title'], 'it waited for the load instead of refusing');
    }

    public function testAReadRightAfterAWriteSeesTheReloadedReview(): void
    {
        $this->load(self::review());
        $this->callTool($this->api, id: 'reply', arguments: ['thread' => 'open', 'body' => 'Done']);
        $this->assertTrue($this->store->loading, 'the write reloads');
        $source = $this->source;
        $renamed = new Review(SourceKind::GitHub, '42', 'Renamed', self::review()->threads);
        EventLoop::delay(0.02, static fn () => $source->answer($renamed));

        $threads = $this->callTool($this->api, id: 'threads');

        $this->assertIsArray($threads);
        $this->assertSame('Renamed', $threads['title']);
    }

    public function testALoadThatNeverSettlesIsGivenUpOn(): void
    {
        $this->store->refresh(); // and never answered
        $settings = new PluginSettings('/p', []);
        $api = new PluginManager(new EventDispatcher(), $settings)->api('review', rootDir: '/p', settings: $settings);
        self::tools($api, $this->store, loadTimeout: 0.05)->register();

        try {
            $this->callTool($api, id: 'threads');
            $this->fail('a load that never settles must not hang the caller');
        } catch (\RuntimeException $e) {
            $this->assertSame('The review is still loading after 0.05s — ask again later', $e->getMessage());
        }
    }

    public function testResolveAndReopenGoToTheSource(): void
    {
        $this->load(self::review());

        $this->assertSame('Resolved open', $this->callTool($this->api, id: 'resolve', arguments: ['thread' => 'open']));
        $this->source->answer(self::review());
        $this->assertSame('Reopened closed', $this->callTool($this->api, id: 'resolve', arguments: ['thread' => 'closed', 'resolved' => false]));
        $this->source->answer(self::review());
        $this->assertSame(['resolve open', 'reopen closed'], $this->source->writes);

        $this->assertSame('closed is already resolved', $this->callTool($this->api, id: 'resolve', arguments: ['thread' => 'closed', 'resolved' => true]));
        $this->assertSame('open is already open', $this->callTool($this->api, id: 'resolve', arguments: ['thread' => 'open', 'resolved' => false]));
        $this->assertCount(2, $this->source->writes, 'nothing to change, nothing written');
        $this->refused('resolve', ['thread' => 'nope'], says: 'No thread "nope" in this review');
    }

    public function testAReplyGoesToTheSourceAndItsComplaintComesBack(): void
    {
        $this->load(self::review());

        $this->assertSame('Replied to open', $this->callTool($this->api, id: 'reply', arguments: ['thread' => 'open', 'body' => 'Fixed in abc123']));
        $this->assertSame(['reply open: Fixed in abc123'], $this->source->writes);
        $this->assertTrue($this->store->loading, 'a write reloads, as the view\'s does');

        $this->source->answer(self::review());
        $this->source->writeError = 'Resource not accessible';
        $this->refused('reply', ['thread' => 'open', 'body' => 'x'], says: 'Resource not accessible');
        $this->refused('reply', ['thread' => 'nope', 'body' => 'x'], says: 'No thread "nope" in this review');
        $this->refused('reply', ['thread' => 'open', 'body' => ' '], says: 'body is required');
        $this->refused('reply', ['body' => 'x'], says: 'thread is required');
    }

    public function testACommentStartsAThreadOnALine(): void
    {
        $this->load(self::review());

        $this->assertSame('Commented on src/Cart.php:3', $this->callTool($this->api, id: 'comment', arguments: ['path' => 'src/Cart.php', 'line' => 3, 'body' => 'Why?']));
        $this->assertSame(['comment src/Cart.php:3: Why?'], $this->source->writes);

        $this->source->answer(self::review());
        $this->source->onFile = true;
        $this->assertSame(
            'Commented on the whole of src/Cart.php, naming line 3: '.self::review()->label().' takes no comment on that line',
            $this->callTool($this->api, id: 'comment', arguments: ['path' => 'src/Cart.php', 'line' => 3, 'body' => 'Why?']),
        );

        $this->refused('comment', ['path' => 'src/Cart.php', 'line' => 0, 'body' => 'x'], says: 'line is a positive integer');
        $this->refused('comment', ['path' => 'src/Cart.php', 'line' => '3', 'body' => 'x'], says: 'line is a positive integer');
    }

    /** The agent names the line it reads; the forge takes the reviewed commit's. */
    public function testACommentIsOnTheReviewedCommitsLine(): void
    {
        $this->skipWithoutGit();
        $project = new TempProject(['a.php' => "one\ntwo\nthree\n"]);
        $project->initGit();
        $project->commitAll('reviewed');
        $head = $project->git('rev-parse', 'HEAD');
        $project->write('a.php', content: "new\none\nTWO\nthree\n");
        $this->api = self::apiOf($project->dir);
        self::tools($this->api, $this->store)->register();
        $review = new Review(SourceKind::GitHub, '42', 'Cart totals', [], headSha: \trim($head));
        $this->load($review);

        $said = $this->callTool($this->api, id: 'comment', arguments: ['path' => 'a.php', 'line' => 4, 'body' => 'Why?']);

        $this->assertSame(['comment a.php:3: Why?'], $this->source->writes);
        $this->assertSame('Commented on a.php:4 (line 3 of '.$review->label().')', $said);
        $this->source->answer($review);
        $this->refused('comment', ['path' => 'a.php', 'line' => 3, 'body' => 'x'], says: 'You have changed this line since '.$review->label().', which has no line to comment on');

        \unlink($project->path('a.php'));
        $this->callTool($this->api, id: 'comment', arguments: ['path' => 'a.php', 'line' => 2, 'body' => 'Gone here']);
        $this->assertSame('comment a.php:2: Gone here', $this->source->writes[1] ?? null, 'not on disk: the line is the commit\'s already');
        $this->source->answer($review);

        $this->api = self::apiOf($project->dir, [$project->path('a.php') => "typed\none\n"]);
        self::tools($this->api, $this->store)->register();
        $this->refused('comment', ['path' => 'a.php', 'line' => 2, 'body' => 'x'], says: 'Save the file first: its lines are matched to those of '.$review->label());
    }

    /** What git's index and settings say about the file is not what it says. */
    public function testALineIsMatchedToTheCommitsOwnFile(): void
    {
        $this->skipWithoutGit();
        $project = new TempProject(['a.php' => "one\ntwo\nthree\nfour\nfive\n"]);
        $project->initGit();
        $project->commitAll('reviewed');
        $head = \trim($project->git('rev-parse', 'HEAD'));
        $project->git('config', 'diff.interHunkContext', '3');
        $project->write('a.php', content: "one\nTWO\nthree\nFOUR\nfive\n");
        $project->write('new.php', content: "one\n");
        $this->api = self::apiOf($project->dir);
        self::tools($this->api, $this->store)->register();
        $review = new Review(SourceKind::GitHub, '42', 'Cart totals', [], headSha: $head);
        $this->load($review);

        $this->callTool($this->api, id: 'comment', arguments: ['path' => 'a.php', 'line' => 3, 'body' => 'Between']);
        $this->source->answer($review);
        $project->git('rm', '--cached', 'a.php');
        $this->callTool($this->api, id: 'comment', arguments: ['path' => 'a.php', 'line' => 5, 'body' => 'Untracked']);
        $this->source->answer($review);
        $this->assertSame(['comment a.php:3: Between', 'comment a.php:5: Untracked'], $this->source->writes);

        $this->refused('comment', ['path' => 'new.php', 'line' => 1, 'body' => 'x'], says: 'You have changed this line since '.$review->label().', which has no line to comment on');
        $this->store->refresh();
        $this->source->answer($elsewhere = new Review(SourceKind::GitHub, '42', 'Cart totals', [], headSha: \str_repeat('1', times: 40)));
        $this->refused('comment', ['path' => 'a.php', 'line' => 1, 'body' => 'x'], says: 'The commits of '.$elsewhere->label().' are not here yet: open the review first');
    }

    /** The line was matched to one commit: a push that arrives meanwhile has its own. */
    public function testACommentIsNotSentToAReviewThatChangedMeanwhile(): void
    {
        $this->skipWithoutGit();
        $project = new TempProject(['a.php' => "one\n"]);
        $project->initGit();
        $project->commitAll('reviewed');
        $this->api = self::apiOf($project->dir);
        self::tools($this->api, $this->store)->register();
        $this->load(new Review(SourceKind::GitHub, '42', 'Cart totals', [], headSha: \trim($project->git('rev-parse', 'HEAD'))));
        EventLoop::queue(function (): void {
            $this->load(new Review(SourceKind::GitHub, '42', 'Cart totals', [], headSha: \str_repeat('1', times: 40)));
        });

        $this->refused('comment', ['path' => 'a.php', 'line' => 1, 'body' => 'x'], says: 'The review changed meanwhile — read the file and comment again');
        $this->assertSame([], $this->source->writes);
    }

    public function testAWriteThatAnswersLaterIsWaitedFor(): void
    {
        $slow = new class implements ReviewSource {
            /** @var list<\Closure(?string): void> */
            public array $waiting = [];

            public function key(): string
            {
                return 'slow';
            }

            public function load(\Closure $onDone): void
            {
                $onDone(new Review(SourceKind::Local, 'l', 'Local', [new Thread('open', new Anchor('a.php', 1), [new Comment('a', 'x')])]), error: null);
            }

            public function reply(Review $review, Thread $thread, string $body, \Closure $onDone): void
            {
                $this->waiting[] = $onDone;
            }

            public function setResolved(Review $review, Thread $thread, bool $resolved, \Closure $onDone): void {}

            public function comment(Review $review, Anchor $anchor, string $body, \Closure $onDone): void {}

            public function converse(Review $review, string $body, \Closure $onDone): void {}
        };
        $store = new ReviewStore(static fn (\Closure $onDone) => $onDone($slow));
        $store->refresh();
        $settings = new PluginSettings('/p', []);
        $api = new PluginManager(new EventDispatcher(), $settings)->api('review', rootDir: '/p', settings: $settings);
        self::tools($api, $store)->register();
        EventLoop::delay(0.02, static function () use ($slow): void {
            $slow->waiting[0](null);
        });

        $this->assertSame('Replied to open', $this->callTool($api, id: 'reply', arguments: ['thread' => 'open', 'body' => 'x']));
    }
}
