<?php

declare(strict_types=1);

namespace Porta\Tests\Unit\Filesystem;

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
}
