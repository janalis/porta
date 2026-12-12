<?php

declare(strict_types=1);

namespace Porta\Tests\Unit\Filesystem;

use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Porta\Editor\BufferManager;
use Porta\Tests\Support\FakeRemoteTransport;
use Porta\Tests\Support\TempProject;
use Porta\Workbench\NotificationLog;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\Filesystem\Filesystem;

/**
 * A folder the server no longer has, kept here for what the user put in
 * it, is not asked for — refused, it would be said unreadable every half
 * minute — till a listing of its folder names it again.
 */
final class RemoteFolderKeptHereTest extends TestCase
{
    private TempProject $server;
    private TempProject $cache;
    private FakeRemoteTransport $transport;

    protected function setUp(): void
    {
        $this->server = new TempProject(['README.md' => "# hi\n", 'docs/a.md' => 'a', 'dst/keep.md' => 'keep', 'dst/sub/s.md' => 'sub']);
        $this->cache = new TempProject();
        $this->transport = new FakeRemoteTransport($this->server->dir);
    }

    #[TestWith(['the root answers first'])]
    #[TestWith(['dst/sub answers first'])]
    #[TestWith(['a save in it refused'])]
    public function testAFolderGoneThereKeptHereForTheUsersFileIsNotAskedForNorSaidUnreadableAgain(string $how): void
    {
        $log = new NotificationLog(new MockClock(), new EventDispatcher());
        $buffers = new BufferManager();
        $files = $this->transport->filesystem($this->cache->dir, log: $log, buffers: $buffers);
        $files->listed($this->cache->dir);
        $files->listed($this->cache->path('dst'));
        $files->listed($this->cache->path('dst/sub'));
        $files->poll(); // the session's first round
        \file_put_contents($this->cache->path('dst/sub/notes.txt'), data: 'the user\'s');
        $buffers->open($this->cache->path('dst/sub/notes.txt'), content: 'the user\'s'); // in a tab: its folder polled first
        new Filesystem()->remove($this->server->path('dst'));
        $this->transport->calls = [];
        $this->transport->hold = true;
        $files->poll(); // dst/sub, the tab's, and the root
        $this->assertSame(['list dst/sub', 'list '], $this->transport->calls);
        $this->transport->hold = false;
        $first = 'dst/sub answers first' === $how ? \array_shift(...) : \array_pop(...);
        $first($this->transport->held)(); // the root: gone there, kept here — or dst/sub: refused, said once, held back
        \array_pop($this->transport->held)();
        if ('a save in it refused' === $how) {
            $this->transport->fail['dst/sub/notes.txt'] = 'Permission denied';
            $files->dumpFile($this->cache->path('dst/sub/notes.txt'), content: 'saved'); // refused: kept here, unsent
            $this->assertFileDoesNotExist($this->server->path('dst'));
        }
        $said = \count($log->entries());
        $this->transport->calls = [];

        foreach (\range(1, end: 24) as $round) {
            $files->listed($this->cache->path('dst')); // the tree, rebuilt: dst still expanded
            $files->listed($this->cache->path('dst/sub'));
            $files->poll();
        }

        $texts = \array_map(static fn (array $entry): string => $entry['text'], \array_slice($log->entries(), $said));
        $this->assertSame([], \array_values(\array_filter($texts, static fn (string $text): bool => \str_contains($text, 'Cannot read'))));
        $this->assertSame([], \array_values(\array_filter($this->transport->calls, static fn (string $call): bool => \str_starts_with($call, 'list dst'))), 'not asked for');
        $this->assertFileExists($this->cache->path('dst/sub/notes.txt'));
        $this->server->write('dst/sub/back.md', content: 'back');
        foreach (\range(1, end: 4) as $round) {
            $files->listed($this->cache->path('dst'));
            $files->listed($this->cache->path('dst/sub'));
            $files->poll();
        }
        $this->assertFileExists($this->cache->path('dst/sub/back.md'), 'there again: asked for again');
    }

    public function testAFolderGoneThereWhoseRefusalIsSaidAfterIsNotAskedAgain(): void
    {
        new Filesystem()->mkdir($this->server->path('kept/sub')); // nothing of the server's in it here
        $log = new NotificationLog(new MockClock(), new EventDispatcher());
        $buffers = new BufferManager();
        $files = $this->transport->filesystem($this->cache->dir, log: $log, buffers: $buffers);
        $files->listed($this->cache->dir);
        $files->listed($this->cache->path('kept'));
        $files->listed($this->cache->path('kept/sub'));
        $files->poll(); // the session's first round
        \file_put_contents($this->cache->path('kept/sub/notes.txt'), data: 'the user\'s');
        $buffers->open($this->cache->path('kept/sub/notes.txt'), content: 'the user\'s');
        new Filesystem()->remove($this->server->path('kept'));
        $this->transport->calls = [];
        $this->transport->hold = true;
        $files->poll(); // kept/sub, the tab's, and the root
        $this->assertSame(['list kept/sub', 'list '], $this->transport->calls);
        \array_shift($this->transport->held)(); // kept/sub refused: the link asks the root which it was
        \array_shift($this->transport->held)(); // the poll's root: gone there, kept here
        $this->transport->hold = false;
        \array_shift($this->transport->held)(); // the link's root: a refusal, said once
        $said = \count($log->entries());
        $this->transport->calls = [];

        foreach (\range(1, end: 24) as $round) {
            $files->poll();
        }

        $this->assertNotContains('list kept/sub', $this->transport->calls, 'its retry, due, not asked');
        $this->assertCount($said, $log->entries(), 'nor said again');
    }

    public function testAFolderGoneThereKeptHereIsNotAskedForWhereItIsMovedHere(): void
    {
        $this->server->write('a/dst/x.md', content: 'x');
        $files = $this->transport->filesystem($this->cache->dir);
        $files->listed($this->cache->dir);
        $files->listed($this->cache->path('a'));
        $files->listed($this->cache->path('a/dst'));
        \file_put_contents($this->cache->path('a/dst/notes.txt'), data: 'the user\'s');
        new Filesystem()->remove($this->server->path('a/dst'));
        $this->transport->calls = [];
        $round = 0;
        while (!\in_array('list a', $this->transport->calls, strict: true)) {
            $files->poll(); // a listed: dst gone there, kept here
            $this->assertLessThan(500, ++$round, 'never came');
        }
        $files->rename($this->cache->path('a'), $this->cache->path('c'));
        $this->transport->calls = [];

        $files->listed($this->cache->path('c/dst')); // the tree, rebuilt where it is now

        $this->assertNotContains('list c/dst', $this->transport->calls);
    }

    public function testAFolderGoneThereHoldingARefusedSaveIsNotAskedAgainOnceItsRetryIsDue(): void
    {
        $log = new NotificationLog(new MockClock(), new EventDispatcher());
        $buffers = new BufferManager();
        $files = $this->transport->filesystem($this->cache->dir, log: $log, buffers: $buffers);
        $files->listed($this->cache->dir);
        $files->listed($this->cache->path('dst'));
        $files->listed($this->cache->path('dst/sub'));
        $files->poll(); // the session's first round
        $buffers->open($this->cache->path('dst/sub/notes.txt'), content: '');
        $this->transport->fail['dst/sub/notes.txt'] = 'Permission denied';
        $files->dumpFile($this->cache->path('dst/sub/notes.txt'), content: 'the user\'s'); // refused: kept here, unsent
        new Filesystem()->remove($this->server->path('dst/sub'));
        $this->transport->calls = [];
        $round = 0;
        while (!\in_array('list dst', $this->transport->calls, strict: true)) {
            $files->poll(); // dst/sub, the tab's, first: refused, held back — then dst: gone there, kept here
            $this->assertLessThan(500, ++$round, 'never came');
        }
        $said = \count($log->entries());
        $this->transport->calls = [];

        foreach (\range(1, end: 24) as $round) {
            $files->poll();
        }

        $this->assertNotContains('list dst/sub', $this->transport->calls, 'its retry, due, not asked');
        $this->assertCount($said, $log->entries(), 'nor said again');
    }

    public function testAFolderGoneThereMadeAgainHereIsAskedFor(): void
    {
        $files = $this->transport->filesystem($this->cache->dir);
        $files->listed($this->cache->dir);
        $files->listed($this->cache->path('dst'));
        $files->listed($this->cache->path('dst/sub'));
        \file_put_contents($this->cache->path('dst/sub/notes.txt'), data: 'the user\'s');
        new Filesystem()->remove($this->server->path('dst'));
        $this->transport->calls = [];
        $round = 0;
        while (!\in_array('list ', $this->transport->calls, strict: true)) {
            $files->poll(); // the root: dst gone there, kept here
            $this->assertLessThan(500, ++$round, 'never came');
        }
        $files->remove($this->cache->path('dst'));
        $files->mkdir($this->cache->path('dst')); // made again, there too
        $this->transport->calls = [];

        $files->poll();

        $this->assertContains('list dst', $this->transport->calls, 'asked for as soon as it is made');
    }
}
