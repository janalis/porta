<?php

declare(strict_types=1);

namespace Porta\Tests\Unit\Filesystem;

use PHPUnit\Framework\TestCase;
use Porta\Editor\BufferManager;
use Porta\Tests\Support\FakeRemoteTransport;
use Porta\Tests\Support\PumpsLoop;
use Porta\Tests\Support\StatusReads;
use Porta\Tests\Support\TempProject;
use Porta\Widget\StatusBarWidget;
use Symfony\Component\Filesystem\Filesystem;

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

    private function walks(): int
    {
        return \count(\array_keys($this->transport->calls, 'walk ', strict: true));
    }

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
        foreach (\range(1, end: 3) as $round) {
            $files->poll();
        }
        $this->assertContains('list made', $this->transport->calls, 'made, it is in the rotation');
    }

    public function testAFolderWithAChangeOnItsWayLeavesItsSlotOfThePollToTheNext(): void
    {
        $files = $this->transport->filesystem($this->cache->dir);
        $files->listed($this->cache->dir);
        $files->listed($this->cache->path('docs'));
        $this->transport->hold = true;
        $files->mkdir($this->cache->path('a-made')); // listed, first in turn after the root — its make on its way
        $this->transport->calls = [];

        $files->poll();

        $this->assertSame(['list ', 'list docs'], \array_values(\array_filter($this->transport->calls, static fn (string $call): bool => \str_starts_with($call, 'list '))), 'two a poll still');
        $this->transport->release();
    }

    public function testAnOpenFoldersRefusalHoldsItBackWhileTheLinkSaysWhichItWas(): void
    {
        $buffers = new BufferManager();
        $files = $this->transport->filesystem($this->cache->dir, buffers: $buffers);
        $files->listed($this->cache->dir);
        $buffers->open($this->cache->path('docs/a.md'), content: '');
        $this->transport->hold = true;
        $this->transport->fail['docs'] = 'permission denied';
        $files->listed($this->cache->path('docs'));
        \array_shift($this->transport->held)(); // refused: the root is listed to say whether the link is lost
        $this->transport->calls = [];

        $files->poll();

        $this->assertNotContains('list docs', $this->transport->calls, 'not asked again before it is said which');
        $this->transport->release();
    }

    public function testAFolderGoneBeforeItsRefusalIsSaidIsNotHeldBackOnceBack(): void
    {
        $files = $this->transport->filesystem($this->cache->dir);
        $files->listed($this->cache->dir);
        $this->transport->hold = true;
        $this->transport->fail['docs'] = 'permission denied';
        $files->listed($this->cache->path('docs'));
        \array_shift($this->transport->held)(); // refused: the root is listed to say whether the link is lost
        new Filesystem()->remove($this->cache->path('docs')); // gone from here meanwhile
        $this->transport->release(); // refused, said
        $this->transport->hold = false;
        new Filesystem()->mkdir($this->cache->path('docs')); // back
        $this->transport->calls = [];

        $files->listed($this->cache->path('docs'));

        $this->assertContains('list docs', $this->transport->calls, 'not held back: what was refused went');
    }

    public function testAFolderGoneAfterItsRefusalWasSaidIsNotHeldBackOnceBack(): void
    {
        $files = $this->transport->filesystem($this->cache->dir);
        $files->listed($this->cache->dir);
        $this->transport->fail['docs'] = 'permission denied';
        $files->listed($this->cache->path('docs')); // refused, said
        new Filesystem()->remove($this->cache->path('docs')); // gone from here, outside Porta
        $files->poll();
        new Filesystem()->mkdir($this->cache->path('docs')); // back
        $this->transport->calls = [];

        $files->listed($this->cache->path('docs'));

        $this->assertContains('list docs', $this->transport->calls, 'let go when it went');
    }

    public function testWhatIsInAFolderMovedHereIsNotListedBeforeTheServerMovedIt(): void
    {
        $files = $this->transport->filesystem($this->cache->dir);
        $files->listed($this->cache->dir);
        $files->listed($this->cache->path('dst'));
        $files->listed($this->cache->path('dst/sub'));
        $this->transport->hold = true;
        $files->rename($this->cache->path('dst'), $this->cache->path('moved')); // its move waits behind the link

        foreach (\range(1, end: 4) as $round) {
            $files->poll(); // every folder in turn
            while (\count($this->transport->held) > 1) {
                \array_pop($this->transport->held)(); // the listings answered, the move still held
            }
        }

        $this->assertNotContains('list moved/sub', $this->transport->calls, 'not there yet: the server would say nothing is');
        $this->transport->release();
        $this->assertDirectoryExists($this->server->path('moved/sub'), 'moved there');
        foreach (\range(1, end: 4) as $round) {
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

    public function testAWalkReadBeforeAMoveThatLandsFirstIsAskedAgainForWhereItMoved(): void
    {
        $this->transport->walks = true;
        $this->server->write('composer.json', content: '{}');
        $files = $this->transport->filesystem($this->cache->dir);
        $files->listed($this->cache->dir);
        $this->transport->hold = true;
        $files->rename($this->cache->path('dst'), $this->cache->path('moved')); // its move waits behind the link
        $files->poll(); // the walk's prelude: composer.json
        $this->transport->actNow = true; // the walk read as it is asked: dst whole
        \array_pop($this->transport->held)();
        $this->transport->actNow = false;
        $walk = \array_pop($this->transport->held);
        \array_shift($this->transport->held)(); // the move answered first

        $walk();
        $this->turn();

        $this->assertFileDoesNotExist($this->cache->path('dst'), 'read before the move: nothing of it made again');
        $this->transport->release();
        $this->transport->hold = true;
        $files->dumpFile($this->cache->path('NEW.md'), content: 'on its way');
        $files->poll();
        $this->assertSame([2], \array_keys($this->transport->calls, 'fetch composer.json', strict: true), 'a change of ours queued: not asked again yet');
        $this->transport->release();
        foreach (\range(1, end: 3) as $round) {
            $files->poll(); // nothing of ours queued: the walk asked again, after what the save asked for
        }
        $this->turn();
        $this->assertFileExists($this->cache->path('moved/sub/s.md'), 'what it left, landed where it is now');
        $this->assertSame(2, $this->walks(), 'asked again once, not every poll');
    }

    public function testAFolderAskedForUnderAMoveIsNotListedOnceItWent(): void
    {
        $status = new StatusBarWidget();
        $files = $this->transport->filesystem($this->cache->dir, $status);
        $files->listed($this->cache->dir);
        $this->transport->hold = true;
        $files->rename($this->cache->path('dst'), $this->cache->path('moved')); // its move waits behind the link
        $files->listed($this->cache->path('dst/sub')); // a tree not yet told: asked for, under the move

        $this->transport->release();
        foreach (\range(1, end: 4) as $round) {
            $files->poll();
        }

        $this->assertNotContains('list dst/sub', $this->transport->calls, 'moved away: the server has nothing there');
        $this->assertStringNotContainsString('Cannot read', $this->flashText($status));
    }

    public function testANameKnownWithAnUploadOnItsWayStaysKnown(): void
    {
        $files = $this->transport->filesystem($this->cache->dir);
        $files->listed($this->cache->dir);
        $files->available($this->cache->path('README.md'), static fn (): null => null);
        $this->transport->hold = true;
        $files->dumpFile($this->cache->path('README.md'), content: 'mine, on its way');
        \unlink($this->cache->path('README.md')); // a shell's, outside Porta
        \unlink($this->server->path('README.md'));
        $this->transport->actNow = true;
        $files->poll(); // the root, read before the upload
        $this->transport->actNow = false;
        \array_pop($this->transport->held)(); // the listing answers first

        $index = (string) \file_get_contents($this->cache->path('.porta/remote-index.json'));
        $this->assertStringContainsString('"README.md"', $index, 'known still: its upload, on its way, is checked against what was known');
    }

    public function testAWalkOlderThanAListingLandsNothingUnderWhatTheListingFoundGone(): void
    {
        $this->transport->walks = true;
        $this->server->write('composer.json', content: '{}');
        $this->server->write('dst/sub/y/z.md', content: 'deep');
        $files = $this->transport->filesystem($this->cache->dir);
        $files->listed($this->cache->dir);
        $this->transport->hold = true;
        $this->transport->actNow = true; // each answer read as it is asked
        $files->poll(); // the walk's prelude: composer.json
        \array_shift($this->transport->held)(); // the walk asked, read now: dst/sub whole
        new Filesystem()->remove($this->server->path('dst/sub'));
        $files->listed($this->cache->path('dst')); // asked after the walk: dst/sub gone

        $walk = \array_shift($this->transport->held);
        $this->transport->release(); // the listing lands first
        $walk();
        $this->turn();

        $this->assertDirectoryDoesNotExist($this->cache->path('dst/sub'), 'never here, gone there: not made again');
    }

    public function testAFileSavedAsTheWalkIsAskedAsksNoSecondWalk(): void
    {
        $this->transport->walks = true;
        $this->server->write('composer.json', content: '{}');
        $files = $this->transport->filesystem($this->cache->dir);
        $files->listed($this->cache->dir);
        $files->available($this->cache->path('README.md'), static fn (): null => null);
        $this->transport->hold = true;
        $files->dumpFile($this->cache->path('README.md'), content: 'saved'); // on its way
        $files->poll(); // the walk's prelude
        \array_pop($this->transport->held)(); // the walk asked, the save still on its way
        $walk = \array_pop($this->transport->held);
        $walk();
        $this->turn();

        $this->transport->release();
        foreach (\range(1, end: 4) as $round) {
            $files->poll();
        }

        $this->assertSame(1, $this->walks());
        $this->assertSame('saved', \file_get_contents($this->server->path('README.md')));
    }

    public function testAFolderWhoseMakeWasRefusedIsNotListed(): void
    {
        $status = new StatusBarWidget();
        $files = $this->transport->filesystem($this->cache->dir, $status);
        $files->listed($this->cache->dir);
        $this->transport->fail['made'] = 'Permission denied';
        $files->mkdir($this->cache->path('made')); // refused: kept here

        foreach (\range(1, end: 40) as $round) {
            $files->poll();
        }

        // Once, in case the make was refused because someone's folder is there: its listing refused too, not asked again.
        $this->assertSame(1, \array_count_values($this->transport->calls)['list made'] ?? 0, 'not there: the server would say nothing is');
        $this->assertSame(1, $files->pending(), 'kept here, unsent');
        $this->assertStringContainsString('Permission denied', $this->flashText($status));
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
