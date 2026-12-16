<?php

declare(strict_types=1);

namespace Porta\Tests\Unit\Filesystem;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Porta\Editor\BufferManager;
use Porta\Filesystem\ProjectLocation;
use Porta\Filesystem\RemoteFilesystem;
use Porta\Filesystem\RemotePaths;
use Porta\Filesystem\RemoteSpec;
use Porta\Filesystem\RemoteTransport;
use Porta\Filesystem\RemoteTransportSource;
use Porta\I18n\Translator;
use Porta\Search\FileIndex;
use Porta\Tests\Support\FakeRemoteTransport;
use Porta\Tests\Support\TempProject;
use Porta\Tests\Support\TestTui;
use Porta\Widget\StatusBarWidget;
use Porta\Workbench\Notifier;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\Filesystem\Exception\IOException;
use Symfony\Component\Filesystem\Filesystem;

/**
 * A file made here where nothing was is sent against nothing, to a server
 * that refuses then: one someone made at that name meanwhile — in a folder
 * never listed here, say — is not written over without a word. Only a file
 * new here is: a missing index entry is no proof the server has none.
 */
final class RemoteNewFilesTest extends TestCase
{
    /** Held for the test's length: dropped, a TempProject deletes its tree. */
    private TempProject $server;
    private TempProject $cache;
    private FakeRemoteTransport $transport;

    protected function setUp(): void
    {
        $this->server = new TempProject(['README.md' => "# hi\n", 'other.txt' => 'other', 'docs/a.md' => 'a', 'dst/keep.md' => 'keep']);
        $this->cache = new TempProject();
        $this->transport = new FakeRemoteTransport($this->server->dir);
    }

    /** A project whose root was listed — nothing under docs/ or dst/ yet. */
    private function files(): RemoteFilesystem
    {
        $files = $this->transport->filesystem($this->cache->dir);
        $files->listed($this->cache->dir);

        return $files;
    }

    public function testANewFileIsNotWrittenOverOneTheServerHasAtItsNameUntilSavedAgain(): void
    {
        $files = $this->files();
        $files->mkdir($this->cache->path('docs'));

        $files->dumpFile($this->cache->path('docs/a.md'), content: 'mine'); // a folder never listed: theirs unseen

        $this->assertSame('a', \file_get_contents($this->server->path('docs/a.md')), 'theirs stands');
        $this->assertSame('⇅ example.org ⇡1', $files->statusCells()[0]->text, 'mine kept here, unsent');
        $files->dumpFile($this->cache->path('docs/a.md'), content: 'mine, again');
        $this->assertSame('mine, again', \file_get_contents($this->server->path('docs/a.md')), 'saved again: overwritten');
        $files->dumpFile($this->cache->path('docs/b.md'), content: 'b');
        $this->assertSame('b', \file_get_contents($this->server->path('docs/b.md')), 'nothing there: written');
        $files->dumpFile($this->cache->path('docs/b.md'), content: 'b, again');
        $this->assertSame('b, again', \file_get_contents($this->server->path('docs/b.md')), 'landed: checked against its stamp now, not against nothing');
    }

    /** Saved again before its upload was sent, a new file is new still. */
    public function testANewFileSavedAgainBeforeItWasSentIsNewStill(): void
    {
        $files = $this->files();
        $files->mkdir($this->cache->path('docs'));
        $this->transport->hold = true;
        $files->dumpFile($this->cache->path('README.md'), content: 'ahead'); // its answer held: what follows waits

        $files->dumpFile($this->cache->path('docs/a.md'), content: 'mine');
        $files->dumpFile($this->cache->path('docs/a.md'), content: 'mine, again');
        $this->transport->release();

        $this->assertSame('a', \file_get_contents($this->server->path('docs/a.md')));
    }

    /** Known to the index, a file whose copy here went is the server's: a save is checked against its stamp, not refused. */
    public function testAFileTheIndexKnowsIsNotNewThoughItsCopyHereWent(): void
    {
        $files = $this->files();
        $files->available($this->cache->path('README.md'), static fn (): null => null);
        \unlink($this->cache->path('README.md'));

        $files->dumpFile($this->cache->path('README.md'), content: 'mine');

        $this->assertSame('mine', \file_get_contents($this->server->path('README.md')));
        $this->assertSame('⇅ example.org', $files->statusCells()[0]->text, 'no conflict said');
    }

    /** A folder copied into one here: each file it brings is new or not by itself — not by its folder. */
    public function testAFolderCopiedIntoOneHereSendsEachNewFileAgainstNothing(): void
    {
        $files = $this->files();
        $files->mkdir($this->cache->path('dst')); // the server's folder, never listed here
        $files->mkdir($this->cache->path('src'));
        \file_put_contents($this->cache->path('src/keep.md'), data: 'mine');

        $files->copy($this->cache->path('src'), $this->cache->path('dst'));

        $this->assertSame('keep', \file_get_contents($this->server->path('dst/keep.md')), 'theirs stands');
        $this->assertSame('⇅ example.org ⇡1', $files->statusCells()[0]->text);
    }

    /** Moved in over a new file not yet sent: what lands there is new still. */
    public function testAMoveInOverANewFileNotYetSentIsNewStill(): void
    {
        $outside = new TempProject(['a.md' => 'from outside']);
        $files = $this->files();
        $files->mkdir($this->cache->path('docs'));
        $this->transport->hold = true;
        $files->dumpFile($this->cache->path('README.md'), content: 'ahead');
        $files->dumpFile($this->cache->path('docs/a.md'), content: 'mine');

        $files->rename($outside->path('a.md'), $this->cache->path('docs/a.md'), overwrite: true);
        $this->transport->release();

        $this->assertSame('a', \file_get_contents($this->server->path('docs/a.md')));
    }

    public function testATransportThatDoesNotSayItRefusesIsSentNoStampAsBefore(): void
    {
        $this->transport->refusesOverwrite = false;
        $files = $this->files();
        $files->mkdir($this->cache->path('docs'));

        $files->dumpFile($this->cache->path('docs/a.md'), content: 'mine');

        $this->assertSame('mine', \file_get_contents($this->server->path('docs/a.md')));
    }

    /**
     * Not new: a file here the index has no entry for — a lost index — nor
     * one made here and renamed before its upload landed. Sent against
     * nothing, each was refused as a conflict on an ordinary save.
     */
    public function testAFileHereWithNoIndexEntryIsNotNew(): void
    {
        \file_put_contents($this->cache->path('README.md'), data: "# hi\n"); // here, the index knowing nothing of it
        $files = $this->files();
        $files->dumpFile($this->cache->path('README.md'), content: 'mine');
        $this->assertSame('mine', \file_get_contents($this->server->path('README.md')));

        $this->transport->hold = true;
        $files->dumpFile($this->cache->path('fresh.md'), content: 'fresh');
        $files->rename($this->cache->path('fresh.md'), $this->cache->path('renamed.md'));
        $this->transport->release();
        $files->dumpFile($this->cache->path('renamed.md'), content: 'fresh, again');

        $this->assertSame('fresh, again', \file_get_contents($this->server->path('renamed.md')));
        $this->assertSame('⇅ example.org', $files->statusCells()[0]->text, 'nothing refused');
    }

    /** A copy to a new name, or one moved in from outside, is new too: theirs at that name stands. */
    public function testACopyOrAMoveInToANewNameIsNotWrittenOverTheServers(): void
    {
        $outside = new TempProject(['in.md' => 'from outside']);
        $files = $this->files();
        $files->mkdir($this->cache->path('docs'));
        \file_put_contents($this->cache->path('mine.md'), data: 'mine'); // here, not the server's

        $files->copy($this->cache->path('mine.md'), $this->cache->path('docs/a.md'));
        $this->assertSame('a', \file_get_contents($this->server->path('docs/a.md')), 'a copy of what is here');
        $files->available($this->cache->path('other.txt'), static fn (): null => null); // fetched: a copy of it is sent, not a copy there
        $files->copy($this->cache->path('README.md'), $this->cache->path('dst/keep.md')); // a placeholder's copy, done there
        $this->assertSame('keep', \file_get_contents($this->server->path('dst/keep.md')), 'a copy of a placeholder');
        $this->server->write('docs/c.md', content: 'c');
        $files->rename($outside->path('in.md'), $this->cache->path('docs/c.md')); // moved in, from outside
        $this->assertSame('c', \file_get_contents($this->server->path('docs/c.md')), 'moved in from outside');
        $outside->write('in.md', content: 'from outside');
        $files->rename($outside->path('in.md'), $this->cache->path('README2.md'));
        $this->server->write('README3.md', content: 'theirs');
        $files->found(['README3.md'], asked: 0); // seen here: the user's answer is to replace it
        $files->rename($this->cache->path('README2.md'), $this->cache->path('README3.md'), overwrite: true); // a move here replaces: not new

        $this->assertSame('from outside', \file_get_contents($this->server->path('README3.md')));
        $this->assertSame('⇅ example.org ⇡3', $files->statusCells()[0]->text, 'the two copies and the move in kept here');
    }

    /**
     * Moved onto a name this side never saw the server hold — a folder never
     * listed, or a file it got since — the move is refused there, and said:
     * theirs is not replaced without a word. A name it knows is replaced, as
     * the user answered; one differing only in case is the same file.
     */
    public function testAMoveOntoANameOnlyTheServerHasIsRefusedThere(): void
    {
        $files = $this->files();
        $files->mkdir($this->cache->path('docs')); // never listed: theirs at docs/a.md unseen
        $files->available($this->cache->path('other.txt'), static fn (): null => null); // opened: fetched

        $files->rename($this->cache->path('other.txt'), $this->cache->path('docs/a.md'));

        $this->assertSame('a', \file_get_contents($this->server->path('docs/a.md')), 'theirs stands');
        $this->assertSame('other', \file_get_contents($this->server->path('other.txt')), 'nothing moved there');
        $this->assertSame('⇅ example.org ⇡1', $files->statusCells()[0]->text, 'kept here, unsent');
        $files->dumpFile($this->cache->path('docs/a.md'), content: 'moved, then saved');
        $this->assertSame('a', \file_get_contents($this->server->path('docs/a.md')), 'saved: sent against what was moved there, a conflict');
        $this->transport->ignoresCase = true;
        $files->rename($this->cache->path('README.md'), $this->cache->path('Readme.md'), overwrite: true); // here too, a disk may ignore case
        $this->assertSame(
            ['Readme.md'],
            \array_values(\array_filter(RemotePaths::names($this->server->dir), static fn (string $name): bool => 0 === \strncasecmp($name, 'readme', 6))),
            'a change of case: moved, on a server that ignores case',
        );
        $this->server->write('docs/z.md', content: 'z');
        $files->listed($this->cache->path('docs')); // the server's docs/ seen whole
        $files->rename($this->cache->path('Readme.md'), $this->cache->path('docs/z.md'), overwrite: true);
        $this->assertSame("# hi\n", \file_get_contents($this->server->path('docs/z.md')), 'a name it knows: replaced, as the user answered');
    }

    /**
     * Moved onto a new file of ours whose upload is on its way: that upload
     * is refused exactly when someone else's file is there — so the move is
     * asked too, and theirs stands.
     */
    public function testAMoveOntoANewFileOfOursOnItsWayIsAskedToo(): void
    {
        $files = $this->files();
        $this->server->write('b.md', content: 'theirs');
        $this->transport->hold = true;
        $files->dumpFile($this->cache->path('b.md'), content: 'new here'); // sent against nothing, its answer held

        $files->rename($this->cache->path('other.txt'), $this->cache->path('b.md'), overwrite: true);
        $this->transport->release();

        $this->assertSame('theirs', \file_get_contents($this->server->path('b.md')));
    }

    /** One queued and not sent yet is dropped by the move: nothing of ours lands there, and theirs stands. */
    public function testAMoveOntoANewFileOfOursNotSentYetIsAsked(): void
    {
        $files = $this->files();
        $this->server->write('b.md', content: 'theirs');
        $this->transport->hold = true;
        $files->dumpFile($this->cache->path('README.md'), content: 'ahead'); // its answer held: what follows waits
        $files->dumpFile($this->cache->path('b.md'), content: 'new here');

        $files->rename($this->cache->path('other.txt'), $this->cache->path('b.md'), overwrite: true);
        $this->transport->release();

        $this->assertSame('theirs', \file_get_contents($this->server->path('b.md')));
        $this->assertNotContains('put b.md', $this->transport->calls, 'dropped, never sent');
    }

    public function testAFolderOntoTheServersIsRefusedBeforeAnythingMovesWhereItCannotReplaceOne(): void
    {
        $files = $this->files();
        $files->mkdir($this->cache->path('src'));
        $files->dumpFile($this->cache->path('src/s.md'), content: 's');
        $this->transport->replacesFolders = false;

        try {
            $files->rename($this->cache->path('src'), $this->cache->path('dst'), overwrite: true);
            $this->fail('moved');
        } catch (IOException $refused) {
            $this->assertSame('"'.$this->cache->path('dst').'" is a folder on the server, and the server cannot replace a folder by moving one onto it.', $refused->getMessage());
        }
        $this->assertFileExists($this->cache->path('src/s.md'), 'nothing moved here');
        $this->assertFileExists($this->server->path('src/s.md'), 'nor there');

        $this->transport->replacesFolders = true;
        $files->rename($this->cache->path('src'), $this->cache->path('dst'), overwrite: true);
        $this->assertFileExists($this->server->path('dst/s.md'), 'one that can: replaced');
        $this->assertFileDoesNotExist($this->server->path('dst/keep.md'));
    }

    /** With no plugin to serve it, nothing is sent, so nothing is refused: the move is made here. */
    public function testAFolderOntoTheServersIsMovedHereWhenNoTransportServes(): void
    {
        $this->files(); // the index knows dst/ as the server's folder
        \mkdir($this->cache->path('src'));
        \file_put_contents($this->cache->path('src/s.md'), data: 's');
        $unserved = new RemoteFilesystem(
            new ProjectLocation(new RemoteSpec('ssh', 'example.org', '/srv')),
            $this->cache->dir,
            new readonly class implements RemoteTransportSource {
                public function remoteTransport(RemoteSpec $spec): ?RemoteTransport
                {
                    return null;
                }
            },
            new Notifier(new StatusBarWidget(), TestTui::create()),
            new Translator('en'),
            new BufferManager(),
            new FileIndex($this->cache->dir),
            new EventDispatcher(),
        );

        $unserved->rename($this->cache->path('src'), $this->cache->path('dst'), overwrite: true);

        $this->assertFileExists($this->cache->path('dst/s.md'));
    }

    /**
     * A move refused — theirs is at the name — leaves the server's copy of
     * ours where it was: what is done next with the file here is not done to
     * theirs, whether the refusal came before it or it was queued behind.
     *
     * @param \Closure(RemoteFilesystem, TempProject, string): void $then
     * @param array<string, string|null>                           $left path => what the server holds there after, null for nothing
     */
    #[DataProvider('afterARefusedMove')]
    public function testWhatFollowsARefusedMoveIsNotDoneToTheirs(\Closure $then, array $left): void
    {
        foreach ([false, true] as $inFlight) {
            $this->setUp();
            $files = $this->files();
            $files->mkdir($this->cache->path('docs')); // never listed: theirs at docs/a.md unseen
            \array_map(fn (string $file): bool => $files->available($this->cache->path($file), static fn (): null => null), ['other.txt', 'README.md']);
            $outside = new TempProject();
            $this->transport->hold = $inFlight;

            $files->rename($this->cache->path('other.txt'), $this->cache->path('docs/a.md'));
            $then($files, $this->cache, $outside->path('out.md'));
            $this->transport->release();

            $this->assertSame(
                ['docs/a.md' => 'a', ...$left],
                \array_map(
                    fn (string $path): ?string => \is_file($this->server->path($path)) ? (string) \file_get_contents($this->server->path($path)) : null,
                    \array_combine($at = ['docs/a.md', ...\array_keys($left)], $at),
                ),
                $inFlight ? 'queued behind the move' : 'after the refusal',
            );
        }
    }

    /** @return iterable<string, array{\Closure(RemoteFilesystem, TempProject, string): void, array<string, string|null>}> */
    public static function afterARefusedMove(): iterable
    {
        yield 'deleted' => [static fn (RemoteFilesystem $files, TempProject $cache) => $files->remove($cache->path('docs/a.md')), ['other.txt' => 'other']];
        yield 'renamed to a free name' => [
            static fn (RemoteFilesystem $files, TempProject $cache) => $files->rename($cache->path('docs/a.md'), $cache->path('docs/b.md')),
            ['docs/b.md' => 'other', 'other.txt' => null],
        ];
        yield 'renamed twice' => [
            static function (RemoteFilesystem $files, TempProject $cache): void {
                $files->rename($cache->path('docs/a.md'), $cache->path('docs/b.md'));
                $files->rename($cache->path('docs/b.md'), $cache->path('c.md'));
            },
            ['docs/b.md' => null, 'c.md' => 'other', 'other.txt' => null],
        ];
        yield 'moved out of the project' => [static fn (RemoteFilesystem $files, TempProject $cache, string $out) => $files->rename($cache->path('docs/a.md'), $out), ['other.txt' => 'other']];
        yield 'moved over' => [
            static fn (RemoteFilesystem $files, TempProject $cache) => $files->rename($cache->path('README.md'), $cache->path('docs/a.md'), overwrite: true),
            ['README.md' => "# hi\n", 'other.txt' => 'other'],
        ];
    }

    /** A folder refused takes what is in it with it: a file under it is not theirs under that name. */
    public function testWhatFollowsARefusedFolderMoveIsNotDoneToTheirs(): void
    {
        $this->server->write('src/a.md', content: 'ours');
        $this->server->write('src/b.md', content: 'ours b');
        $this->server->write('src/c.md', content: 'ours c');
        $files = $this->files();
        $files->listed($this->cache->path('src'));
        $this->server->write('lib/a.md', content: 'theirs');
        $this->server->write('lib/b.md', content: 'theirs b');
        $this->server->write('lib/c.md', content: 'theirs c');

        $files->rename($this->cache->path('src'), $this->cache->path('lib'));
        $files->available($this->cache->path('lib/c.md'), static fn (): null => null);
        $files->remove($this->cache->path('lib/a.md'));
        $files->rename($this->cache->path('lib/b.md'), $this->cache->path('b.md'));

        $this->assertSame(
            ['theirs', 'theirs b', 'theirs c', 'ours b'],
            \array_map(fn (string $path): string => \is_file($this->server->path($path)) ? (string) \file_get_contents($this->server->path($path)) : '', ['lib/a.md', 'lib/b.md', 'lib/c.md', 'b.md']),
        );
        $this->assertSame('ours c', \file_get_contents($this->cache->path('lib/c.md')), 'fetched from where ours is');
    }

    /** Moved on to a free name it is sent, and no longer unsent; what stays there after is the user's as any file is. */
    public function testARefusedMoveMadeUnderAFreeNameIsNoLongerUnsent(): void
    {
        $files = $this->files();
        $files->mkdir($this->cache->path('docs'));
        $files->available($this->cache->path('other.txt'), static fn (): null => null);
        $files->rename($this->cache->path('other.txt'), $this->cache->path('docs/a.md'));
        $this->assertSame('⇅ example.org ⇡1', $files->statusCells()[0]->text);
        $files->listed($this->cache->dir); // the server still has it: back here
        $files->poll();

        $files->rename($this->cache->path('docs/a.md'), $this->cache->path('docs/b.md'));

        $this->assertSame('⇅ example.org', $files->statusCells()[0]->text);
        $this->assertFileDoesNotExist($this->server->path('other.txt'));
        $files->dumpFile($this->cache->path('docs/b.md'), content: 'saved');
        $this->assertSame('saved', \file_get_contents($this->server->path('docs/b.md')), 'no conflict: ours is there');
        $files->remove($this->cache->path('docs/b.md'));
        $this->assertFileDoesNotExist($this->server->path('docs/b.md'));
    }

    /** A save refused after the move was is not sent by the move that follows: unsent still. Saved again over theirs, the name is ours. */
    public function testASaveRefusedAfterARefusedMoveStaysUnsentAndOneOverTheirsMakesItOurs(): void
    {
        $files = $this->files();
        $files->mkdir($this->cache->path('docs'));
        $files->available($this->cache->path('other.txt'), static fn (): null => null);
        $files->rename($this->cache->path('other.txt'), $this->cache->path('docs/a.md'));
        $files->dumpFile($this->cache->path('docs/a.md'), content: 'edited');

        $files->rename($this->cache->path('docs/a.md'), $this->cache->path('docs/b.md'));
        $this->assertSame('⇅ example.org ⇡1', $files->statusCells()[0]->text, 'the edit is only here');
        $this->assertSame('other', \file_get_contents($this->server->path('docs/b.md')));

        $files->rename($this->cache->path('README.md'), $this->cache->path('docs/a.md'));
        $files->dumpFile($this->cache->path('docs/a.md'), content: 'mine');
        $files->dumpFile($this->cache->path('docs/a.md'), content: 'mine'); // as the warning says
        $this->assertSame('mine', \file_get_contents($this->server->path('docs/a.md')));
        $files->remove($this->cache->path('docs/a.md'));
        $this->assertFileDoesNotExist($this->server->path('docs/a.md'), 'overwritten by the user: theirs no more');
    }

    /** The name it still had, back with a listing and saved: the user's file again, not taken away by moving the other on. */
    public function testWhatIsSavedWhereARefusedMoveLeftItStays(): void
    {
        $files = $this->files();
        $files->mkdir($this->cache->path('docs'));
        $files->available($this->cache->path('other.txt'), static fn (): null => null);
        $files->rename($this->cache->path('other.txt'), $this->cache->path('docs/a.md'));
        $files->listed($this->cache->dir);
        $files->poll();
        $files->available($this->cache->path('other.txt'), static fn (): null => null);
        $files->dumpFile($this->cache->path('other.txt'), content: 'worked on');

        $files->rename($this->cache->path('docs/a.md'), $this->cache->path('docs/b.md'));

        $this->assertSame('worked on', \file_get_contents($this->server->path('other.txt')));
        $this->assertSame('⇅ example.org ⇡1', $files->statusCells()[0]->text, 'the one moved on is only here, and said so');
    }

    /** A folder refused: a copy of what is in it is of ours; once a listing lands theirs here, it is theirs that is removed. */
    public function testInARefusedFolderACopyIsOfOursAndWhatAListingLandedIsTheirs(): void
    {
        $this->server->write('src/c.md', content: 'ours c');
        $files = $this->files();
        $files->listed($this->cache->path('src'));
        $this->server->write('lib/c.md', content: 'theirs c');
        $this->server->write('lib/d.md', content: 'theirs d');
        $this->server->write('lib/sub/e.md', content: 'theirs e');
        $files->rename($this->cache->path('src'), $this->cache->path('lib'));

        $files->copy($this->cache->path('lib/c.md'), $this->cache->path('copy.md'));
        $this->assertSame('ours c', \file_get_contents($this->server->path('copy.md')));

        $files->mkdir($this->cache->path('lib')); // as a copy onto it does: made there, so listed again
        for ($poll = 0; $poll < 10 && !\is_file($this->cache->path('lib/d.md')); ++$poll) {
            $files->poll();
        }
        $this->assertFileExists($this->cache->path('lib/d.md'), 'landed');
        $files->remove($this->cache->path('lib/d.md'));
        $this->assertFileDoesNotExist($this->server->path('lib/d.md'), 'seen here as theirs, and removed by the user');
        $this->show($files, 'lib/sub');
        $files->remove($this->cache->path('lib/sub'));
        $this->assertDirectoryDoesNotExist($this->server->path('lib/sub'), 'a folder of theirs too, once shown');
        $this->setUp();
        $files = $this->refusedFolder();
        $files->mkdir($this->cache->path('lib'));
        $this->transport->calls = [];
        $this->transport->fail['lib'] = 'Permission denied'; // what is in it is not listed, only that it is there
        for ($poll = 0; $poll < 4; ++$poll) {
            $files->poll();
        }
        $this->assertContains('list ', $this->transport->calls);
        $files->remove($this->cache->path('lib/a.md'));
        $this->assertSame('theirs a', \file_get_contents($this->server->path('lib/a.md')), 'made and listed again, lib/ is theirs still');
    }

    /** An upload answered after its file moved on landed under the name it was sent to: what the next move may replace is told by that one. */
    public function testASaveAnsweredAfterItsFileMovedOnLandedWhereItWasSent(): void
    {
        $files = $this->refusedFile();
        $files->available($this->cache->path('README.md'), static fn (): null => null);
        $this->transport->hold = true;
        $files->dumpFile($this->cache->path('README.md'), content: 'saved');
        $files->rename($this->cache->path('README.md'), $this->cache->path('docs/a.md'), overwrite: true);
        $this->transport->release();
        $this->assertSame('a', \file_get_contents($this->server->path('docs/a.md')), 'theirs not replaced');
    }

    public function testASaveOverTheirsAnsweredAfterItsFileMovedOnIsWhatMoves(): void
    {
        $files = $this->refusedFile();
        $files->dumpFile($this->cache->path('docs/a.md'), content: 'edited'); // a conflict, said
        $this->transport->hold = true;
        $files->dumpFile($this->cache->path('docs/a.md'), content: 'edited');
        $files->rename($this->cache->path('docs/a.md'), $this->cache->path('docs/b.md'));
        $this->transport->release();
        $this->assertSame(['edited', 'other'], [\file_get_contents($this->server->path('docs/b.md')), \file_get_contents($this->server->path('other.txt'))]);
    }

    /** Refused for another reason than theirs standing there, a save too is only here: the move that follows does not send it. */
    public function testASaveTheServerRefusedIsUnsentStillOnceItsFileMovedOn(): void
    {
        $files = $this->refusedFile();
        $this->transport->fail['docs/a.md'] = 'Permission denied';
        $files->dumpFile($this->cache->path('docs/a.md'), content: 'edited');

        $files->rename($this->cache->path('docs/a.md'), $this->cache->path('docs/b.md'));

        $this->assertSame('other', \file_get_contents($this->server->path('docs/b.md')));
        $this->assertSame('⇅ example.org ⇡1', $files->statusCells()[0]->text);
    }

    /**
     * What a refused folder holds here is no longer what the server's holds
     * — one saved or deleted in it, one saved in the old one since: it is
     * not moved on whole, which would leave the first behind, bring the
     * second back, or take the third away.
     *
     * @param \Closure(RemoteFilesystem, TempProject): void $between
     */
    #[DataProvider('partingWays')]
    public function testARefusedFolderChangedSinceIsNotMovedOnWhole(\Closure $between): void
    {
        foreach (['lib2', 'src'] as $to) {
            $this->setUp();
            $files = $this->refusedFolder();
            $between($files, $this->cache);
            $before = $this->tree();

            if (!\is_dir($this->cache->path($to))) {
                $files->rename($this->cache->path('lib'), $this->cache->path($to));
                $this->assertSame($before, $this->tree(), $to);
                $this->assertNotSame('⇅ example.org', $files->statusCells()[0]->text, 'said to be only here');
            }
        }
    }

    /** @return iterable<string, array{\Closure(RemoteFilesystem, TempProject): void}> */
    public static function partingWays(): iterable
    {
        yield 'one made in it' => [static fn (RemoteFilesystem $files, TempProject $cache) => $files->dumpFile($cache->path('lib/new.md'), content: 'new')];
        yield 'one deleted in it' => [static fn (RemoteFilesystem $files, TempProject $cache) => $files->remove($cache->path('lib/a.md'))];
        yield 'one saved in the old one' => [
            static function (RemoteFilesystem $files, TempProject $cache): void {
                $files->poll();
                $files->listed($cache->path('src'));
                $files->available($cache->path('src/a.md'), static fn (): null => null);
                $files->dumpFile($cache->path('src/a.md'), content: 'worked on');
            },
        ];
    }

    public function testAFileSavedInTheOldFolderIsNotTakenByMovingTheRefusedOnesOn(): void
    {
        $files = $this->refusedFolder();
        $files->poll();
        $files->listed($this->cache->path('src'));
        $files->available($this->cache->path('src/a.md'), static fn (): null => null);
        $files->dumpFile($this->cache->path('src/a.md'), content: 'worked on');

        $files->rename($this->cache->path('lib/a.md'), $this->cache->path('y.md'));
        $this->assertSame('worked on', \file_get_contents($this->server->path('src/a.md')));
        $this->assertFileDoesNotExist($this->server->path('y.md'));
        $files->rename($this->cache->path('lib/b.md'), $this->cache->path('b.md'));
        $this->assertSame('ours b', \file_get_contents($this->server->path('b.md')), 'the one beside it is');
    }

    /** One file taken out of a refused folder leaves the two the same: the rest is moved on whole. */
    public function testARefusedFolderAFileWasMovedOutOfIsMovedOn(): void
    {
        $files = $this->refusedFolder();
        $files->rename($this->cache->path('lib/b.md'), $this->cache->path('b.md'));

        $files->rename($this->cache->path('lib'), $this->cache->path('lib2'));

        $this->assertSame(['ours a', 'ours b', 'theirs a'], [
            \file_get_contents($this->server->path('lib2/a.md')),
            \file_get_contents($this->server->path('b.md')),
            \file_get_contents($this->server->path('lib/a.md')),
        ]);
        $this->assertDirectoryDoesNotExist($this->server->path('src'));
        $this->assertSame('⇅ example.org', $files->statusCells()[0]->text);
    }

    /** A folder made in the refused one is there, in theirs: renamed and removed there. */
    /** Made in a refused folder over theirs unseen: refused, and theirs is not removed, nor moved, with the folder here. */
    public function testAFolderMadeInARefusedOneOverTheirsIsLeftThem(): void
    {
        $files = $this->refusedFolder();
        $this->server->write('lib/made/theirs.md', content: 'theirs');
        $files->mkdir($this->cache->path('lib/made'));
        $files->rename($this->cache->path('lib/made'), $this->cache->path('lib/renamed'));
        $files->remove($this->cache->path('lib/renamed'));
        $files->mkdir($this->cache->path('lib/again'));
        $this->server->write('lib/again/theirs.md', content: 'theirs');
        $files->remove($this->cache->path('lib'));

        $this->assertSame('theirs', \file_get_contents($this->server->path('lib/made/theirs.md')));
        $this->assertSame('theirs a', \file_get_contents($this->server->path('lib/a.md')));
    }

    public function testAFolderMadeInARefusedOneIsTheServers(): void
    {
        $files = $this->refusedFolder();
        $files->mkdir($this->cache->path('lib/made'));
        $this->assertDirectoryExists($this->server->path('lib/made'));
        $files->rename($this->cache->path('lib/made'), $this->cache->path('lib/renamed'));
        $this->assertDirectoryExists($this->server->path('lib/renamed'));
        $files->remove($this->cache->path('lib/renamed'));
        $this->assertDirectoryDoesNotExist($this->server->path('lib/renamed'));
        $this->assertSame('theirs a', \file_get_contents($this->server->path('lib/a.md')));
    }

    /** A move made there whose answer the link lost is refused when tried again: it was made, all the same. */
    public function testAMoveMadeWhoseAnswerWasLostIsNotTakenForRefused(): void
    {
        $files = $this->files();
        $this->lost($files, function () use ($files): void {
            $files->rename($this->cache->path('other.txt'), $this->cache->path('b.md'));
            \rename($this->server->path('other.txt'), $this->server->path('b.md')); // made there
        });

        $this->assertSame('⇅ example.org', $files->statusCells()[0]->text, 'nothing unsent');
        $files->remove($this->cache->path('b.md'));
        $this->assertFileDoesNotExist($this->server->path('b.md'));
    }

    /** Tried again and refused with the file where it was: refused — as it is where that cannot be told. */
    public function testAMoveRefusedWhenTriedAgainIsRefused(): void
    {
        foreach ([false, true] as $unlisted) {
            $this->setUp();
            $files = $this->files();
            $files->mkdir($this->cache->path('docs'));
            $files->listed($this->cache->path('dst'));
            $this->lost($files, function () use ($files, $unlisted): void {
                $files->rename($this->cache->path('dst/keep.md'), $this->cache->path('docs/a.md'));
                $this->transport->fail = $unlisted ? ['dst' => 'Permission denied'] : [];
            });
            $files->remove($this->cache->path('docs/a.md'));
            $this->assertSame('a', \file_get_contents($this->server->path('docs/a.md')));
            $this->assertSame('keep', \file_get_contents($this->server->path('dst/keep.md')));
        }
    }

    /** Refused at once with its file gone there, nothing of ours made it: refused. */
    public function testAMoveOfWhatSomeoneRemovedIsRefused(): void
    {
        $files = $this->files();
        $files->available($this->cache->path('other.txt'), static fn (): null => null);
        \unlink($this->server->path('other.txt'));
        $files->rename($this->cache->path('other.txt'), $this->cache->path('b.md'));
        $this->assertSame('⇅ example.org ⇡1', $files->statusCells()[0]->text, 'only here');
    }

    public function testACopyOntoARefusedNameIsNotWrittenOverTheirs(): void
    {
        $files = $this->refusedFile();
        $files->copy($this->cache->path('README.md'), $this->cache->path('docs/a.md')); // never fetched: copied from the server's
        $this->assertSame('a', \file_get_contents($this->server->path('docs/a.md')));
        $files->rename($this->cache->path('docs/a.md'), $this->cache->path('docs/b.md'));
        $this->assertSame('a', \file_get_contents($this->server->path('docs/a.md')));
        $this->assertSame('⇅ example.org ⇡1', $files->statusCells()[0]->text, 'the copy is only here');
    }

    /** Theirs the same as what is saved here, it is the user's own from then on — as a copy that landed is. */
    public function testWhatLandedOnARefusedNameIsTheUsers(): void
    {
        $ways = [
            'saved' => fn (RemoteFilesystem $files) => $files->dumpFile($this->cache->path('docs/a.md'), content: 'a'),
            'copied' => function (RemoteFilesystem $files): void {
                \unlink($this->server->path('docs/a.md')); // theirs went meanwhile
                $files->copy($this->cache->path('README.md'), $this->cache->path('docs/a.md'));
            },
        ];
        foreach ($ways as $how => $way) {
            $this->setUp();
            $files = $this->refusedFile();
            $way($files);
            $this->assertSame('⇅ example.org', $files->statusCells()[0]->text, $how);
            $this->assertFileExists($this->server->path('docs/a.md'));
            $files->remove($this->cache->path('docs/a.md'));
            $this->assertFileDoesNotExist($this->server->path('docs/a.md'), $how);
        }
    }

    public function testAFolderTheServerRefusedToMakeInARefusedOneIsNotItsOwn(): void
    {
        $files = $this->refusedFolder();
        $this->server->write('lib/made', content: 'theirs');
        $this->transport->fail['lib/made'] = 'File exists';
        $files->mkdir($this->cache->path('lib/made'));
        $files->remove($this->cache->path('lib/made'));
        $this->assertSame('theirs', \file_get_contents($this->server->path('lib/made')));
    }

    public function testAFileMovedInOntoARefusedNameIsNotWrittenOverTheirs(): void
    {
        $files = $this->refusedFile();
        $outside = new TempProject(['x.md' => 'from outside']);

        $files->rename($outside->path('x.md'), $this->cache->path('docs/a.md'), overwrite: true);

        $this->assertSame('a', \file_get_contents($this->server->path('docs/a.md')));
        $this->assertSame('⇅ example.org ⇡1', $files->statusCells()[0]->text, 'only here');
    }

    /**
     * A folder holding a refused name holds someone else's file there, never
     * shown here: neither removed with it nor replaced with it — until a
     * listing showed it.
     */
    public function testAFolderHoldingARefusedNameIsNotRemovedWithWhatWasNeverShown(): void
    {
        foreach (['held', 'removed', 'moved on'] as $how) {
            $this->setUp();
            $files = $this->refusedFile();
            'removed' === $how ? $files->remove($this->cache->path('docs/a.md')) : null;
            'moved on' === $how ? $files->rename($this->cache->path('docs/a.md'), $this->cache->path('b.md')) : null;
            $files->listed($this->cache->path('dst'));
            $files->rename($this->cache->path('dst'), $this->cache->path('docs'), overwrite: true);
            $this->assertSame('a', \file_get_contents($this->server->path('docs/a.md')), $how.': not replaced');
            $this->assertSame('keep', \file_get_contents($this->server->path('dst/keep.md')), $how);

            $this->setUp();
            $files = $this->refusedFile();
            'removed' === $how ? $files->remove($this->cache->path('docs/a.md')) : null;
            'moved on' === $how ? $files->rename($this->cache->path('docs/a.md'), $this->cache->path('b.md')) : null;
            $files->remove($this->cache->path('docs'));
            $this->assertSame('a', \file_get_contents($this->server->path('docs/a.md')), $how.': not removed');

            $this->show($files, 'docs');
            $this->assertFileExists($this->cache->path('docs/a.md'), 'theirs, shown');
            $files->remove($this->cache->path('docs'));
            $this->assertDirectoryDoesNotExist($this->server->path('docs'), 'seen, and removed');
        }
    }

    /** Refused once for it, the folder is shown again as it is there: removed then, whatever stood at that name since. */
    public function testAFolderShownAgainIsRemoved(): void
    {
        $files = $this->refusedFile();
        \unlink($this->server->path('docs/a.md'));
        $this->server->write('docs/z.md', content: 'z');
        $files->remove($this->cache->path('docs'));
        $this->assertFileExists($this->server->path('docs/z.md'));

        $this->show($files, 'docs');
        $this->assertFileExists($this->cache->path('docs/z.md'), 'shown again');
        $files->remove($this->cache->path('docs'));
        $this->assertDirectoryDoesNotExist($this->server->path('docs'));
    }

    /** What a refused move left in its folder is there still, and the only copy there: the folder is not removed with it. */
    public function testAFolderARefusedMoveLeftItsFileInIsNotRemovedWithIt(): void
    {
        $files = $this->files();
        $files->listed($this->cache->path('dst'));
        $files->mkdir($this->cache->path('docs'));
        $files->rename($this->cache->path('dst/keep.md'), $this->cache->path('docs/a.md'));
        $files->remove($this->cache->path('dst'));
        $this->assertSame('keep', \file_get_contents($this->server->path('dst/keep.md')));
    }

    /** Its source gone while the link was down, and nothing at the new name: the first try did not make it. */
    public function testAMoveWhoseSourceWentMeanwhileIsNotTakenForMade(): void
    {
        foreach ([[], ['docs' => 'Permission denied']] as $fail) {
            $this->setUp();
            $files = $this->files();
            $files->mkdir($this->cache->path('docs'));
            $files->available($this->cache->path('other.txt'), static fn (): null => null);
            $this->lost($files, function () use ($files, $fail): void {
                $files->rename($this->cache->path('other.txt'), $this->cache->path('docs/b.md'));
                \unlink($this->server->path('other.txt')); // by someone else
                $this->transport->fail = $fail;
            });
            $this->assertSame('⇅ example.org ⇡1', $files->statusCells()[0]->text, 'kept');
        }
    }

    /** Moved back to a name the server no longer has, it is only here: kept, not taken away by the next listing. */
    public function testAMoveBackToWhatWentThereIsStillUnsent(): void
    {
        $files = $this->files();
        $files->available($this->cache->path('other.txt'), static fn (): null => null);
        \unlink($this->server->path('other.txt'));
        $files->rename($this->cache->path('other.txt'), $this->cache->path('b.md'));
        $files->rename($this->cache->path('b.md'), $this->cache->path('other.txt'));
        for ($poll = 0; $poll < 4; ++$poll) {
            $files->poll();
        }
        $this->assertSame('other', \file_get_contents($this->cache->path('other.txt')), 'the last copy');
        $this->assertSame('⇅ example.org ⇡1', $files->statusCells()[0]->text);
    }

    public function testACopyTheServerRefusedIsUnsentStillOnceItMovedOn(): void
    {
        $files = $this->refusedFile();
        $this->transport->fail['docs/a.md'] = 'Disk quota exceeded';
        $files->copy($this->cache->path('README.md'), $this->cache->path('docs/a.md'));
        $files->rename($this->cache->path('docs/a.md'), $this->cache->path('docs/b.md'));
        $this->assertSame(["# hi\n", 'other'], [\file_get_contents($this->cache->path('docs/b.md')), \file_get_contents($this->server->path('docs/b.md'))]);
        $this->assertSame('⇅ example.org ⇡1', $files->statusCells()[0]->text);
    }

    /** One moved out of a refused folder and refused again is in the old one still: the rest is not moved without it. */
    public function testARefusedFolderAFileWasRefusedOutOfIsNotMovedBackWhole(): void
    {
        $files = $this->refusedFolder();
        $this->server->write('b.md', content: 'theirs b');
        $files->rename($this->cache->path('lib/b.md'), $this->cache->path('b.md'));
        $files->rename($this->cache->path('lib'), $this->cache->path('lib2'));
        $this->assertSame('ours b', \file_get_contents($this->server->path('src/b.md')));
        $files->rename($this->cache->path('b.md'), $this->cache->path('free.md'));
        $this->assertSame('ours b', \file_get_contents($this->server->path('free.md')), 'still found');
    }

    /** Made again here where theirs may be, a folder is theirs till what is in it was listed: mkdir says yes to one there. */
    public function testAFolderMadeAgainAtARefusedNameIsNotRemovedUnlisted(): void
    {
        $files = $this->refusedFolder();
        $files->remove($this->cache->path('lib'));
        $files->mkdir($this->cache->path('lib'));
        $files->remove($this->cache->path('lib'));
        $this->assertSame('theirs a', \file_get_contents($this->server->path('lib/a.md')));

        $this->show($files, 'lib');
        $this->assertFileExists($this->cache->path('lib/a.md'), 'shown');
        $files->remove($this->cache->path('lib'));
        $this->assertDirectoryDoesNotExist($this->server->path('lib'), 'then removed');
    }

    /** Named by its parent's listing only, a folder whose removal was refused is not shown yet: refused again. */
    public function testAFolderBackUnlistedIsNotRemovedTheSecondTime(): void
    {
        $files = $this->refusedFile();
        $files->remove($this->cache->path('docs'));
        $files->listed($this->cache->dir);
        $files->poll();
        $files->poll();
        $this->assertDirectoryExists($this->cache->path('docs'), 'back');
        $files->remove($this->cache->path('docs'));
        $this->assertSame('a', \file_get_contents($this->server->path('docs/a.md')));
    }

    /** The old name back and shown, it is all the server has of what was kept here under the new one — never fetched, nowhere else. */
    public function testWhatARefusedMoveKeptHereIsNotRemovedUnderItsOldName(): void
    {
        $files = $this->refusedFolder();
        $this->show($files, 'src');
        $this->assertFileExists($this->cache->path('src/b.md'), 'shown');
        $files->remove($this->cache->path('src'));
        $this->assertSame('ours b', \file_get_contents($this->server->path('src/b.md')));
        $files->rename($this->cache->path('lib'), $this->cache->path('lib2'));
        $this->assertSame('ours b', \file_get_contents($this->server->path('lib2/b.md')));
    }

    public function testAFolderMovedInOverOneHoldingARefusedNameIsNotWrittenOverTheirs(): void
    {
        $files = $this->refusedFile();
        $outside = new TempProject(['in/a.md' => 'from outside']);
        $files->rename($outside->path('in'), $this->cache->path('docs'), overwrite: true);
        $this->assertSame('a', \file_get_contents($this->server->path('docs/a.md')));
        $this->assertNotSame('⇅ example.org', $files->statusCells()[0]->text);
    }

    /** Onto a file that was there all along, one there says nothing of who made the move. */
    public function testAMoveOverAKnownFileWhoseSourceWentIsNotTakenForMade(): void
    {
        $this->server->write('other.txt', content: 'longer than what it goes over');
        $files = $this->files();
        $files->available($this->cache->path('other.txt'), static fn (): null => null);
        $this->lost($files, function () use ($files): void {
            $files->rename($this->cache->path('other.txt'), $this->cache->path('README.md'), overwrite: true);
            \unlink($this->server->path('other.txt')); // by someone else
        });
        $this->assertSame('⇅ example.org ⇡1', $files->statusCells()[0]->text, 'kept: the last copy');
    }

    /** Only that call's connection lost — the server lists on — a move made is known by what is there: the very file. */
    public function testAMoveMadeWhoseCallFailedIsNotTakenForRefused(): void
    {
        foreach (['b.md', 'README.md'] as $to) {
            $this->setUp();
            $files = $this->files();
            $files->available($this->cache->path('other.txt'), static fn (): null => null);
            $this->transport->fail['other.txt '.$to] = 'mux_client: Broken pipe';
            \rename($this->server->path('other.txt'), $this->server->path($to)); // made there
            $files->rename($this->cache->path('other.txt'), $this->cache->path($to), overwrite: true);
            $this->assertSame('⇅ example.org', $files->statusCells()[0]->text, $to);
            $files->remove($this->cache->path($to));
            $this->assertFileDoesNotExist($this->server->path($to));
        }
    }

    /** Moved on at last, it left its old folder: that is removed as any is. */
    public function testTheFolderAFileLeftAtLastIsRemoved(): void
    {
        $files = $this->files();
        $files->listed($this->cache->path('dst'));
        $files->mkdir($this->cache->path('docs'));
        $files->rename($this->cache->path('dst/keep.md'), $this->cache->path('docs/a.md'));
        $files->rename($this->cache->path('docs/a.md'), $this->cache->path('docs/b.md'));
        $this->assertSame('keep', \file_get_contents($this->server->path('docs/b.md')));
        $files->remove($this->cache->path('dst'));
        $this->assertDirectoryDoesNotExist($this->server->path('dst'));
    }

    /** Theirs gone, as its folder's listing says: the folder hides nothing any more. */
    public function testAFolderListedWithoutTheRefusedNameIsRemoved(): void
    {
        $files = $this->refusedFile();
        $files->remove($this->cache->path('docs/a.md'));
        \unlink($this->server->path('docs/a.md'));
        $this->server->write('docs/z.md', content: 'z');
        $this->show($files, 'docs');
        $this->assertFileExists($this->cache->path('docs/z.md'), 'listed');
        $files->remove($this->cache->path('docs'));
        $this->assertDirectoryDoesNotExist($this->server->path('docs'));
    }

    /** Its answer lost, what went over a known file never fetched here is known by what is there not being what was. */
    public function testAPlaceholderMovedOverAKnownFileWhoseAnswerWasLostIsMade(): void
    {
        $this->server->write('other.txt', content: 'longer than what it goes over');
        $files = $this->files();
        $this->lost($files, function () use ($files): void {
            $files->rename($this->cache->path('other.txt'), $this->cache->path('README.md'), overwrite: true);
            \rename($this->server->path('other.txt'), $this->server->path('README.md')); // made, its answer lost
        });
        $this->assertSame('⇅ example.org', $files->statusCells()[0]->text);
    }

    /** A folder in one listed is named, not shown: what it holds is not removed with the one above. */
    public function testAFolderInOneShownIsNotRemovedUnlisted(): void
    {
        $files = $this->refusedFolder();
        $this->server->write('lib/sub/deep.md', content: 'never shown');
        $files->remove($this->cache->path('lib'));
        $this->show($files, 'lib');
        $this->assertDirectoryExists($this->cache->path('lib/sub'), 'named');
        $files->remove($this->cache->path('lib'));
        $this->assertSame('never shown', \file_get_contents($this->server->path('lib/sub/deep.md')));

        $this->show($files, 'lib');
        $this->show($files, 'lib/sub');
        $files->remove($this->cache->path('lib'));
        $this->assertDirectoryDoesNotExist($this->server->path('lib'), 'all shown');
    }

    /** Named collapsed in the tree, a folder is moved with what it holds: nothing is lost by it. */
    public function testAFolderBackUnlistedIsMoved(): void
    {
        $files = $this->refusedFolder();
        $files->listed($this->cache->dir);
        $files->poll();
        $files->poll();
        $this->assertDirectoryExists($this->cache->path('src'), 'back');
        $files->rename($this->cache->path('src'), $this->cache->path('free'));
        $this->assertSame('ours b', \file_get_contents($this->server->path('free/b.md')));
        $files->remove($this->cache->path('free'));
        $this->assertSame('ours b', \file_get_contents($this->server->path('free/b.md')), 'not shown there either');
    }

    /** The old name is all the server has of what was never fetched under the new one: nor is it written over by what comes from outside. */
    public function testAFileMovedInOverTheOldNameIsNotWrittenOverTheOnlyCopy(): void
    {
        $files = $this->refusedFolder();
        $this->show($files, 'src');
        $outside = new TempProject(['b.md' => 'from outside']);
        $files->rename($outside->path('b.md'), $this->cache->path('src/b.md'), overwrite: true);
        $this->assertSame('ours b', \file_get_contents($this->server->path('src/b.md')));
    }

    /** Moved on here while the removal of its old name waits, or never opened: that is all the server has of it still. */
    public function testTheOldNameOfWhatIsNotHereNowIsNotRemoved(): void
    {
        $files = $this->refusedFolder();
        $this->show($files, 'src');
        $this->lost($files, function () use ($files): void {
            $files->remove($this->cache->path('src/b.md'));
            $files->rename($this->cache->path('lib'), $this->cache->path('lib2'));
        });
        $this->assertSame('ours b', $this->tree()['lib2/b.md'] ?? $this->tree()['src/b.md'] ?? null, 'queued behind');

        $this->setUp();
        $this->server->write('src/b.md', content: 'ours b');
        $files = $this->files();
        $this->server->write('lib/a.md', content: 'theirs a');
        $files->rename($this->cache->path('src'), $this->cache->path('lib'));
        $this->show($files, 'src');
        $files->remove($this->cache->path('src/b.md'));
        $this->assertSame('ours b', \file_get_contents($this->server->path('src/b.md')), 'never opened');
    }

    /** The old folder's marks go with it: one made anew at its name is the user's. */
    public function testAFolderMadeWhereTheOldOneWasIsRemoved(): void
    {
        $files = $this->refusedFolder();
        $this->show($files, 'src');
        $files->remove($this->cache->path('src'));
        $files->rename($this->cache->path('lib'), $this->cache->path('lib2'));
        $this->assertDirectoryDoesNotExist($this->server->path('src'), 'went on');
        $files->mkdir($this->cache->path('src'));
        $files->remove($this->cache->path('src'));
        $this->assertDirectoryDoesNotExist($this->server->path('src'));
    }

    /** Refused a second time, a folder shown in between is whole still. */
    public function testAFolderRefusedTwiceIsMovedOnWhole(): void
    {
        $files = $this->refusedFolder();
        $files->remove($this->cache->path('lib'));
        $this->show($files, 'src');
        $this->server->write('taken/t.md', content: 'theirs');
        $files->rename($this->cache->path('src'), $this->cache->path('taken'));
        $files->rename($this->cache->path('taken'), $this->cache->path('free'));
        $this->assertSame('ours b', \file_get_contents($this->server->path('free/b.md')));
    }

    /** $folder shown as the tree shows one opened: its parent's listing, then its own. */
    private function show(RemoteFilesystem $files, string $folder): void
    {
        foreach ([$this->cache->dir, $this->cache->path($folder)] as $path) {
            for ($poll = 0; $poll < 6; ++$poll) {
                \is_dir($path) ? $files->listed($path) : null;
                $files->poll();
            }
        }
    }

    /** A removal whose link was lost is sent once it is back, also of a file saved in a refused folder. */
    public function testARemovalInARefusedFolderIsTriedAgain(): void
    {
        $files = $this->refusedFolder();
        $files->dumpFile($this->cache->path('lib/new.md'), content: 'new');
        $this->assertFileExists($this->server->path('lib/new.md'));

        $this->lost($files, fn () => $files->remove($this->cache->path('lib/new.md')));

        $this->assertFileDoesNotExist($this->server->path('lib/new.md'));
    }

    /**
     * What a refused move left is told the next session too: the index, read
     * back, calls the new name ours, and nothing is listed yet: nothing is
     * done to what is there.
     *
     * @param \Closure(RemoteFilesystem, TempProject): void $then
     * @param array<string, string|null>                    $left path there => its text, null for none
     */
    #[DataProvider('followingARestart')]
    public function testARefusedMoveIsRememberedTheNextSession(string $refused, \Closure $then, array $left): void
    {
        'folder' === $refused ? $this->refusedFolder() : $this->refusedFile();

        $then($this->transport->filesystem($this->cache->dir), $this->cache);

        foreach ($left as $path => $text) {
            $this->assertSame($text, \is_file($this->server->path($path)) ? \file_get_contents($this->server->path($path)) : null, $path);
        }
    }

    /** @return iterable<string, array{string, \Closure(RemoteFilesystem, TempProject): void, array<string, string|null>}> */
    public static function followingARestart(): iterable
    {
        yield 'the file removed' => [
            'file',
            static fn (RemoteFilesystem $files, TempProject $cache) => $files->remove($cache->path('docs/a.md')),
            ['docs/a.md' => 'a', 'other.txt' => 'other'],
        ];
        yield 'the file renamed' => [
            'file',
            static fn (RemoteFilesystem $files, TempProject $cache) => $files->rename($cache->path('docs/a.md'), $cache->path('docs/b.md')),
            ['docs/a.md' => 'a', 'docs/b.md' => null, 'other.txt' => 'other'],
        ];
        yield 'another moved over it' => [
            'file',
            static fn (RemoteFilesystem $files, TempProject $cache) => $files->rename($cache->path('README.md'), $cache->path('docs/a.md'), overwrite: true),
            ['docs/a.md' => 'a', 'README.md' => "# hi\n"],
        ];
        yield 'the folder removed' => [
            'folder',
            static fn (RemoteFilesystem $files, TempProject $cache) => $files->remove($cache->path('lib')),
            ['lib/a.md' => 'theirs a', 'src/a.md' => 'ours a'],
        ];
        yield 'the folder renamed' => [
            'folder',
            static fn (RemoteFilesystem $files, TempProject $cache) => $files->rename($cache->path('lib'), $cache->path('lib2')),
            ['lib/a.md' => 'theirs a', 'lib2/a.md' => null, 'src/a.md' => 'ours a'],
        ];
        yield 'a file in the folder removed' => [
            'folder',
            static fn (RemoteFilesystem $files, TempProject $cache) => $files->remove($cache->path('lib/a.md')),
            ['lib/a.md' => 'theirs a', 'src/a.md' => 'ours a'],
        ];
    }

    /** Out of reach as the session begins, what was removed is sent once it is back: no listing said meanwhile whose it is. */
    public function testARefusedMoveIsRememberedWhereTheNextSessionBeginsOutOfReach(): void
    {
        $this->refusedFile();
        $files = $this->transport->filesystem($this->cache->dir);

        $this->lost($files, fn () => $files->remove($this->cache->path('docs/a.md')));

        $this->assertSame('a', \file_get_contents($this->server->path('docs/a.md')));
    }

    /** The next session shows what the server has at both names — a folder in it only once it is opened — and then remembers nothing. */
    #[DataProvider('betweenTheSessions')]
    public function testTheNextSessionShowsBothNamesOfARefusedFolderAsTheServerHasThem(string $between): void
    {
        $this->server->write('src/sub/in.md', content: 'ours in');
        $files = $this->refusedFolder();
        $this->server->write('lib/c.md', content: 'theirs c');
        $this->server->write('lib/sub/d.md', content: 'theirs d');
        match ($between) {
            'the folder went here' => new Filesystem()->remove($this->cache->path('lib')),
            'a make of the old name not sent' => [$this->transport->down = 'Broken pipe', $files->mkdir($this->cache->path('src'))],
            'a search hit in the old one' => $files->found(['src/a.md'], $files->changes()),
            default => null,
        };
        $files->close();
        $this->transport->down = null;

        $files = $this->transport->filesystem($this->cache->dir);
        $this->assertSame((int) ('a make of the old name not sent' === $between), $files->pending(), 'that make kept, asked again');
        $this->show($files, 'lib');
        $this->assertSame(['a.md', 'c.md', 'sub'], RemotePaths::names($this->cache->path('lib')));
        $files->remove($this->cache->path('lib/sub'));
        $this->assertFileExists($this->server->path('lib/sub/d.md'), 'theirs, never shown');
        $this->show($files, 'lib');
        $this->show($files, 'lib/sub');
        $this->show($files, 'src');
        $this->show($files, 'src/sub');
        $this->assertSame(['a.md', 'b.md', 'sub'], RemotePaths::names($this->cache->path('src')));
        $this->assertFileDoesNotExist($this->cache->path('.porta/remote-refused-moves.json'), 'nothing left to remember');

        $files->remove($this->cache->path('lib/sub'));
        $this->assertDirectoryDoesNotExist($this->server->path('lib/sub'), 'shown, and removed by the user');
        $files->rename($this->cache->path('src'), $this->cache->path('lib2'));
        $this->assertSame('ours in', \file_get_contents($this->server->path('lib2/sub/in.md')));
        $this->assertSame('theirs c', \file_get_contents($this->server->path('lib/c.md')));
    }

    /** @return iterable<string, array{string}> */
    public static function betweenTheSessions(): iterable
    {
        yield 'nothing' => ['nothing'];
        yield 'the folder went here' => ['the folder went here'];
        yield 'a make of the old name not sent' => ['a make of the old name not sent'];
        yield 'a search hit in the old one' => ['a search hit in the old one'];
    }

    /** Made there by someone after it was refused, the next session shows it as it is. */
    public function testARefusedMoveSomeoneMadeIsTheServersTheNextSession(): void
    {
        $this->server->write('src/a.md', content: 'ours a');
        $files = $this->files();
        $files->listed($this->cache->path('src'));
        $this->transport->fail['src lib'] = 'Permission denied';
        $files->rename($this->cache->path('src'), $this->cache->path('lib'));
        \rename($this->server->path('src'), $this->server->path('lib'));
        $this->server->write('lib/new.md', content: 'new');

        $files = $this->transport->filesystem($this->cache->dir);
        $this->show($files, 'lib');

        $this->assertSame(['a.md', 'new.md'], RemotePaths::names($this->cache->path('lib')));
        $this->assertSame(0, $files->pending());
        $this->assertFileDoesNotExist($this->cache->path('.porta/remote-refused-moves.json'));
    }

    /** Made by its first try, its answer lost: the listing that says the link is back lacks the old name, and the move is not taken for refused. */
    public function testARefusedFileMovedOnWhoseAnswerWasLostIsMade(): void
    {
        $files = $this->refusedFile();

        $this->lost($files, function () use ($files): void {
            $files->rename($this->cache->path('docs/a.md'), $this->cache->path('docs/b.md'));
            \rename($this->server->path('other.txt'), $this->server->path('docs/b.md'));
        });

        $this->assertSame(0, $files->pending());
        $this->assertSame('a', \file_get_contents($this->server->path('docs/a.md')));
    }

    /** What is kept here is not theirs, made there at its name once the old one went. */
    public function testAFolderSomeoneMadeAtAKeptNameIsNotRemoved(): void
    {
        $this->server->write('src/a.md', content: 'ours a');
        $files = $this->files();
        $files->listed($this->cache->path('src'));
        $this->transport->fail['src lib'] = 'Permission denied';
        $files->rename($this->cache->path('src'), $this->cache->path('lib'));
        new Filesystem()->remove($this->server->path('src'));
        $this->show($files, 'README.md');
        $this->server->write('lib/theirs.md', content: 'theirs');
        $this->show($files, 'README.md');

        $files->remove($this->cache->path('lib'));

        $this->assertFileExists($this->server->path('lib/theirs.md'));
    }

    /** A refresh tried again with the save it is older than, and answered after that save was refused, does not write over it. */
    public function testARefreshAnsweredAfterARefusedSaveLeavesWhatWasSaved(): void
    {
        $files = $this->files();
        $files->available($this->cache->path('README.md'), static fn (): null => null);
        $files->poll(); // the walk's composer.json
        $this->server->write('README.md', content: 'their newer text');
        $this->transport->hold = true;
        $this->transport->calls = [];
        $answered = [];
        // The held answer of the first call $call (or the last such) not answered yet.
        $answer = function (string $call, string $which = 'first') use (&$answered): void {
            $waiting = \array_diff_key($this->transport->calls, $answered);
            $these = \array_keys($waiting, $call, strict: true);
            $this->assertNotSame([], $these, $call.' in '.\implode(', ', $waiting));
            $at = 'last' === $which ? \array_last($these) : $these[0];
            $answered[$at] = true;
            $held = \array_search($at, \array_keys($waiting), strict: true);
            \array_splice($this->transport->held, offset: (int) $held, length: 1)[0]();
        };
        $files->poll();
        $this->transport->fail['README.md'] = 'Broken pipe';
        $answer('list '); // theirs is newer: asked for
        $this->transport->down = 'Broken pipe';
        $answer('fetch README.md');
        $answer('list '); // the link is lost: it waits
        $files->dumpFile($this->cache->path('README.md'), content: 'my edit');
        $answer('put README.md'); // lost too
        $this->transport->down = null;
        $files->reconnect();
        $answer('list '); // back: both are sent again
        $answer('put README.md'); // a conflict, checked
        $answer('fetch README.md', which: 'last');
        $this->assertSame(1, $files->pending(), 'refused');

        $answer('fetch README.md');

        $this->assertSame('my edit', \file_get_contents($this->cache->path('README.md')));
        $this->assertSame(1, $files->pending());
    }

    /**
     * The next session, a folder listed by name only: what the index knew in
     * it is not theirs to remove or move over — opened, it is theirs, and
     * shown — and the folder is renamed with what it holds.
     */
    public function testWhatIsInAFolderThereByNameOnlyTheNextSession(): void
    {
        $this->refusedFolder();
        $this->server->write('lib/b.md', content: 'theirs b');
        $files = $this->transport->filesystem($this->cache->dir);
        $files->listed($this->cache->dir);

        $files->remove($this->cache->path('lib/b.md'));
        $this->assertSame('theirs b', \file_get_contents($this->server->path('lib/b.md')), 'not shown');
        $this->transport->fail['lib/a.md'] = 'Permission denied';
        $files->available($this->cache->path('lib/a.md'), static fn (): null => null);
        $files->rename($this->cache->path('README.md'), $this->cache->path('lib/a.md'), overwrite: true);
        $this->assertSame('theirs a', \file_get_contents($this->server->path('lib/a.md')), 'not shown, its fetch refused');

        $this->setUp();
        $this->refusedFolder();
        $files = $this->transport->filesystem($this->cache->dir);
        $files->listed($this->cache->dir);
        $files->available($this->cache->path('lib/a.md'), static fn (): null => null);
        $this->assertSame('theirs a', \file_get_contents($this->cache->path('lib/a.md')));
        $files->dumpFile($this->cache->path('lib/a.md'), content: 'edited');
        $this->assertSame('edited', \file_get_contents($this->server->path('lib/a.md')), 'no conflict');
        $files->remove($this->cache->path('lib/a.md'));
        $this->assertFileDoesNotExist($this->server->path('lib/a.md'), 'shown');

        $this->setUp();
        $this->server->write('src/sub/in.md', content: 'ours in');
        $this->refusedFolder();
        $this->server->write('lib/sub/d.md', content: 'theirs d');
        $files = $this->transport->filesystem($this->cache->dir);
        $files->listed($this->cache->dir);
        $files->listed($this->cache->path('lib'));
        $files->rename($this->cache->path('lib/sub'), $this->cache->path('lib/sub2'));
        $this->assertSame(0, $files->pending());
        $this->assertSame('theirs d', \file_get_contents($this->server->path('lib/sub2/d.md')));
    }

    /** What is kept here from a folder not shown opens as ours, not as what someone has at its name here. */
    public function testAFileKeptFromAFolderNotShownIsNotOpenedAsTheirs(): void
    {
        $this->server->write('src/sub/in.md', content: 'ours in');
        $files = $this->files();
        $files->listed($this->cache->path('src'));
        $files->listed($this->cache->path('src/sub'));
        $this->server->write('lib/sub/in.md', content: 'lib in');
        $files->rename($this->cache->path('src'), $this->cache->path('lib'));
        $files = $this->transport->filesystem($this->cache->dir);
        $files->listed($this->cache->dir);
        $files->listed($this->cache->path('lib'));
        $this->server->write('lib2/sub/in.md', content: 'a third one');
        $files->rename($this->cache->path('lib'), $this->cache->path('lib2'));

        $files->available($this->cache->path('lib2/sub/in.md'), static fn (): null => null);

        $this->assertSame('lib in', \file_get_contents($this->cache->path('lib2/sub/in.md')));
        $files->remove($this->cache->path('lib2/sub/in.md'));
        $this->assertFileExists($this->server->path('lib2/sub/in.md'));
    }

    /** One name that cannot be written here keeps its folder from being shown, not what landed in it. */
    public function testWhatLandedInAFolderNeverAllWrittenHereIsTheUsers(): void
    {
        $this->refusedFolder();
        $this->server->write('lib/x/y.md', content: 'y');
        \symlink('/nowhere', $this->cache->path('lib/x'));
        $files = $this->transport->filesystem($this->cache->dir);
        $this->show($files, 'lib');
        $files->available($this->cache->path('lib/a.md'), static fn (): null => null);

        foreach (['first', 'second', 'third'] as $text) {
            $files->dumpFile($this->cache->path('lib/a.md'), $text);
            $this->assertSame($text, \file_get_contents($this->server->path('lib/a.md')));
            $this->show($files, 'lib');
        }
        $files->remove($this->cache->path('lib/a.md'));
        $this->assertFileDoesNotExist($this->server->path('lib/a.md'));
    }

    /** A folder of theirs not shown made a file there: nothing in it is to be shown, and the file is removed as any. */
    public function testAFolderHoldingOneNotShownMadeAFileIsRemoved(): void
    {
        $this->refusedFolder();
        $this->server->write('lib/sub/d.md', content: 'theirs d');
        $files = $this->transport->filesystem($this->cache->dir);
        $this->show($files, 'lib');
        new Filesystem()->remove($this->server->path('lib'));
        $this->server->write('lib', content: 'a file');
        $this->show($files, 'README.md');
        $this->assertFileExists($this->cache->path('lib'));

        $files->remove($this->cache->path('lib'));

        $this->assertFileDoesNotExist($this->server->path('lib'));
    }

    /**
     * The old name made again here may be another folder: not moved in place
     * of what is kept, whose files would go with the next listing. File by
     * file, what the server has still is moved.
     */
    #[DataProvider('oldNamesMadeAgain')]
    public function testAFolderMadeWhereTheOldOneWasIsNotMovedForTheKeptOne(string $seen, string $made): void
    {
        $this->server->write('src/sub/in.md', content: 'ours in');
        $files = $this->refusedFolder();
        $files->available($this->cache->path('lib/a.md'), static fn (): null => null);
        'seen gone' === $seen ? $this->show($files, 'src') : null;
        new Filesystem()->remove($this->server->path('src'));
        'seen gone' === $seen ? $this->show($files, 'README.md') : null;
        $files->mkdir($this->cache->path($made));

        $files->rename($this->cache->path('lib'), $this->cache->path('lib2'));
        $this->show($files, 'lib2');

        $this->assertSame('ours a', \file_get_contents($this->cache->path('lib2/a.md')));
        $this->assertDirectoryExists($this->server->path('src'));
        $this->assertSame(1, $files->pending(), 'only here, and said so');

        $this->server->write('src/b.md', content: 'ours b');
        $files->rename($this->cache->path('lib2/b.md'), $this->cache->path('b.md'));
        $this->assertSame('ours b', \file_get_contents($this->server->path('b.md')));
    }

    /** @return iterable<string, array{string, string}> */
    public static function oldNamesMadeAgain(): iterable
    {
        yield 'seen gone, then made' => ['seen gone', 'src'];
        yield 'made' => ['not seen', 'src'];
        yield 'a folder in it made' => ['not seen', 'src/sub'];
    }

    /** Never opened, a file whose move was refused opens: its content comes from its old name. */
    public function testAPlaceholderWhoseMoveWasRefusedOpens(): void
    {
        $files = $this->files();
        $files->mkdir($this->cache->path('docs'));
        $files->rename($this->cache->path('other.txt'), $this->cache->path('docs/a.md'));
        $opened = false;

        $files->available($this->cache->path('docs/a.md'), static function () use (&$opened): void {
            $opened = true;
        });

        $this->assertTrue($opened);
        $this->assertSame('other', \file_get_contents($this->cache->path('docs/a.md')));
        $this->assertSame(1, $files->pending(), 'not there by this name still');
        $files->rename($this->cache->path('docs/a.md'), $this->cache->path('docs/b.md'));
        $this->assertSame(['a', 'other'], [\file_get_contents($this->server->path('docs/a.md')), \file_get_contents($this->server->path('docs/b.md'))]);
    }

    /** Asked for while its move is on its way, what comes is never theirs: not yet, or ours once the move was refused. */
    public function testAPlaceholderAskedForBeforeItsMoveIsRefusedIsNotOpenedAsTheirs(): void
    {
        foreach (['the move first' => 'other', 'the fetch first' => ''] as $order => $text) {
            $this->setUp();
            $files = $this->files();
            $files->mkdir($this->cache->path('docs'));
            $this->transport->hold = true;
            $files->rename($this->cache->path('other.txt'), $this->cache->path('docs/a.md'));
            $files->available($this->cache->path('docs/a.md'), static fn (): null => null);
            $this->assertCount(2, $this->transport->held);
            'the fetch first' === $order ? ($this->transport->held = \array_reverse($this->transport->held)) : null;

            $this->transport->release();

            $this->assertSame($text, \file_get_contents($this->cache->path('docs/a.md')), $order);
            $this->assertSame('a', \file_get_contents($this->server->path('docs/a.md')), $order);
        }
    }

    /** Gone from here between the sessions, nothing of it is unsent: theirs lands, and is theirs to remove. */
    public function testARefusedFileGoneBetweenTheSessionsIsTheirsOnceListed(): void
    {
        $this->refusedFile();
        \unlink($this->cache->path('docs/a.md'));

        $files = $this->transport->filesystem($this->cache->dir);
        $this->assertSame(0, $files->pending());
        $files->listed($this->cache->dir);
        $files->listed($this->cache->path('docs'));
        $this->assertFileExists($this->cache->path('docs/a.md'));
        $this->assertFileDoesNotExist($this->cache->path('.porta/remote-refused-moves.json'));
        $files->remove($this->cache->path('docs/a.md'));
        $this->assertFileDoesNotExist($this->server->path('docs/a.md'));
    }

    /** $while with the link down, then up again: what was asked is tried again. */
    private function lost(RemoteFilesystem $files, \Closure $while): void
    {
        $this->transport->down = 'Broken pipe';
        $while();
        $this->transport->down = null;
        $files->reconnect();
    }

    /** other.txt moved onto docs/a.md, which is theirs: refused. */
    private function refusedFile(): RemoteFilesystem
    {
        $files = $this->files();
        $files->mkdir($this->cache->path('docs'));
        $files->available($this->cache->path('other.txt'), static fn (): null => null);
        $files->rename($this->cache->path('other.txt'), $this->cache->path('docs/a.md'));

        return $files;
    }

    /** src/ moved onto lib/, which is theirs: refused. */
    private function refusedFolder(): RemoteFilesystem
    {
        $this->server->write('src/a.md', content: 'ours a');
        $this->server->write('src/b.md', content: 'ours b');
        $files = $this->files();
        $files->listed($this->cache->path('src'));
        $this->server->write('lib/a.md', content: 'theirs a');
        $files->rename($this->cache->path('src'), $this->cache->path('lib'));

        return $files;
    }

    /** @return array<string, string> every file on the server => its text */
    private function tree(): array
    {
        $tree = [];
        foreach (['src', 'lib', 'lib2'] as $folder) {
            foreach (\is_dir($this->server->path($folder)) ? RemotePaths::names($this->server->path($folder)) : [] as $name) {
                $tree[$folder.'/'.$name] = (string) \file_get_contents($this->server->path($folder.'/'.$name));
            }
        }

        return $tree;
    }
}
