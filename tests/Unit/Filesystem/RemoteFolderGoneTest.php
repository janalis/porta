<?php

declare(strict_types=1);

namespace Porta\Tests\Unit\Filesystem;

use PHPUnit\Framework\TestCase;
use Porta\Filesystem\RemoteIndex;
use Porta\Tests\Support\FailingDisk;
use Porta\Tests\Support\FakeRemoteTransport;
use Porta\Tests\Support\PumpsLoop;
use Porta\Tests\Support\StatusReads;
use Porta\Tests\Support\TempProject;
use Porta\Widget\StatusBarWidget;
use Symfony\Component\Filesystem\Filesystem;

/**
 * A folder the server removed, or made a file, goes here as far as it was
 * the server's: what was made here outside Porta stays, with the folders
 * that hold it, until it is gone too.
 */
final class RemoteFolderGoneTest extends TestCase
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

    public function testAFolderGoneTakesAwayWhatWasTheServersAndKeepsWhatWasMadeOutsidePorta(): void
    {
        $disk = new FailingDisk();
        $files = $this->transport->filesystem($this->cache->dir, disk: $disk);
        $files->listed($this->cache->dir);
        $files->listed($this->cache->path('docs'));
        $files->listed($this->cache->path('dst'));
        $files->listed($this->cache->path('dst/sub'));
        $files->poll(); // the session's first round
        \file_put_contents($this->cache->path('dst/sub/notes.txt'), 'an agent\'s'); // deep in folders it knows: never indexed
        \symlink('..', $this->cache->path('dst/up')); // a shell's: a name, never followed
        \unlink($this->cache->path('docs/a.md'));
        \symlink('nowhere', $this->cache->path('docs/link')); // a shell's, dangling
        \unlink($this->server->path('docs/a.md'));
        \rmdir($this->server->path('docs'));
        $this->server->write('docs', content: 'a file now');
        new Filesystem()->remove($this->server->path('dst'));
        $disk->failRemove = ['dst/keep.md']; // halfway

        foreach (\range(1, 4) as $round) {
            $files->poll(); // the root among the rest, in turn
        }

        $this->assertSame('an agent\'s', \file_get_contents($this->cache->path('dst/sub/notes.txt')), 'a folder gone there');
        $this->assertTrue(\is_link($this->cache->path('dst/up')));
        $this->assertTrue(\is_link($this->cache->path('docs/link')), 'a folder made a file there');
        $this->assertFileExists($this->cache->path('dst/keep.md'), 'could not be removed: still known');
        $disk->failRemove = [];
        foreach (\range(1, 4) as $round) {
            $files->poll();
        }
        $this->assertFileDoesNotExist($this->cache->path('dst/keep.md'), 'removed by a later listing');
        $this->assertFileDoesNotExist($this->cache->path('dst/sub/s.md'), 'the server\'s: gone with its folder');
        $this->assertSame('an agent\'s', \file_get_contents($this->cache->path('dst/sub/notes.txt')), 'and the user\'s kept');
        $this->assertSame(['docs', 'dst', 'dst/sub'], $this->known(['docs', 'dst']), 'kept: known still; the server\'s files, and docs/a.md gone unseen: forgotten');
        \unlink($this->cache->path('dst/sub/notes.txt')); // the user clears it
        \unlink($this->cache->path('dst/up'));
        \unlink($this->cache->path('docs/link'));
        foreach (\range(1, 4) as $round) {
            $files->poll();
        }
        $this->assertDirectoryDoesNotExist($this->cache->path('dst'), 'known still: taken away once the user\'s is gone');
        $this->assertTrue(\is_file($this->cache->path('docs')), 'the server\'s file, landed');
        $this->assertSame(['docs'], $this->known(['docs', 'dst']), 'the folder made the server\'s file');
    }

    private function index(): RemoteIndex
    {
        return new RemoteIndex($this->cache->dir);
    }

    /**
     * @param list<string> $tops
     *
     * @return list<string> what the index knows at or under $tops, sorted
     */
    private function known(array $tops): array
    {
        /** @var array<array-key, mixed> $index */
        $index = \json_decode((string) \file_get_contents($this->cache->path('.porta/remote-index.json')), associative: true);
        $known = \array_filter(\array_map(\strval(...), \array_keys($index)), static fn (string $path): bool => \array_any(
            $tops,
            static fn (string $top): bool => $path === $top || \str_starts_with($path, $top.'/'),
        ));
        \sort($known);

        return $known;
    }

    public function testAFolderGoneTakesAwayWhatIsKnownInAFolderItDoesNotKnow(): void
    {
        $files = $this->transport->filesystem($this->cache->dir);
        $files->listed($this->cache->dir);
        $files->listed($this->cache->path('dst'));
        $files->poll(); // the session's first round
        \mkdir($this->cache->path('dst/new')); // a shell's: never listed, never known
        \mkdir($this->server->path('dst/new'));
        $files->dumpFile($this->cache->path('dst/new/f.md'), content: 'saved through Porta'); // known: the server's
        $this->assertNull($this->index()->get('dst/new'), 'the folder is not known');
        new Filesystem()->remove($this->server->path('dst'));

        foreach (\range(1, 4) as $round) {
            $files->poll(); // the root among the rest, in turn
        }

        $this->assertDirectoryDoesNotExist($this->cache->path('dst'), 'read on the way to what is known; left empty, removed: nothing in it was the user\'s');
        $this->assertSame([], $this->known(['dst']));
    }

    public function testAListingOfAFolderTakenAwayThatAnswersLateLandsNothing(): void
    {
        $files = $this->transport->filesystem($this->cache->dir);
        $files->listed($this->cache->dir);
        $files->listed($this->cache->path('dst/sub'));
        $files->poll(); // the session's first round
        new Filesystem()->remove($this->server->path('dst'));
        $this->transport->hold = true;
        $this->transport->calls = [];

        $files->poll(); // the root and dst/sub, at once
        $this->assertSame(['list ', 'list dst/sub'], $this->transport->calls);
        \array_shift($this->transport->held)(); // the root first: dst is gone
        $this->assertDirectoryDoesNotExist($this->cache->path('dst'));
        $this->server->write('dst/sub/y/late.md', content: 'read before dst went'); // what the late answer says
        \array_shift($this->transport->held)();

        $this->assertDirectoryDoesNotExist($this->cache->path('dst'), 'about a folder taken away since it was asked: dropped');
        $this->assertSame([], $this->known(['dst']));
    }

    public function testAFileTheWalkFindsAFolderNowLandsWhatIsInIt(): void
    {
        $this->transport->walks = true;
        $files = $this->transport->filesystem($this->cache->dir);
        $files->listed($this->cache->dir); // README.md: a file, known
        \unlink($this->server->path('README.md'));
        $this->server->write('README.md/x.php', content: '<?php');

        $files->poll(); // the walk
        $this->turn();

        $this->assertFileExists($this->cache->path('README.md/x.php'), 'made room for, not moved away');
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

    public function testAFileOfTheUsersWhereAFolderOnTheWayWasIsKept(): void
    {
        $files = $this->transport->filesystem($this->cache->dir);
        $files->listed($this->cache->dir);
        $files->listed($this->cache->path('dst'));
        $files->poll(); // the session's first round
        \mkdir($this->cache->path('dst/new')); // a shell's: never known
        \mkdir($this->server->path('dst/new'));
        $files->dumpFile($this->cache->path('dst/new/f.md'), content: 'saved through Porta');
        new Filesystem()->remove($this->cache->path('dst/new'));
        \file_put_contents($this->cache->path('dst/new'), 'the user\'s, where their folder was');
        new Filesystem()->remove($this->server->path('dst'));

        foreach (\range(1, 4) as $round) {
            $files->poll();
        }

        $this->assertSame('the user\'s, where their folder was', \file_get_contents($this->cache->path('dst/new')));
        $this->assertSame(['dst'], $this->known(['dst']), 'dst/new/f.md gone from here: forgotten');
    }

    public function testAFileWhereAKnownFolderDeepUnderTheGoneOneWasIsTakenAway(): void
    {
        $files = $this->transport->filesystem($this->cache->dir);
        $files->listed($this->cache->dir);
        $files->listed($this->cache->path('dst'));
        $files->listed($this->cache->path('dst/sub'));
        $files->poll(); // the session's first round
        new Filesystem()->remove($this->cache->path('dst/sub'));
        \file_put_contents($this->cache->path('dst/sub'), 'at a name known: the server\'s, whatever stands there');
        new Filesystem()->remove($this->server->path('dst'));

        $this->transport->hold = true;
        $this->transport->calls = [];
        while (!\in_array('list ', $this->transport->calls, strict: true)) {
            $files->poll();
        }
        $root = \array_search('list ', $this->transport->calls, strict: true);
        $this->transport->held[$root](); // the root's answer alone: in one listing, not the next

        $this->assertFileDoesNotExist($this->cache->path('dst/sub'), 'known, though the way to dst/sub/s.md passes it');
        $this->assertDirectoryDoesNotExist($this->cache->path('dst'));
        $this->assertSame([], $this->known(['dst']));
    }

    public function testAKnownNameInAFolderListedButNotSearchedIsNotSeenGone(): void
    {
        $files = $this->transport->filesystem($this->cache->dir);
        $files->listed($this->cache->dir);
        $files->listed($this->cache->path('dst'));
        $files->listed($this->cache->path('dst/sub'));
        $files->poll(); // the session's first round
        \chmod($this->cache->path('dst/sub'), permissions: 0o400); // read, not searched
        try {
            if (\file_exists($this->cache->path('dst/sub/s.md'))) {
                $this->markTestSkipped('root searches every folder');
            }
            new Filesystem()->remove($this->server->path('dst'));

            foreach (\range(1, 4) as $round) {
                $files->poll();
            }

            $this->assertContains('dst/sub/s.md', $this->known(['dst']), 'there, unseen: known still');
        } finally {
            \chmod($this->cache->path('dst/sub'), permissions: 0o755);
        }
    }

    public function testWhatStandsWhereAKnownFolderWasIsTheServersToTakeAway(): void
    {
        $files = $this->transport->filesystem($this->cache->dir);
        $files->listed($this->cache->dir);
        $files->listed($this->cache->path('dst'));
        $files->listed($this->cache->path('dst/sub'));
        $files->poll(); // the session's first round
        new Filesystem()->remove($this->cache->path('dst/sub'));
        \file_put_contents($this->cache->path('dst/sub'), 'at a name the index knows');
        new Filesystem()->remove($this->server->path('dst'));

        foreach (\range(1, 4) as $round) {
            $files->poll();
        }

        // A name known is the server's, whatever kind stands there: the rule, as for a placeholder rewritten here.
        $this->assertDirectoryDoesNotExist($this->cache->path('dst'));
        $this->assertFileDoesNotExist($this->cache->path('dst'));
        $this->assertSame([], $this->known(['dst']));
    }

    public function testAFileWhereTheKnownFolderGoneWasIsTakenAway(): void
    {
        $files = $this->transport->filesystem($this->cache->dir);
        $files->listed($this->cache->dir);
        $files->listed($this->cache->path('dst'));
        $files->poll(); // the session's first round
        new Filesystem()->remove($this->cache->path('dst'));
        \file_put_contents($this->cache->path('dst'), 'at a name the index knows');
        new Filesystem()->remove($this->server->path('dst'));

        foreach (\range(1, 4) as $round) {
            $files->poll();
        }

        $this->assertFileDoesNotExist($this->cache->path('dst'));
        $this->assertSame([], $this->known(['dst']));
    }

    public function testAFileWhereTheServerStillHasItsKnownFolderIsReplacedByIt(): void
    {
        $files = $this->transport->filesystem($this->cache->dir);
        $files->listed($this->cache->dir);
        $files->listed($this->cache->path('dst'));
        $files->poll(); // the session's first round
        new Filesystem()->remove($this->cache->path('dst/sub'));
        \file_put_contents($this->cache->path('dst/sub'), 'at a name the index knows');

        foreach (\range(1, 12) as $round) {
            $files->poll(); // listing after listing
        }

        $this->assertDirectoryExists($this->cache->path('dst/sub'), 'the server\'s folder, landed: once, and stays');
    }

    public function testAListingOfAKnownFolderMadeAFileThatAnswersLateIsNotRetried(): void
    {
        $status = new StatusBarWidget();
        $files = $this->transport->filesystem($this->cache->dir, $status);
        $files->listed($this->cache->dir);
        $files->listed($this->cache->path('dst'));
        $files->poll(); // the session's first round
        new Filesystem()->remove($this->cache->path('dst'));
        \file_put_contents($this->cache->path('dst'), 'at a name the index knows');
        new Filesystem()->remove($this->server->path('dst'));
        $this->transport->hold = true;
        $this->transport->calls = [];

        $files->poll(); // the root and dst, at once
        $this->assertSame(['list ', 'list dst'], $this->transport->calls);
        while ([] !== $this->transport->held) {
            \array_shift($this->transport->held)(); // the root first
        }

        $this->assertStringNotContainsString('dst', $this->flashText($status), 'about a name gone: dropped');
    }

    public function testAKnownFolderTheServerMadeAFileLandsAsOneWhateverStandsHere(): void
    {
        $files = $this->transport->filesystem($this->cache->dir);
        $files->listed($this->cache->dir);
        $files->listed($this->cache->path('dst'));
        $files->listed($this->cache->path('dst/sub'));
        $files->poll(); // the session's first round
        new Filesystem()->remove($this->cache->path('dst/sub'));
        \file_put_contents($this->cache->path('dst/sub'), 'at a name the index knows as a folder');
        new Filesystem()->remove($this->cache->path('dst/keep.md'));
        new Filesystem()->remove($this->server->path('dst/sub'));
        $this->server->write('dst/sub', content: 'theirs, a file');
        \unlink($this->server->path('dst/keep.md'));
        $this->server->write('dst/keep.md/x.md', content: 'theirs, a folder now'); // and dst/keep.md, a known file gone here

        foreach (\range(1, 12) as $round) {
            $files->poll();
        }

        $this->assertSame('', \file_get_contents($this->cache->path('dst/sub')), 'the server\'s placeholder');
        $this->assertTrue($this->index()->isPlaceholder('dst/sub'), 'a file in the index, not a folder');
        $this->transport->calls = [];
        foreach (\range(1, 40) as $round) {
            $files->poll(); // past a retry's wait
        }
        $this->assertNotContains('list dst/sub', $this->transport->calls, 'nor listed any more');
        $this->assertSame(['dst', 'dst/keep.md', 'dst/sub'], $this->known(['dst']), 'nothing left of the folder in the index (dst/keep.md, never listed: its names unknown)');
    }

    public function testASearchHitUnderAFolderGoneSinceTheSearchBeganLandsNothing(): void
    {
        $files = $this->transport->filesystem($this->cache->dir);
        $files->listed($this->cache->dir);
        $files->listed($this->cache->path('dst'));
        $files->poll(); // the session's first round
        $asked = $files->changes(); // the search begins: the server's grep names dst/sub/s.md
        new Filesystem()->remove($this->server->path('dst'));
        foreach (\range(1, 4) as $round) {
            $files->poll(); // dst taken away here
        }
        $this->assertDirectoryDoesNotExist($this->cache->path('dst'));

        $files->found(['dst/sub/s.md'], $asked);

        $this->assertDirectoryDoesNotExist($this->cache->path('dst'), 'a hit older than its folder\'s removal: not brought back');
    }

    public function testAListingOfAKnownFolderGoneHereAndMadeAFileThereThatAnswersLateLandsNothing(): void
    {
        $status = new StatusBarWidget();
        $files = $this->transport->filesystem($this->cache->dir, $status);
        $files->listed($this->cache->dir);
        $files->listed($this->cache->path('dst'));
        $files->poll(); // the session's first round
        new Filesystem()->remove($this->cache->path('dst')); // gone here, known still
        new Filesystem()->remove($this->server->path('dst'));
        $this->server->write('dst', content: 'a file now');
        $this->transport->hold = true;
        $this->transport->calls = [];

        $files->poll(); // the root and dst, at once
        $this->assertSame(['list ', 'list dst'], $this->transport->calls);
        while ([] !== $this->transport->held) {
            \array_shift($this->transport->held)(); // the root first
        }

        $this->assertTrue(\is_file($this->cache->path('dst')));
        $this->assertStringNotContainsString('dst', $this->flashText($status), 'about a folder no longer one: dropped');
        $this->transport->hold = false;
        $this->transport->calls = [];
        foreach (\range(1, 40) as $round) {
            $files->poll(); // past a retry's wait
        }
        $this->assertNotContains('list dst', $this->transport->calls, 'nor asked again');
        $this->assertStringNotContainsString('dst', $this->flashText($status));
    }

    public function testAKnownFolderMadeAFileThereKeptHereForTheUsersNameMarksWhatWentOfIt(): void
    {
        $status = new StatusBarWidget();
        $files = $this->transport->filesystem($this->cache->dir, $status);
        $files->listed($this->cache->dir);
        $files->listed($this->cache->path('dst/sub'));
        $files->poll(); // the session's first round
        \file_put_contents($this->cache->path('dst/mine.txt'), 'the user\'s'); // never known
        new Filesystem()->remove($this->server->path('dst'));
        $this->server->write('dst', content: 'a file now');
        $this->transport->hold = true;
        $this->transport->calls = [];

        $files->poll(); // the root and dst/sub, at once
        $this->assertSame(['list ', 'list dst/sub'], $this->transport->calls);
        \array_shift($this->transport->held)(); // the root first: dst/sub went, dst refused for mine.txt
        $this->assertDirectoryDoesNotExist($this->cache->path('dst/sub'));
        $this->assertStringContainsString('dst', $this->flashText($status), 'refused, and said');
        while ([] !== $this->transport->held) {
            \array_shift($this->transport->held)(); // dst/sub's, and a probe its refusal asks, if any
        }

        $this->assertStringNotContainsString('dst/sub', $this->flashText($status), 'about what went of it: dropped');
        $this->assertSame('the user\'s', \file_get_contents($this->cache->path('dst/mine.txt')));
    }

    public function testAKnownFileMadeAFolderThereLandsOneWhateverStandsHere(): void
    {
        $status = new StatusBarWidget();
        $files = $this->transport->filesystem($this->cache->dir, $status);
        $files->listed($this->cache->dir);
        $files->listed($this->cache->path('dst'));
        $files->poll(); // the session's first round
        \unlink($this->cache->path('dst/keep.md'));
        \symlink('nowhere', $this->cache->path('dst/keep.md')); // at a name the index knows as a file
        \unlink($this->server->path('dst/keep.md'));
        $this->server->write('dst/keep.md/x.md', content: 'a folder now');

        foreach (\range(1, 4) as $round) {
            $files->poll();
        }

        $this->assertDirectoryExists($this->cache->path('dst/keep.md'));
        $this->assertFalse(\is_link($this->cache->path('dst/keep.md')));
        $this->assertStringNotContainsString('Could not', $this->flashText($status));
    }

    public function testAFolderHereWhereAKnownFileWasAndTheServersFolderNowIsLandedIn(): void
    {
        $status = new StatusBarWidget();
        $files = $this->transport->filesystem($this->cache->dir, $status);
        $files->listed($this->cache->dir);
        $files->listed($this->cache->path('dst'));
        $files->poll(); // the session's first round
        \unlink($this->cache->path('dst/keep.md'));
        \mkdir($this->cache->path('dst/keep.md'));
        \file_put_contents($this->cache->path('dst/keep.md/notes'), 'an agent\'s');
        \unlink($this->server->path('dst/keep.md'));
        $this->server->write('dst/keep.md/x.md', content: 'a folder now');

        foreach (\range(1, 4) as $round) {
            $files->poll();
        }

        $this->assertSame('an agent\'s', \file_get_contents($this->cache->path('dst/keep.md/notes')));
        $this->assertStringNotContainsString('Could not', $this->flashText($status), 'the kind the server has: landed in');
        $this->assertTrue($this->index()->isFolder('dst/keep.md'), 'and known as the server\'s folder');
    }

    public function testAFolderRefusedForTheUsersNameIsMarkedOnceNotEveryListing(): void
    {
        $files = $this->transport->filesystem($this->cache->dir);
        $files->listed($this->cache->dir);
        $files->listed($this->cache->path('dst'));
        $files->poll(); // the session's first round
        \file_put_contents($this->cache->path('dst/mine.txt'), 'the user\'s'); // never known
        new Filesystem()->remove($this->server->path('dst'));
        $this->server->write('dst', content: 'a file now');
        foreach (\range(1, 4) as $round) {
            $files->poll(); // refused: dst holds the user's
        }
        $changes = $files->changes();

        foreach (\range(1, 8) as $round) {
            $files->poll(); // refused again, and again
        }

        $this->assertSame($changes, $files->changes(), 'nothing went: nothing marked');
        $this->assertSame('the user\'s', \file_get_contents($this->cache->path('dst/mine.txt')));
    }

    public function testASocketAtANameTheServerMadeAFolderIsRoomToMake(): void
    {
        $status = new StatusBarWidget();
        $files = $this->transport->filesystem($this->cache->dir, $status);
        $files->listed($this->cache->dir);
        $files->listed($this->cache->path('dst'));
        $files->poll(); // the session's first round
        \unlink($this->cache->path('dst/keep.md'));
        // @mago-expect lint:no-error-control-operator -- a path too long for sun_path is a skip, not a warning
        $socket = @\stream_socket_server('unix://'.$this->cache->path('dst/keep.md'));
        if (false === $socket) {
            $this->markTestSkipped('no socket at this path (too long for sun_path?)');
        }
        \unlink($this->server->path('dst/keep.md'));
        $this->server->write('dst/keep.md/x.md', content: 'a folder now');

        foreach (\range(1, 4) as $round) {
            $files->poll();
        }
        \fclose($socket);

        $this->assertDirectoryExists($this->cache->path('dst/keep.md'), 'neither a file nor a link: a name known, room made');
        $this->assertStringNotContainsString('Could not', $this->flashText($status));
    }

    public function testAListingUnderAFolderGoneThereKeptHereThatAnswersLateLandsNothing(): void
    {
        $status = new StatusBarWidget();
        $files = $this->transport->filesystem($this->cache->dir, $status);
        $files->listed($this->cache->dir);
        \mkdir($this->cache->path('dst/sub')); // as a listing of dst makes it
        $files->listed($this->cache->path('dst/sub'));
        $this->assertSame('', \file_get_contents($this->cache->path('dst/sub/s.md')), 'landed');
        $files->poll(); // the session's first round
        \file_put_contents($this->cache->path('dst/mine.txt'), 'the user\'s'); // never known: dst is kept
        new Filesystem()->remove($this->server->path('dst'));
        $this->transport->hold = true;
        $this->transport->calls = [];

        $files->poll(); // the root and dst/sub, at once
        $this->assertSame(['list ', 'list dst/sub'], $this->transport->calls);
        while ([] !== $this->transport->held) {
            \array_shift($this->transport->held)(); // the root first
        }

        $this->assertFileDoesNotExist($this->cache->path('dst/sub/s.md'), 'the server\'s, taken away');
        $this->assertStringNotContainsString('dst/sub', $this->flashText($status), 'about what went of it: dropped');
        $this->assertSame('the user\'s', \file_get_contents($this->cache->path('dst/mine.txt')));
    }

    public function testAFolderNamedInDigitsGoes(): void
    {
        $this->server->write('2024/x.md', content: 'x');
        $files = $this->transport->filesystem($this->cache->dir);
        $files->listed($this->cache->dir);
        $files->listed($this->cache->path('2024'));
        $files->poll(); // the session's first round
        new Filesystem()->remove($this->server->path('2024'));

        foreach (\range(1, 4) as $round) {
            $files->poll();
        }

        $this->assertDirectoryDoesNotExist($this->cache->path('2024'), 'an int key, read as a path');
        $this->assertSame([], $this->known(['2024']));
    }

    public function testAListingOfAFolderMadeAFileThatAnswersLateLandsNothing(): void
    {
        $status = new StatusBarWidget();
        $files = $this->transport->filesystem($this->cache->dir, $status);
        $files->listed($this->cache->dir);
        $files->listed($this->cache->path('dst'));
        $files->poll(); // the session's first round
        new Filesystem()->remove($this->server->path('dst'));
        $this->server->write('dst', content: 'a file now');
        $this->transport->hold = true;
        $this->transport->calls = [];

        $files->poll(); // the root and dst, at once
        $this->assertSame(['list ', 'list dst'], $this->transport->calls);
        \array_shift($this->transport->held)(); // the root first: dst a file
        $this->assertTrue(\is_file($this->cache->path('dst')));
        \array_shift($this->transport->held)();
        while ([] !== $this->transport->held) {
            \array_shift($this->transport->held)(); // the probe a refusal asks, if any
        }
        $this->assertStringNotContainsString('dst', $this->flashText($status), 'about a folder no longer one here: dropped');
        $this->transport->hold = false;
        $this->transport->calls = [];
        foreach (\range(1, 40) as $round) {
            $files->poll(); // past a retry's wait
        }

        $this->assertStringNotContainsString('dst', $this->flashText($status), 'about a folder no longer one here: dropped');
        $this->assertNotContains('list dst', $this->transport->calls, 'nor asked again');
    }

    public function testAFolderGoneThroughALinkHereLeavesWhatTheLinkReaches(): void
    {
        $files = $this->transport->filesystem($this->cache->dir);
        $files->listed($this->cache->dir);
        $files->listed($this->cache->path('dst'));
        $files->listed($this->cache->path('dst/sub'));
        $files->poll(); // the session's first round
        $outside = $this->cache->path('.porta/elsewhere'); // a folder of the user's, the link's
        new Filesystem()->rename($this->cache->path('dst/sub'), $outside);
        \symlink($outside, $this->cache->path('dst/sub')); // the known folder, a link now
        new Filesystem()->remove($this->server->path('dst'));

        foreach (\range(1, 4) as $round) {
            $files->poll(); // the root among the rest, in turn
        }

        $this->assertFileExists($outside.'/s.md', 'a link is a name: taken away, never followed');
        $this->assertFalse(\is_link($this->cache->path('dst/sub')), 'a name known: the link taken away, what it reaches left');
        $this->assertSame([], $this->known(['dst']));
        $this->transport->calls = [];
        foreach (\range(1, 40) as $round) {
            $files->poll(); // past a retry's wait
        }
        $this->assertSame([], \array_values(\array_filter($this->transport->calls, static fn (string $call): bool => \str_contains($call, 'dst'))), 'gone: no longer listed, nor retried');
    }

    public function testAFolderGoneHoldingOneThatCannotBeReadKeepsIt(): void
    {
        $status = new StatusBarWidget();
        $files = $this->transport->filesystem($this->cache->dir, $status);
        $files->listed($this->cache->dir);
        $files->listed($this->cache->path('dst'));
        $files->listed($this->cache->path('dst/sub'));
        $files->poll(); // the session's first round
        if (!$this->cache->lock('dst/sub')) {
            $this->markTestSkipped('root reads every folder');
        }
        new Filesystem()->remove($this->server->path('dst'));

        foreach (\range(1, 4) as $round) {
            $files->poll(); // the root among the rest, in turn
        }

        $this->assertDirectoryExists($this->cache->path('dst/sub'), 'what is in it cannot be seen: kept');
        $this->assertContains('dst/sub/s.md', $this->known(['dst']), 'not seen gone: known still');
        $this->assertStringNotContainsString('Could not', $this->flashText($status), 'kept, not tried and failed');
    }
}
