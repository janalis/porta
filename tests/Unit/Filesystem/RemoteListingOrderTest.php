<?php

declare(strict_types=1);

namespace Porta\Tests\Unit\Filesystem;

use PHPUnit\Framework\TestCase;
use Porta\Tests\Support\FakeRemoteTransport;
use Porta\Tests\Support\PumpsLoop;
use Porta\Tests\Support\StatusReads;
use Porta\Tests\Support\TempProject;
use Porta\Widget\StatusBarWidget;

/**
 * What the server says, in the order it is asked: no folder a change of ours
 * is on its way to is listed before the change lands, and a walk older than a
 * listing does not undo what the listing saw.
 */
final class RemoteListingOrderTest extends TestCase
{
    use PumpsLoop;
    use StatusReads;

    /** Held for the test's length: dropped, a TempProject deletes its tree. */
    private TempProject $server;
    private TempProject $cache;
    private FakeRemoteTransport $transport;

    protected function setUp(): void
    {
        $this->server = new TempProject(['README.md' => "# hi\n", 'docs/a.md' => 'a', 'dst/keep.md' => 'keep', 'dst/sub/s.md' => 'sub']);
        $this->cache = new TempProject();
        $this->transport = new FakeRemoteTransport($this->server->dir);
    }

    public function testAFolderMadeHereIsNotListedBeforeTheServerMadeIt(): void
    {
        $status = new StatusBarWidget();
        $files = $this->transport->filesystem($this->cache->dir, $status);
        $files->listed($this->cache->dir);
        $this->transport->hold = true;
        $files->mkdir($this->cache->path('made')); // its make waits behind the link

        $files->poll(); // the root and made: two folders a poll

        $this->assertNotContains('list made', $this->transport->calls, 'not there yet: the server would say nothing is');
        $this->transport->release();
        $this->assertDirectoryExists($this->server->path('made'), 'made there');
        $this->assertStringNotContainsString('Cannot read', $this->flashText($status));
        $this->transport->calls = [];
        foreach (\range(1, 3) as $round) {
            $files->poll();
        }
        $this->assertContains('list made', $this->transport->calls, 'made, it is in the rotation');
    }

    public function testWhatIsInAFolderMovedHereIsNotListedBeforeTheServerMovedIt(): void
    {
        $files = $this->transport->filesystem($this->cache->dir);
        $files->listed($this->cache->dir);
        $files->listed($this->cache->path('dst'));
        $files->listed($this->cache->path('dst/sub'));
        $this->transport->hold = true;
        $files->rename($this->cache->path('dst'), $this->cache->path('moved')); // its move waits behind the link

        foreach (\range(1, 4) as $round) {
            $files->poll(); // every folder in turn
            while (\count($this->transport->held) > 1) {
                \array_pop($this->transport->held)(); // the listings answered, the move still held
            }
        }

        $this->assertNotContains('list moved/sub', $this->transport->calls, 'not there yet: the server would say nothing is');
        $this->transport->release();
        $this->assertDirectoryExists($this->server->path('moved/sub'), 'moved there');
        foreach (\range(1, 4) as $round) {
            $files->poll();
        }
        $this->assertContains('list moved/sub', $this->transport->calls, 'moved, it is in the rotation');
    }

    public function testAFolderAskedForAgainWhereItMovedWaitsForTheMove(): void
    {
        $files = $this->transport->filesystem($this->cache->dir);
        $files->listed($this->cache->dir);
        $files->poll(); // the session's first round
        $this->transport->hold = true;
        $files->listed($this->cache->path('dst'));
        $files->rename($this->cache->path('dst'), $this->cache->path('moved')); // its move waits behind the link
        \array_shift($this->transport->held)(); // the listing of dst: out of date, asked again where it is now

        $files->poll();

        $this->assertNotContains('list moved', $this->transport->calls, 'not there yet: the server would say nothing is');
        $this->transport->release();
        $files->poll();
        $this->assertContains('list moved', $this->transport->calls, 'moved: asked for still');
    }

    public function testAWalkAnsweredBeforeAMoveLandsNothingUnderWhatMoved(): void
    {
        $this->transport->walks = true;
        $this->server->write('composer.json', content: '{}');
        $files = $this->transport->filesystem($this->cache->dir);
        $files->listed($this->cache->dir);
        $this->transport->hold = true;
        $files->rename($this->cache->path('dst'), $this->cache->path('moved')); // its move waits behind the link
        $files->poll(); // the walk's prelude: composer.json
        \array_pop($this->transport->held)();
        $walk = \array_pop($this->transport->held); // the walk, read before the move: dst whole

        $walk();
        $this->turn();

        $this->assertFileDoesNotExist($this->cache->path('dst'), 'moved away here: nothing of it made again');
        $this->transport->release();
        $this->assertDirectoryExists($this->server->path('moved/sub'));
    }

    public function testAFolderTheTreeOpensWaitsForAMoveToIt(): void
    {
        $status = new StatusBarWidget();
        $files = $this->transport->filesystem($this->cache->dir, $status);
        $files->listed($this->cache->dir);
        $files->listed($this->cache->path('dst'));
        $this->transport->hold = true;
        $files->rename($this->cache->path('dst'), $this->cache->path('moved')); // its move waits behind the link

        $this->assertFalse($files->listed($this->cache->path('moved/sub')), 'never listed here: asked for');

        $this->assertNotContains('list moved/sub', $this->transport->calls, 'not there yet: the server would say nothing is');
        $this->transport->release();
        $files->poll();
        $this->assertContains('list moved/sub', $this->transport->calls, 'moved: asked for still');
        $this->assertStringNotContainsString('Cannot read', $this->flashText($status));
    }

    public function testAWalkOlderThanAListingDoesNotUndoWhatTheListingSaw(): void
    {
        $this->transport->walks = true;
        $this->server->write('composer.json', content: '{}');
        $files = $this->transport->filesystem($this->cache->dir);
        $files->listed($this->cache->dir);
        $this->transport->hold = true;
        $this->transport->actNow = true; // each answer read as it is asked
        $files->poll(); // the walk's prelude: composer.json
        \array_shift($this->transport->held)(); // the walk asked, read now: README.md a file
        \unlink($this->server->path('README.md'));
        $this->server->write('README.md/x.php', content: '<?php');
        $files->poll(); // the root listed after the walk was asked: README.md a folder

        $walk = \array_shift($this->transport->held);
        $this->transport->release(); // the listing lands first
        $this->assertDirectoryExists($this->cache->path('README.md'));
        $walk(); // then the walk, older
        $this->turn();

        $this->assertDirectoryExists($this->cache->path('README.md'), 'a folder still, as the newer listing said');
    }
}
