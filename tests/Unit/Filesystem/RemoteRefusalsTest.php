<?php

declare(strict_types=1);

namespace Porta\Tests\Unit\Filesystem;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Porta\Filesystem\RemoteFilesystem;
use Porta\Filesystem\RemoteStamp;
use Porta\Tests\Support\FakeRemoteTransport;
use Porta\Tests\Support\PumpsLoop;
use Porta\Tests\Support\StatusReads;
use Porta\Tests\Support\TempProject;
use Porta\Widget\StatusBarWidget;
use Symfony\Component\Filesystem\Exception\IOException;
use Symfony\Component\Filesystem\Filesystem;

/**
 * What the server refused of a file — the upload kept unsent, the next save
 * to overwrite — belongs to the file: a rename carries it, and a remove, or a
 * rename over it, takes it away.
 */
final class RemoteRefusalsTest extends TestCase
{
    use PumpsLoop;
    use StatusReads;

    /** Held for the test's length: dropped, a TempProject deletes its tree. */
    private TempProject $server;
    private TempProject $cache;
    private FakeRemoteTransport $transport;

    protected function setUp(): void
    {
        $this->server = new TempProject(['README.md' => "# hi\n", 'empty.txt' => '', 'other.txt' => 'other', '0' => 'zero', 'docs/a.md' => 'a', 'dst/keep.md' => 'keep', 'dst/sub/s.md' => 'sub']);
        $this->cache = new TempProject();
        $this->transport = new FakeRemoteTransport($this->server->dir);
    }

    public function testWhatWasRefusedFollowsARenameAndGoesWithARemove(): void
    {
        $files = $this->transport->filesystem($this->cache->dir);
        $files->listed($this->cache->dir);
        $files->available($this->cache->path('README.md'), static fn (): null => null);
        $this->server->write('README.md', content: "# someone else, longer\n");
        $files->dumpFile($this->cache->path('README.md'), content: 'mine');

        $files->rename($this->cache->path('README.md'), $this->cache->path('READ.md'));
        $files->dumpFile($this->cache->path('READ.md'), content: 'mine, again');

        $this->assertSame('mine, again', \file_get_contents($this->server->path('READ.md')), 'saved again, under its new name: overwritten');
        $this->assertSame('⇅ example.org', $files->statusCells()[0]->text, 'nothing left unsent');

        $this->server->write('READ.md', content: "# theirs again, longer\n");
        $files->dumpFile($this->cache->path('READ.md'), content: 'refused');
        $this->assertSame('⇅ example.org ⇡1', $files->statusCells()[0]->text);
        $files->remove($this->cache->path('READ.md'));

        $this->assertSame('⇅ example.org', $files->statusCells()[0]->text, 'removed: what was refused of it went too');
        $this->assertFileDoesNotExist($this->server->path('READ.md'));
        // Made again on the server, fetched, then changed there: a save over it is a conflict again.
        $this->server->write('READ.md', content: 'made again there');
        $files->poll();
        $files->available($this->cache->path('READ.md'), static fn (): null => null);
        $this->server->write('READ.md', content: 'and changed there, longer');
        $files->dumpFile($this->cache->path('READ.md'), content: 'mine, new');
        $this->assertSame('and changed there, longer', \file_get_contents($this->server->path('READ.md')), 'not the old file\'s overwrite');
    }

    public function testWhatWasRefusedAtATargetGoesWhenARenameReplacesIt(): void
    {
        $files = $this->transport->filesystem($this->cache->dir);
        $files->listed($this->cache->dir);
        $files->available($this->cache->path('README.md'), static fn (): null => null);
        $this->server->write('README.md', content: "# someone else, longer\n");
        $files->dumpFile($this->cache->path('README.md'), content: 'mine'); // refused: unsent, the next save forced
        $this->assertSame('⇅ example.org ⇡1', $files->statusCells()[0]->text);

        $files->rename($this->cache->path('empty.txt'), $this->cache->path('README.md'), overwrite: true);

        $this->assertSame('⇅ example.org', $files->statusCells()[0]->text, 'what was refused there is not what is there now');
        $this->server->write('README.md', content: 'changed there since, longer');
        $files->dumpFile($this->cache->path('README.md'), content: 'mine, over the empty one');
        $this->assertSame('changed there since, longer', \file_get_contents($this->server->path('README.md')), 'a conflict again, not the old overwrite');
    }

    public function testAConflictFoundAfterItsFileWentIsSaidNotKept(): void
    {
        $status = new StatusBarWidget();
        $files = $this->inConflict($status);
        $files->remove($this->cache->path('README.md')); // while it is

        $this->transport->release();

        $this->assertSame('⇅ example.org', $files->statusCells()[0]->text, 'nothing kept under a path that is gone');
        $this->assertSame('README.md changed on the server — save again to overwrite', $this->flashText($status), 'but said');
        $this->assertFileDoesNotExist($this->server->path('README.md'), 'and its remove went');
    }

    public function testAConflictOrARefusalFoundAfterItsFileMovedIsKeptUnderItsNewName(): void
    {
        $files = $this->inConflict(new StatusBarWidget());
        $files->rename($this->cache->path('README.md'), $this->cache->path('DOC.md')); // while it is
        $this->transport->release();

        $this->assertSame('⇅ example.org ⇡1', $files->statusCells()[0]->text, 'kept, under its new name');
        $files->dumpFile($this->cache->path('DOC.md'), content: 'mine, saved again');
        $this->assertSame('mine, saved again', \file_get_contents($this->server->path('DOC.md')), 'the next save overwrites');

        // Refused outright, then moved before the answer.
        $this->transport->hold = true;
        $this->transport->fail['DOC.md'] = 'permission denied';
        $files->dumpFile($this->cache->path('DOC.md'), content: 'refused');
        $files->rename($this->cache->path('DOC.md'), $this->cache->path('NOTES.md'));
        $this->transport->release();
        $this->assertSame('⇅ example.org ⇡1', $files->statusCells()[0]->text, 'kept, under its new name');
        $this->assertSame('refused', \file_get_contents($this->cache->path('NOTES.md')));
        $files->remove($this->cache->path('NOTES.md'));
        $this->assertSame('⇅ example.org', $files->statusCells()[0]->text, 'it was kept under NOTES.md, and went with it');
    }

    public function testASaveQueuedBehindAConflictIsNotSentOverTheirs(): void
    {
        $files = $this->inConflict(new StatusBarWidget());
        $files->dumpFile($this->cache->path('README.md'), content: 'mine, again'); // made before the conflict was said

        $this->transport->release();

        $this->assertSame("# someone else, longer\n", \file_get_contents($this->server->path('README.md')), 'theirs stays until a save made after the warning');
        $this->assertSame('⇅ example.org ⇡1', $files->statusCells()[0]->text);
    }

    public function testAConflictFoundAfterAFileWasMovedOverItsFileIsNotKept(): void
    {
        $files = $this->inConflict(new StatusBarWidget());
        $files->rename($this->cache->path('empty.txt'), $this->cache->path('README.md'), overwrite: true); // while it is

        $this->transport->release();

        $this->assertSame('⇅ example.org', $files->statusCells()[0]->text, 'what conflicted is not what is there now');
    }

    public function testAConflictAnsweredAfterARenameWasMadeIsKeptUnderTheNewName(): void
    {
        $files = $this->transport->filesystem($this->cache->dir);
        $files->listed($this->cache->dir);
        $files->available($this->cache->path('README.md'), static fn (): null => null);
        $this->server->write('README.md', content: "# someone else, longer\n");
        $this->transport->hold = true;
        $files->dumpFile($this->cache->path('README.md'), content: 'mine'); // sent, not answered
        $files->rename($this->cache->path('README.md'), $this->cache->path('DOC.md'));

        $this->transport->release();

        $this->assertSame('⇅ example.org ⇡1', $files->statusCells()[0]->text, 'kept, under its new name');
    }

    public function testAConflictOnAFileNamedZeroIsKept(): void
    {
        $files = $this->transport->filesystem($this->cache->dir);
        $files->listed($this->cache->dir);
        $files->available($this->cache->path('0'), static fn (): null => null);
        $this->server->write('0', content: 'theirs, longer');
        $files->dumpFile($this->cache->path('0'), content: 'mine');

        $this->assertSame('⇅ example.org ⇡1', $files->statusCells()[0]->text);
    }

    public function testASaveQueuedBehindAConflictThatWasNoneIsSentAgainstWhatLanded(): void
    {
        $files = $this->transport->filesystem($this->cache->dir);
        $files->listed($this->cache->dir);
        $files->available($this->cache->path('README.md'), static fn (): null => null);
        $this->server->write('README.md', content: 'mine'); // what we are about to send, there already
        $this->transport->hold = true;
        $files->dumpFile($this->cache->path('README.md'), content: 'mine');
        \array_shift($this->transport->held)(); // refused: the server's copy is looked at
        $files->dumpFile($this->cache->path('README.md'), content: 'mine, again');

        $this->transport->release();

        $this->assertSame('mine, again', \file_get_contents($this->server->path('README.md')), 'no false conflict');
        $this->assertSame('⇅ example.org', $files->statusCells()[0]->text);
    }

    public function testARemoveRefusedAfterItsFolderMovedKeepsNothing(): void
    {
        $files = $this->transport->filesystem($this->cache->dir);
        $files->listed($this->cache->dir);
        $files->listed($this->cache->path('docs'));
        $this->transport->hold = true;
        $this->transport->fail['docs/a.md'] = 'permission denied';
        $files->remove($this->cache->path('docs/a.md'));
        $files->rename($this->cache->path('docs'), $this->cache->path('guide'));

        $this->transport->release();

        $this->assertSame('⇅ example.org', $files->statusCells()[0]->text, 'nothing to send again under the new name');
    }

    public function testAFolderCopiedOverAnotherSendsWhatWasRefusedInItsOwnFilesAgain(): void
    {
        $files = $this->transport->filesystem($this->cache->dir);
        $files->listed($this->cache->dir);
        $files->listed($this->cache->path('docs'));
        $files->listed($this->cache->path('dst'));
        $files->available($this->cache->path('dst/keep.md'), static fn (): null => null);
        $files->available($this->cache->path('docs/a.md'), static fn (): null => null);
        $this->transport->fail['dst/keep.md'] = 'permission denied';
        $files->dumpFile($this->cache->path('dst/keep.md'), content: 'mine');
        $this->assertSame('⇅ example.org ⇡1', $files->statusCells()[0]->text, 'refused');

        $files->copy($this->cache->path('docs'), $this->cache->path('dst'));

        $this->assertSame('mine', \file_get_contents($this->server->path('dst/keep.md')), 'keep.md, not copied over, is sent again: its answer decides');
        $this->assertSame('⇅ example.org', $files->statusCells()[0]->text);
    }

    public function testAFolderMovedOverAnotherDropsTheSavesQueuedInIt(): void
    {
        $files = $this->transport->filesystem($this->cache->dir);
        $files->listed($this->cache->dir);
        $files->listed($this->cache->path('dst'));
        $files->available($this->cache->path('dst/keep.md'), static fn (): null => null);
        $this->transport->hold = true;
        $files->dumpFile($this->cache->path('README.md'), content: 'first'); // what goes first, held
        $files->dumpFile($this->cache->path('dst/keep.md'), content: 'queued');
        $files->rename($this->cache->path('docs'), $this->cache->path('dst'), overwrite: true);
        $this->emptyServerDst(); // the server's rename takes an empty folder only

        $this->transport->release();

        $this->assertNotContains('put dst/keep.md', $this->transport->calls, 'what it would send is no longer there');
    }

    public function testAFolderMovedInFromOutsideOverAnotherTakesWhatWasRefusedThereAway(): void
    {
        $outside = new TempProject(['docs/new.md' => 'new']);
        $files = $this->transport->filesystem($this->cache->dir);
        $files->listed($this->cache->dir);
        $files->listed($this->cache->path('dst'));
        $files->available($this->cache->path('dst/keep.md'), static fn (): null => null);
        $this->transport->fail['dst/keep.md'] = 'permission denied';
        $files->dumpFile($this->cache->path('dst/keep.md'), content: 'mine');

        $files->rename($outside->path('docs'), $this->cache->path('dst'), overwrite: true);

        $this->assertFileDoesNotExist($this->cache->path('dst/keep.md'));
        $this->assertSame('⇅ example.org', $files->statusCells()[0]->text, 'what was refused there went with it');

        $files->poll();
        $this->assertFileDoesNotExist($this->server->path('dst/keep.md'), 'what it replaced went on the server too');
        $this->assertFileDoesNotExist($this->cache->path('dst/keep.md'), 'and is not listed back');
        $this->assertSame('new', \file_get_contents($this->server->path('dst/new.md')));
    }

    public function testAFileMovedInFromOutsideOverOneBeingSavedIsNoConflict(): void
    {
        $outside = new TempProject(['x.md' => 'dragged in']);
        $files = $this->transport->filesystem($this->cache->dir);
        $files->listed($this->cache->dir);
        $files->available($this->cache->path('README.md'), static fn (): null => null);
        $this->transport->hold = true;
        $files->dumpFile($this->cache->path('README.md'), content: 'mine'); // on its way

        $files->rename($outside->path('x.md'), $this->cache->path('README.md'), overwrite: true);
        $this->transport->release();

        $this->assertSame('dragged in', \file_get_contents($this->server->path('README.md')));
        $this->assertSame('⇅ example.org', $files->statusCells()[0]->text, 'no false conflict');
    }

    public function testASaveSealedByARenameIsStillCheckedAgainstTheirs(): void
    {
        $files = $this->transport->filesystem($this->cache->dir);
        $files->listed($this->cache->dir);
        $files->available($this->cache->path('README.md'), static fn (): null => null);
        $this->transport->hold = true;
        $files->dumpFile($this->cache->path('README.md'), content: 'mine'); // on its way
        $files->dumpFile($this->cache->path('README.md'), content: 'mine, again'); // queued
        $files->rename($this->cache->path('README.md'), $this->cache->path('DOC.md'));
        $this->server->write('README.md', content: "# someone else, longer\n");

        $this->transport->release();

        $this->assertSame("# someone else, longer\n", \file_get_contents($this->server->path('DOC.md')), 'theirs is not overwritten unasked');
        $this->assertSame('⇅ example.org ⇡1', $files->statusCells()[0]->text);
    }

    public function testAFolderMovedOverAnotherTakesWhatWasKnownUnderItAway(): void
    {
        $files = $this->transport->filesystem($this->cache->dir);
        $files->listed($this->cache->dir);
        $files->listed($this->cache->path('dst'));
        $files->listed($this->cache->path('dst/sub'));
        $files->available($this->cache->path('dst/sub/s.md'), static fn (): null => null);
        $this->emptyServerDst(); // the server's rename takes an empty folder only

        $files->rename($this->cache->path('docs'), $this->cache->path('dst'), overwrite: true);
        $this->transport->calls = [];
        \array_map($files->poll(...), \range(1, 5)); // a round of the folders listed
        $files->dumpFile($this->cache->path('dst/sub/s.md'), content: 'new');

        $this->assertSame('new', \file_get_contents($this->server->path('dst/sub/s.md')), 'a new file: no stamp of what was there to check');
        $this->assertSame('⇅ example.org', $files->statusCells()[0]->text);
        $this->assertNotContains('list dst/sub', $this->transport->calls, 'what was listed there went with it');
    }

    public function testACopyRefusedAfterItMovedIsNamedWhereItIsNow(): void
    {
        $status = new StatusBarWidget();
        $files = $this->transport->filesystem($this->cache->dir, $status);
        $this->server->write('copy.txt', content: 'old'); // so the rename after it goes
        $files->listed($this->cache->dir);
        $this->transport->hold = true;
        $files->dumpFile($this->cache->path('README.md'), content: 'first');
        $files->copy($this->cache->path('other.txt'), $this->cache->path('copy.txt'));
        $files->rename($this->cache->path('copy.txt'), $this->cache->path('moved.txt'));
        $this->transport->fail['copy.txt'] = 'quota exceeded';

        $this->transport->release();

        $this->assertSame('Cannot change moved.txt on the server: quota exceeded', $this->flashText($status));
    }

    public function testACopyOverASavedFileLandsUnderTheSaveMadeSince(): void
    {
        $files = $this->transport->filesystem($this->cache->dir);
        $files->listed($this->cache->dir);
        $files->available($this->cache->path('README.md'), static fn (): null => null);
        $this->transport->hold = true;
        $files->dumpFile($this->cache->path('README.md'), content: 'one'); // on its way
        $files->copy($this->cache->path('other.txt'), $this->cache->path('README.md'));
        $files->dumpFile($this->cache->path('README.md'), content: 'mine'); // after the copy was asked

        $this->transport->release();

        $this->assertSame('mine', \file_get_contents($this->cache->path('README.md')), 'not the copy over the save');
        $this->assertSame('mine', \file_get_contents($this->server->path('README.md')));
        $this->assertSame('⇅ example.org', $files->statusCells()[0]->text, 'checked against the copy\'s stamp: no false conflict');
    }

    public function testACopyDoesNotLandOverASaveThatMovedSince(): void
    {
        $files = $this->transport->filesystem($this->cache->dir);
        $files->listed($this->cache->dir);
        $this->transport->hold = true;
        $files->dumpFile($this->cache->path('README.md'), content: 'first'); // what goes first, held
        $files->copy($this->cache->path('other.txt'), $this->cache->path('copy.txt'));
        $files->dumpFile($this->cache->path('copy.txt'), content: 'mine');
        $files->rename($this->cache->path('copy.txt'), $this->cache->path('moved.txt'));

        $this->transport->release();

        $this->assertSame('mine', \file_get_contents($this->cache->path('moved.txt')), 'the save moved with it');
    }

    public function testACopyOfAPlaceholderGoesAfterTheUploadQueuedThereAndBeforeTheNextSave(): void
    {
        $files = $this->transport->filesystem($this->cache->dir);
        $files->listed($this->cache->dir);
        $files->available($this->cache->path('README.md'), static fn (): null => null);
        $this->transport->hold = true;
        $files->dumpFile($this->cache->path('empty.txt'), content: 'first'); // what goes first, held
        $files->dumpFile($this->cache->path('README.md'), content: 'one'); // queued, not started
        $files->copy($this->cache->path('other.txt'), $this->cache->path('README.md'));
        $files->dumpFile($this->cache->path('README.md'), content: 'mine');

        $this->transport->release();

        $this->assertSame('mine', \file_get_contents($this->server->path('README.md')), 'the last save is the last word');
        $this->assertSame('mine', \file_get_contents($this->cache->path('README.md')));
        $this->assertCount(
            3,
            \array_keys($this->transport->calls, 'put README.md', strict: true),
            'what was queued, the copy of a placeholder over it, then the save: refused, the copy would not take the queued one with it',
        );
    }

    public function testACopyOfWhatIsHereDropsTheUploadQueuedThere(): void
    {
        $files = $this->transport->filesystem($this->cache->dir);
        $files->listed($this->cache->dir);
        $files->available($this->cache->path('README.md'), static fn (): null => null);
        $files->available($this->cache->path('other.txt'), static fn (): null => null); // here: its bytes are sent
        $this->transport->hold = true;
        $files->dumpFile($this->cache->path('empty.txt'), content: 'first'); // what goes first, held
        $files->dumpFile($this->cache->path('README.md'), content: 'one'); // queued, not started
        $files->copy($this->cache->path('other.txt'), $this->cache->path('README.md'));

        $this->transport->release();

        $this->assertSame('other', \file_get_contents($this->server->path('README.md')));
        $this->assertCount(1, \array_keys($this->transport->calls, 'put README.md', strict: true), 'the copy alone: what was queued before it is dropped');
    }

    public function testACopyMovedOverAPathSavedBeforeLandsThere(): void
    {
        $files = $this->transport->filesystem($this->cache->dir);
        $files->listed($this->cache->dir);
        $this->transport->hold = true;
        $files->dumpFile($this->cache->path('README.md'), content: 'first'); // what goes first, held
        $files->copy($this->cache->path('other.txt'), $this->cache->path('copy.txt'));
        $files->dumpFile($this->cache->path('t.txt'), content: 't');
        $files->rename($this->cache->path('copy.txt'), $this->cache->path('t.txt'), overwrite: true);

        $this->transport->release();

        $this->assertSame('other', \file_get_contents($this->cache->path('t.txt')), 'the save there went with what it was moved over');

        // Saved, then removed, then a copy moved there.
        $this->transport->hold = true;
        $files->dumpFile($this->cache->path('README.md'), content: 'first again');
        $files->copy($this->cache->path('other.txt'), $this->cache->path('copy2.txt'));
        $files->dumpFile($this->cache->path('u.txt'), content: 'u');
        $files->remove($this->cache->path('u.txt'));
        $files->rename($this->cache->path('copy2.txt'), $this->cache->path('u.txt'));
        $this->transport->release();
        $this->assertSame('other', \file_get_contents($this->cache->path('u.txt')), 'the save there went with it');
    }

    public function testACopyOverAFileWhoseSaveWasRefusedLandsHere(): void
    {
        $files = $this->transport->filesystem($this->cache->dir);
        $files->listed($this->cache->dir);
        $this->transport->fail['README.md'] = 'permission denied';
        $files->dumpFile($this->cache->path('README.md'), content: 'refused');

        $files->copy($this->cache->path('other.txt'), $this->cache->path('README.md'));

        $this->assertSame('other', \file_get_contents($this->cache->path('README.md')));
    }

    public function testAFileRenamedToItselfKeepsItsStamp(): void
    {
        $files = $this->transport->filesystem($this->cache->dir);
        $files->listed($this->cache->dir);
        $files->available($this->cache->path('README.md'), static fn (): null => null);
        $files->rename($this->cache->path('README.md'), $this->cache->path('README.md'), overwrite: true);
        $this->server->write('README.md', content: "# someone else, longer\n");

        $files->dumpFile($this->cache->path('README.md'), content: 'mine');

        $this->assertSame("# someone else, longer\n", \file_get_contents($this->server->path('README.md')), 'checked, not sent blind');
    }

    public function testARemovedFolderIsNotListedAgainLater(): void
    {
        $files = $this->transport->filesystem($this->cache->dir);
        $files->listed($this->cache->dir);
        $this->transport->fail['docs'] = 'permission denied';
        $files->listed($this->cache->path('docs')); // refused: asked again later
        $files->remove($this->cache->path('docs'));
        $this->transport->calls = [];

        \array_map($files->poll(...), \range(1, 12));

        $this->assertNotContains('list docs', $this->transport->calls);
    }

    public function testARemovedFolderWantedAgainIsNotListed(): void
    {
        $files = $this->transport->filesystem($this->cache->dir);
        $files->listed($this->cache->dir);
        $this->transport->hold = true;
        $files->listed($this->cache->path('docs'));
        $files->mkdir($this->cache->path('docs/new'));
        \array_shift($this->transport->held)(); // out of date: wanted again
        $files->remove($this->cache->path('docs'));
        $this->transport->release();
        $this->transport->calls = [];

        $files->poll();

        $this->assertNotContains('list docs', $this->transport->calls);
    }

    public function testAFolderRefusedThenRemovedOrRenamedIsListedWhereItIsNow(): void
    {
        $status = new StatusBarWidget();
        $files = $this->transport->filesystem($this->cache->dir, $status);
        $files->listed($this->cache->dir);
        $this->transport->hold = true;
        $this->transport->fail['docs'] = 'permission denied';
        $files->listed($this->cache->path('docs'));
        \array_shift($this->transport->held)(); // refused: the root is asked whether it is the link
        $files->remove($this->cache->path('docs'));
        $this->transport->release();
        $this->assertStringNotContainsString('docs', $this->flashText($status), 'not said of a folder that is gone');

        $this->transport->fail['dst'] = 'permission denied';
        $files->listed($this->cache->path('dst')); // refused: asked again half a minute from now
        $files->rename($this->cache->path('dst'), $this->cache->path('lib'));
        $this->transport->calls = [];
        \array_map($files->poll(...), \range(1, 12));

        $this->assertNotContains('list docs', $this->transport->calls);
        $this->assertNotContains('list dst', $this->transport->calls);
        $this->assertContains('list lib', $this->transport->calls);
    }

    public function testAFolderWantedAgainOrLostWithTheLinkIsListedWhereItIsNow(): void
    {
        $files = $this->transport->filesystem($this->cache->dir);
        $files->listed($this->cache->dir);
        $this->transport->hold = true;
        $files->listed($this->cache->path('dst'));
        $files->mkdir($this->cache->path('dst/new'));
        \array_shift($this->transport->held)(); // out of date: wanted again
        $files->rename($this->cache->path('dst'), $this->cache->path('lib'));
        $this->transport->release();
        $this->transport->calls = [];
        $files->poll();
        $this->assertSame(['list lib'], \array_values(\array_filter($this->transport->calls, static fn (string $call): bool => \str_starts_with($call, 'list '))));

        $this->transport->down = 'connection lost';
        $files->listed($this->cache->path('docs')); // the link went: asked again once it is back
        $files->rename($this->cache->path('docs'), $this->cache->path('guide'));
        $this->transport->down = null;
        $this->transport->calls = [];
        $files->reconnect();
        \array_map($files->poll(...), \range(1, 3));
        $this->assertNotContains('list docs', $this->transport->calls);
        $this->assertContains('list guide', $this->transport->calls);
    }

    public function testAFolderRefusedAgainWaitsHalfAMinuteFromThen(): void
    {
        $files = $this->transport->filesystem($this->cache->dir);
        $files->listed($this->cache->dir);
        $this->transport->fail['docs'] = 'permission denied';
        $files->listed($this->cache->path('docs'));
        \array_map($files->poll(...), \range(1, 8));
        $this->transport->fail['docs'] = 'permission denied';
        $files->listed($this->cache->path('docs')); // shown again, refused again
        $this->transport->calls = [];

        \array_map($files->poll(...), \range(1, 4));

        $this->assertNotContains('list docs', $this->transport->calls);
    }

    public function testARemovedFolderIsNoLongerListed(): void
    {
        $files = $this->transport->filesystem($this->cache->dir);
        $files->listed($this->cache->dir);
        $files->listed($this->cache->path('docs'));
        $files->remove($this->cache->path('docs'));
        $this->transport->calls = [];

        $files->poll();

        $this->assertNotContains('list docs', $this->transport->calls);
    }

    public function testACopyOfAPlaceholderMovedBeforeItsTurnLandsWhereItIsNow(): void
    {
        $files = $this->transport->filesystem($this->cache->dir);
        $files->listed($this->cache->dir);
        $this->transport->hold = true;
        $files->dumpFile($this->cache->path('README.md'), content: 'first'); // what goes first, held
        $files->copy($this->cache->path('other.txt'), $this->cache->path('copy.txt'));
        $files->rename($this->cache->path('copy.txt'), $this->cache->path('moved.txt'));

        $this->transport->release();

        $this->assertFileDoesNotExist($this->cache->path('copy.txt'), 'not put back at the name it had');
        $this->assertSame('other', \file_get_contents($this->cache->path('moved.txt')));
        $this->assertSame('other', \file_get_contents($this->server->path('moved.txt')));

        // Saved there before the copy's turn: the copy lands under it, not over it.
        $this->transport->hold = true;
        $files->dumpFile($this->cache->path('README.md'), content: 'first again');
        $files->copy($this->cache->path('other.txt'), $this->cache->path('copy2.txt'));
        $files->dumpFile($this->cache->path('copy2.txt'), content: 'mine');
        $this->transport->release();
        $this->assertSame('mine', \file_get_contents($this->cache->path('copy2.txt')));
        $this->assertSame('mine', \file_get_contents($this->server->path('copy2.txt')));

        $this->server->write('moved.txt', content: 'theirs, longer');
        $files->dumpFile($this->cache->path('moved.txt'), content: 'mine');
        $this->assertSame('theirs, longer', \file_get_contents($this->server->path('moved.txt')), 'its stamp is known there: a save is checked against it');
    }

    public function testASaveMadeBeforeAConflictWasSaidIsCheckedWhateverWentBetween(): void
    {
        $files = $this->inConflict(new StatusBarWidget()); // README.md's conflict check held
        $files->dumpFile($this->cache->path('other.txt'), content: 'between'); // queued
        $files->dumpFile($this->cache->path('README.md'), content: 'mine, again'); // made before the conflict was said
        \array_shift($this->transport->held)(); // the conflict is said; other.txt's upload goes, its answer held

        $this->transport->release();

        $this->assertSame("# someone else, longer\n", \file_get_contents($this->server->path('README.md')), 'not sent over theirs');

        $files->dumpFile($this->cache->path('README.md'), content: 'after the warning');
        $this->assertSame('after the warning', \file_get_contents($this->server->path('README.md')), 'one made after it overwrites');
    }

    public function testASaveAfterTheWarningJoiningOneQueuedBeforeItOverwrites(): void
    {
        $files = $this->inConflict(new StatusBarWidget());
        $files->dumpFile($this->cache->path('other.txt'), content: 'between');
        $files->dumpFile($this->cache->path('README.md'), content: 'mine, again'); // made before the conflict was said
        \array_shift($this->transport->held)(); // the conflict is said
        $files->dumpFile($this->cache->path('README.md'), content: 'after the warning'); // joins the upload still queued

        $this->transport->release();

        $this->assertSame('after the warning', \file_get_contents($this->server->path('README.md')));
    }

    public function testASaveAfterTheWarningTriedAgainOnceTheLinkIsBackStillOverwrites(): void
    {
        $files = $this->inConflict(new StatusBarWidget());
        $this->transport->release(); // said
        $this->transport->down = 'connection lost';
        $files->dumpFile($this->cache->path('README.md'), content: 'after the warning'); // the link goes as it is sent
        $this->transport->down = null;

        $files->reconnect();

        $this->assertSame('after the warning', \file_get_contents($this->server->path('README.md')), 'tried again as it was: to overwrite');
    }

    public function testASecondConflictDoesNotTakeBackTheFirstWarningsLeave(): void
    {
        $files = $this->transport->filesystem($this->cache->dir);
        $files->listed($this->cache->dir);
        $files->available($this->cache->path('README.md'), static fn (): null => null);
        $this->server->write('README.md', content: "# someone else, longer\n");
        $this->transport->hold = true;
        $files->dumpFile($this->cache->path('README.md'), content: 'A'); // sent
        $files->dumpFile($this->cache->path('README.md'), content: 'B'); // queued behind it
        \array_shift($this->transport->held)(); // A: a conflict, the server's copy looked at
        \array_shift($this->transport->held)(); // said: B goes
        $files->dumpFile($this->cache->path('other.txt'), content: 'between');
        $files->dumpFile($this->cache->path('README.md'), content: 'C'); // after the warning: to overwrite
        \array_shift($this->transport->held)(); // B: a conflict too
        \array_shift($this->transport->held)(); // said again: other.txt goes

        $this->transport->release();

        $this->assertSame('C', \file_get_contents($this->server->path('README.md')));
    }

    public function testARefusalAfterAnotherChangeThereWasAnsweredIsKept(): void
    {
        $files = $this->transport->filesystem($this->cache->dir);
        $files->listed($this->cache->dir);
        $this->transport->hold = true;
        $files->mkdir($this->cache->path('docs'));
        $this->transport->fail['docs/new.php'] = 'permission denied';
        $files->dumpFile($this->cache->path('docs/new.php'), content: 'mine');

        $this->transport->release();

        $this->assertSame('⇅ example.org ⇡1', $files->statusCells()[0]->text, 'the folder\'s answer is no move: kept');
    }

    public function testARenameRefusedAfterItsTargetWentIsNotKept(): void
    {
        $files = $this->transport->filesystem($this->cache->dir);
        $files->listed($this->cache->dir);
        $this->transport->hold = true;
        $this->transport->fail['empty.txt moved.txt'] = 'permission denied';
        $files->rename($this->cache->path('empty.txt'), $this->cache->path('moved.txt'));
        $files->remove($this->cache->path('moved.txt'));

        $this->transport->release();

        $this->assertSame('⇅ example.org', $files->statusCells()[0]->text, 'said, not kept under a path that is gone');
    }

    public function testASaveAfterAMoveOverItsFileGoesAfterTheMove(): void
    {
        $files = $this->transport->filesystem($this->cache->dir);
        $files->listed($this->cache->dir);
        $files->available($this->cache->path('README.md'), static fn (): null => null);
        $this->transport->hold = true;
        $files->mkdir($this->cache->path('docs')); // something ahead in the queue
        $files->dumpFile($this->cache->path('README.md'), content: 'one');
        $files->rename($this->cache->path('empty.txt'), $this->cache->path('README.md'), overwrite: true);
        $files->dumpFile($this->cache->path('README.md'), content: 'new');

        while ([] !== $this->transport->held) {
            $this->transport->release();
        }

        $this->assertSame('new', \file_get_contents($this->server->path('README.md')), 'the last save is the last word');
        $this->assertCount(1, \array_filter($this->transport->calls, static fn (string $call): bool => 'put README.md' === $call), 'what was queued before the move was never sent');
    }

    public function testACopyOverAFileTakesWhatWasRefusedThereAway(): void
    {
        $files = $this->transport->filesystem($this->cache->dir);
        $files->listed($this->cache->dir);
        $files->available($this->cache->path('README.md'), static fn (): null => null);
        $this->server->write('README.md', content: "# someone else, longer\n");
        $files->dumpFile($this->cache->path('README.md'), content: 'mine'); // refused: unsent, the next save forced
        $this->server->write('README.md', content: 'changed there again, longer');

        $files->copy($this->cache->path('empty.txt'), $this->cache->path('README.md'));

        $this->assertSame('changed there again, longer', \file_get_contents($this->server->path('README.md')), 'a conflict again, not the old overwrite');

        $files->copy($this->cache->path('other.txt'), $this->cache->path('README.md')); // a placeholder: copied on the server
        $this->assertSame('other', \file_get_contents($this->server->path('README.md')));
        $this->assertSame('⇅ example.org', $files->statusCells()[0]->text, 'what was refused there is not what is there now');
    }

    public function testALinkLostWhileAConflictIsCheckedIsWaitedOutNotCalledOne(): void
    {
        $status = new StatusBarWidget();
        $files = $this->transport->filesystem($this->cache->dir, $status);
        $files->listed($this->cache->dir);
        $files->available($this->cache->path('README.md'), static fn (): null => null);
        $this->server->write('README.md', content: 'mine, and longer'); // ours landed, its answer lost
        $this->transport->hold = true;
        $files->dumpFile($this->cache->path('README.md'), content: 'mine, and longer');
        $this->transport->hold = false;
        $this->transport->down = 'Broken pipe';

        \array_shift($this->transport->held)(); // refused as changed: the check finds the link gone

        $this->assertStringNotContainsString('changed on the server', $this->flashText($status), 'not said while it could not look');
        $this->transport->down = null;
        $files->reconnect();
        $this->assertSame(0, $files->pending(), 'looked again once back: ours, adopted');
        $this->assertStringNotContainsString('changed on the server', $this->flashText($status));
    }

    public function testACopyOverASaveOnItsWayIsCheckedAgainstWhatThatSaveLeft(): void
    {
        $status = new StatusBarWidget();
        $files = $this->transport->filesystem($this->cache->dir, $status);
        $files->listed($this->cache->dir);
        $files->available($this->cache->path('README.md'), static fn (): null => null);
        $this->transport->hold = true;
        $files->dumpFile($this->cache->path('README.md'), content: 'mine, saved'); // on its way
        $files->dumpFile($this->cache->path('OTHER.md'), content: 'other');
        $files->copy($this->cache->path('OTHER.md'), $this->cache->path('README.md'));
        $this->transport->hold = false;

        $this->transport->release();

        $this->assertSame('other', \file_get_contents($this->server->path('README.md')), 'the save landed, then the copy over it');
        $this->assertSame('⇅ example.org', $files->statusCells()[0]->text, 'no conflict with our own save');
    }

    public function testARemoveRefusedOfWhatIsThereIsStillRefused(): void
    {
        $status = new StatusBarWidget();
        $files = $this->transport->filesystem($this->cache->dir, $status);
        $files->listed($this->cache->dir);
        $this->transport->fail['other.txt'] = 'denied';

        $files->remove($this->cache->path('other.txt'));

        $this->assertFileExists($this->server->path('other.txt'));
        $this->assertSame('Cannot change other.txt on the server: denied', $this->flashText($status));
    }

    public function testARemoveOfAFileTheServerNeverGotIsSaidOnceWhenRefused(): void
    {
        $status = new StatusBarWidget();
        $files = $this->transport->filesystem($this->cache->dir, $status);
        $files->listed($this->cache->dir);
        $this->transport->hold = true;
        $files->mkdir($this->cache->path('n')); // on its way first
        $files->dumpFile($this->cache->path('docs/other.txt'), content: 'x'); // queued behind it: dropped by the remove
        $files->remove($this->cache->path('docs/other.txt'));
        $this->transport->fail['docs/other.txt'] = 'docs/other.txt: 550 No such file'; // as FTP's DELE answers

        $this->transport->release();

        // Known wrong, and the lesser one: telling it apart from a refusal takes a listing that can hide what is there.
        $this->assertSame('Cannot change docs/other.txt on the server: docs/other.txt: 550 No such file', $this->flashText($status));
        $this->assertSame(0, $files->pending(), 'nothing kept, nothing lost');
        $this->assertSame(['remove docs/other.txt'], \array_values(\array_filter($this->transport->calls, static fn (string $call): bool => \str_starts_with($call, 'remove '))));
    }

    public function testASaveQueuedBeforeItsFileWasRemovedIsNotSent(): void
    {
        $files = $this->transport->filesystem($this->cache->dir);
        $files->listed($this->cache->dir);
        $files->available($this->cache->path('README.md'), static fn (): null => null);
        $this->server->write('README.md', content: 'theirs, different');
        $this->transport->hold = true;
        $files->dumpFile($this->cache->path('README.md'), content: 'mine'); // on its way
        $files->dumpFile($this->cache->path('README.md'), content: 'mine, again'); // queued behind it
        $files->remove($this->cache->path('README.md'));
        $this->transport->hold = false;

        $this->transport->release();

        $this->assertSame(['put README.md'], \array_values(\array_filter($this->transport->calls, static fn (string $call): bool => 'put README.md' === $call)), 'the queued one never sent unchecked');
        $this->assertSame(0, $files->pending());
    }

    public function testAFolderCopiedOverAnotherReplacesWhatBothHeld(): void
    {
        $this->server->write('dst/a.md', content: 'dst a');
        $this->server->write('dst/e.md', content: 'old e');
        $files = $this->transport->filesystem($this->cache->dir);
        $files->listed($this->cache->dir);
        $files->listed($this->cache->path('docs'));
        $files->listed($this->cache->path('dst'));
        $files->available($this->cache->path('docs/a.md'), static fn (): null => null);
        $files->dumpFile($this->cache->path('docs/e.md'), content: ''); // written here, empty
        \touch($this->cache->path('dst/a.md'), \time() + 60); // its placeholder newer than what replaces it
        \touch($this->cache->path('dst/e.md'), \time() + 60);

        $files->copy($this->cache->path('docs'), $this->cache->path('dst'));

        $this->assertSame('a', \file_get_contents($this->server->path('dst/a.md')), 'replaced, however new the placeholder');
        $this->assertSame('', \file_get_contents($this->server->path('dst/e.md')), 'an empty file is what was copied');
    }

    public function testAFolderCopiedOverOneTheServerRefusedToMakeMakesItAgain(): void
    {
        $files = $this->transport->filesystem($this->cache->dir);
        $files->listed($this->cache->dir);
        $this->transport->fail['made'] = 'denied';
        $files->mkdir($this->cache->path('made'));
        $this->assertDirectoryDoesNotExist($this->server->path('made'), 'refused');

        $files->copy($this->cache->path('docs'), $this->cache->path('made'));

        $this->assertDirectoryExists($this->server->path('made'), 'made this time');
        $this->assertSame('⇅ example.org', $files->statusCells()[0]->text, 'nothing left refused');
    }

    public function testAFileOverwrittenByACopyOfAPlaceholderKeepsWhatItHeldUntilTheCopyLands(): void
    {
        $this->server->write('docs/keep.md', content: 'docs keep');
        $status = new StatusBarWidget();
        $files = $this->transport->filesystem($this->cache->dir, $status);
        $files->listed($this->cache->dir);
        $files->listed($this->cache->path('docs'));
        $files->listed($this->cache->path('dst'));
        $files->available($this->cache->path('dst/keep.md'), static fn (): null => null); // fetched
        $files->available($this->cache->path('other.txt'), static fn (): null => null);
        $this->transport->fail = ['docs/keep.md' => 'denied', 'README.md' => 'denied']; // neither copy can read its original

        $files->copy($this->cache->path('docs'), $this->cache->path('dst'));
        $files->copy($this->cache->path('README.md'), $this->cache->path('other.txt'));

        $this->assertSame('keep', \file_get_contents($this->cache->path('dst/keep.md')), 'what was fetched there, not nothing');
        $this->assertSame('other', \file_get_contents($this->cache->path('other.txt')), 'a single file too');
        $this->assertSame('a', \file_get_contents($this->server->path('dst/a.md')), 'the copy that could read its original landed');
        $this->assertSame('a', \file_get_contents($this->cache->path('dst/a.md')), 'and is here');
    }

    public function testALinkInAFolderCopiedIsLeftOutAndOneCopiedFromTheTopIsWhatItPointsTo(): void
    {
        $outside = new TempProject(['docs/new.md' => 'new', 'real.md' => 'real']);
        \symlink('nowhere', $outside->path('docs/dangling'));
        \symlink('.', $outside->path('docs/self'));
        \symlink($outside->path('real.md'), $outside->path('link.md'));
        $files = $this->transport->filesystem($this->cache->dir);
        $files->listed($this->cache->dir);

        $files->copy($outside->path('docs'), $this->cache->path('docs2'));
        $files->copy($outside->path('link.md'), $this->cache->path('linked.md'));

        $this->assertFalse(\is_link($this->cache->path('docs2/dangling')) || \file_exists($this->cache->path('docs2/self')), 'left out: neither followed nor made');
        $this->assertSame('new', \file_get_contents($this->server->path('docs2/new.md')));
        $this->assertSame([], \preg_grep('#docs2/(dangling|self)#', $this->transport->calls), 'nor sent');
        $this->assertFalse(\is_link($this->cache->path('linked.md')));
        $this->assertSame('real', \file_get_contents($this->server->path('linked.md')), 'what it points to');
    }

    public function testWhatALinkLeftOutOfACopyWouldHaveGoneOverIsLeftAsItWas(): void
    {
        $outside = new TempProject(['dst/new.md' => 'new', 'real.md' => 'real']);
        \symlink($outside->path('real.md'), $outside->path('dst/keep.md'));
        $files = $this->transport->filesystem($this->cache->dir);
        $files->listed($this->cache->dir);
        $files->listed($this->cache->path('dst')); // keep.md a placeholder: nothing here

        $files->copy($outside->path('dst'), $this->cache->path('dst'));

        $this->assertSame('keep', \file_get_contents($this->server->path('dst/keep.md')), 'not emptied');
        $this->assertNotContains('put dst/keep.md', $this->transport->calls);
        $this->assertSame('new', \file_get_contents($this->server->path('dst/new.md')));
    }

    public function testAPlaceholderIsNotCopiedWhereNoCopyOfItLands(): void
    {
        $files = $this->transport->filesystem($this->cache->dir);
        $files->listed($this->cache->dir); // other.txt a placeholder
        $outside = new TempProject(['there.txt' => 'old']);

        try {
            $files->copy($this->cache->path('other.txt'), $outside->path('there.txt'));
            $this->fail('copied');
        } catch (IOException $e) {
            $this->assertStringContainsString('not fetched yet', $e->getMessage());
        }

        $this->assertSame('old', \file_get_contents($outside->path('there.txt')), 'not emptied');
        $files->listed($this->cache->path('docs')); // docs/a.md a placeholder
        try {
            $files->copy($this->cache->path('docs'), $outside->path('docs'));
            $this->fail('copied');
        } catch (IOException $e) {
            $this->assertStringContainsString('not fetched yet', $e->getMessage());
        }
        $this->assertFileDoesNotExist($outside->path('docs'), 'a folder holding one: refused before anything is copied');
        $files->copy($this->cache->path('other.txt'), $this->cache->path('copy.txt'));
        $this->assertSame('other', \file_get_contents($this->server->path('copy.txt')), 'in the project, copied there');
    }

    public function testAFolderThatCannotBeReadIsNotCopiedAsEmpty(): void
    {
        $outside = new TempProject(['locked/a.md' => 'a']);
        \chmod($outside->path('locked'), 0o000);
        if (\is_readable($outside->path('locked'))) {
            \chmod($outside->path('locked'), 0o755);
            $this->markTestSkipped('run as root: nothing is unreadable');
        }
        $files = $this->transport->filesystem($this->cache->dir);
        $files->listed($this->cache->dir);

        try {
            $files->copy($outside->path('locked'), $this->cache->path('locked'));
            $this->fail('copied');
        } catch (IOException $e) {
            $this->assertStringContainsString('cannot be read', $e->getMessage());
        } finally {
            \chmod($outside->path('locked'), 0o755);
        }
        $this->assertFileDoesNotExist($this->cache->path('locked'));
        $this->assertNotContains('mkdir locked', $this->transport->calls);
    }

    public function testAFolderHoldingOneThatCannotBeReadOrSearchedIsRefusedBeforeAnythingIsCopied(): void
    {
        $outside = new TempProject(['src/a.md' => 'a', 'src/shut/b.md' => 'b', 'src/blind/c.md' => 'c', 'src/secret.md' => 'locked']);
        $files = $this->transport->filesystem($this->cache->dir);
        $files->listed($this->cache->dir);
        // What is refused: the folder, what an unsearchable one holds, the file, the folder entered but not listed.
        foreach ([
            ['shut',      0o000, 'shut'],
            ['blind',     0o644, 'blind/c.md'],
            ['secret.md', 0o000, 'secret.md'],
            ['shut',      0o311, 'shut'],
        ] as [$sub, $mode, $refused]) {
            \chmod($outside->path('src/'.$sub), $mode);
            if (0 === \posix_geteuid()) {
                \chmod($outside->path('src/'.$sub), 0o755);
                $this->markTestSkipped('run as root: nothing is unreadable');
            }
            try {
                $files->copy($outside->path('src'), $this->cache->path('src'));
                $this->fail('copied with '.$sub.' locked');
            } catch (IOException $e) {
                $this->assertStringEndsWith('/src/'.$refused.'" cannot be read.', $e->getMessage());
            } finally {
                \chmod($outside->path('src/'.$sub), 0o755);
            }
            $this->assertFileDoesNotExist($this->cache->path('src'), 'nothing copied before it was found');
        }
    }

    public function testAFolderHoldingAFifoIsRefusedBeforeItCouldBlock(): void
    {
        $outside = new TempProject(['src/a.md' => 'a']);
        \posix_mkfifo($outside->path('src/pipe'), 0o644);
        $files = $this->transport->filesystem($this->cache->dir);
        $files->listed($this->cache->dir);

        try {
            $files->copy($outside->path('src'), $this->cache->path('src'));
            $this->fail('copied');
        } catch (IOException $e) {
            $this->assertStringContainsString('pipe" is not a file or a folder', $e->getMessage());
        }
        $this->assertFileDoesNotExist($this->cache->path('src'));
    }

    public function testACopyThatCannotBeWrittenHereDoesNotStopWhatIsQueuedAfterIt(): void
    {
        $this->server->write('docs/b.md', content: 'b');
        $status = new StatusBarWidget();
        $files = $this->transport->filesystem($this->cache->dir, $status);
        $files->listed($this->cache->dir);
        $files->listed($this->cache->path('docs')); // docs/a.md a placeholder
        $files->listed($this->cache->path('dst'));
        $files->available($this->cache->path('dst/keep.md'), static fn (): null => null); // fetched: kept until the copy lands
        \chmod($this->cache->path('dst'), 0o555); // and then its bytes cannot be written here
        if (0 === \posix_geteuid()) {
            \chmod($this->cache->path('dst'), 0o755);
            $this->markTestSkipped('run as root: nothing is read-only');
        }
        $this->transport->hold = true;

        try {
            $files->copy($this->cache->path('docs/a.md'), $this->cache->path('dst/keep.md'));
            $files->dumpFile($this->cache->path('README.md'), content: 'mine');
            $this->transport->release();
        } finally {
            \chmod($this->cache->path('dst'), 0o755);
        }

        $this->assertSame('mine', \file_get_contents($this->server->path('README.md')), 'the save after it is sent');
        $this->assertSame('⇅ example.org', $files->statusCells()[0]->text, 'nothing left on its way');
        $this->assertSame('Could not write dst/keep.md', $this->flashText($status), 'the copy said it failed');
        $this->assertSame('keep', \file_get_contents($this->server->path('dst/keep.md')), 'undone: not sent, the server would hold what is not here');
        $this->assertSame('keep', \file_get_contents($this->cache->path('dst/keep.md')), 'and what was here stays');
    }

    public function testAFetchThatCannotBeWrittenHereTellsWhoeverWaits(): void
    {
        $status = new StatusBarWidget();
        $files = $this->transport->filesystem($this->cache->dir, $status);
        $files->listed($this->cache->dir);
        $files->listed($this->cache->path('docs')); // docs/a.md a placeholder
        \chmod($this->cache->path('docs'), 0o555);
        if (0 === \posix_geteuid()) {
            \chmod($this->cache->path('docs'), 0o755);
            $this->markTestSkipped('run as root: nothing is read-only');
        }
        $told = null;

        try {
            $files->available(
                $this->cache->path('docs/a.md'),
                static function () use (&$told): void {
                    $told = 'here';
                },
                static function () use (&$told): void {
                    $told = 'failed';
                },
            );
        } finally {
            \chmod($this->cache->path('docs'), 0o755);
        }

        $this->assertSame('failed', $told, 'not left waiting');
        $this->assertSame('Could not write docs/a.md', $this->flashText($status));
        $this->assertFalse($files->available($this->cache->path('docs/a.md'), static fn (): null => null), 'still to fetch');
        $this->assertSame('a', \file_get_contents($this->cache->path('docs/a.md')), 'and fetched once it can be written');
    }

    public function testANewerCopyThatCannotBeWrittenLeavesWhatWasFetchedUnderItsStamp(): void
    {
        $disk = self::failingDisk();
        $files = $this->transport->filesystem($this->cache->dir, disk: $disk);
        $files->listed($this->cache->dir);
        $files->available($this->cache->path('README.md'), static fn (): null => null); // fetched
        $files->poll(); // the session's first round
        $this->server->write('README.md', content: "# theirs, longer\n");
        $disk->fail = ['README.md']; // full: neither it nor the index is written

        $files->poll(); // the listing finds theirs newer: fetched, and not written

        $this->assertSame("# hi\n", \file_get_contents($this->cache->path('README.md')), 'what was fetched stays');
        $disk->fail = [];
        $files->poll();
        $this->assertSame("# theirs, longer\n", \file_get_contents($this->cache->path('README.md')), 'asked for again: kept behind, a save would push over theirs unseen');
        $files->dumpFile($this->cache->path('README.md'), content: 'mine');
        $this->assertSame('mine', \file_get_contents($this->server->path('README.md')), 'saved over what it was fetched as');
    }

    public function testAListingStampAFetchNeverMatchesIsFetchedOnce(): void
    {
        $files = $this->transport->filesystem($this->cache->dir);
        $files->listed($this->cache->dir);
        $files->available($this->cache->path('README.md'), static fn (): null => null); // fetched
        $files->poll(); // the session's first round
        $this->server->write('README.md', content: "# theirs, longer\n");
        $this->transport->listedAs['README.md'] = new RemoteStamp(999, 1); // what its listing says, not its fetch
        $calls = \count($this->transport->calls);

        $files->poll();
        $files->poll();

        $this->assertSame("# theirs, longer\n", \file_get_contents($this->cache->path('README.md')));
        $fetches = \array_keys(\array_slice($this->transport->calls, $calls), 'fetch README.md', strict: true);
        $this->assertCount(1, $fetches, 'one stamp listed, one fetch');
    }

    public function testAListingLandsAllButWhatCannotBeWrittenAndTriesItAgain(): void
    {
        $disk = self::failingDisk();
        $status = new StatusBarWidget();
        $files = $this->transport->filesystem($this->cache->dir, $status, disk: $disk);
        $disk->fail = ['empty.txt']; // full, or a name this disk refuses: its placeholder is not made
        $files->listed($this->cache->dir); // no throw into the loop

        $this->assertSame('Could not write empty.txt', $this->flashText($status), 'said once, by name');
        $this->assertFileDoesNotExist($this->cache->path('empty.txt'));
        $this->assertFileExists($this->cache->path('README.md'), 'what comes before it lands');
        $this->assertFileExists($this->cache->path('other.txt'), 'and what comes after');
        $disk->fail = [];
        $files->poll();
        $files->poll();
        $this->assertFileExists($this->cache->path('empty.txt'), 'listed again: landed');
    }

    public function testANameGoneThatCannotBeRemovedHereIsRemovedByTheNextListing(): void
    {
        $disk = self::failingDisk();
        $status = new StatusBarWidget();
        $files = $this->transport->filesystem($this->cache->dir, $status, disk: $disk);
        $files->listed($this->cache->dir);
        $files->poll(); // the session's first round
        \unlink($this->server->path('other.txt'));
        \unlink($this->server->path('empty.txt'));
        $disk->failRemove = ['other.txt'];

        $files->poll();

        $this->assertSame('Could not write other.txt', $this->flashText($status));
        $this->assertFileExists($this->cache->path('other.txt'));
        $this->assertFileDoesNotExist($this->cache->path('empty.txt'), 'the rest goes');
        $disk->failRemove = [];
        $files->poll();
        $files->poll();
        $this->assertFileDoesNotExist($this->cache->path('other.txt'), 'still known: removed by the next listing');
    }

    public function testAWalkLandsAllButWhatCannotBeWritten(): void
    {
        $disk = self::failingDisk();
        $status = new StatusBarWidget();
        $this->transport->walks = true;
        $files = $this->transport->filesystem($this->cache->dir, $status, disk: $disk);
        $disk->fail = ['docs/a.md'];

        $files->poll(); // the session's first round: the walk
        $last = $this->cache->path('dst/sub/s.md');
        $this->await(static function () use (&$last): bool {
            return \is_file($last);
        }, what: 'the walk landed');

        $this->assertSame('Could not write docs/a.md', $this->flashText($status));
        $this->assertFileDoesNotExist($this->cache->path('docs/a.md'));
        $disk->fail = [];
        $files->listed($this->cache->path('docs')); // its folder shown: listed, and landed
        $this->assertFileExists($this->cache->path('docs/a.md'));
    }

    public function testAFolderHoldingARefusedSaveIsNotReplacedByTheServersFile(): void
    {
        $status = new StatusBarWidget();
        $files = $this->transport->filesystem($this->cache->dir, $status);
        $files->listed($this->cache->dir);
        $files->listed($this->cache->path('docs'));
        $this->transport->fail['docs/a.md'] = 'denied';
        $files->dumpFile($this->cache->path('docs/a.md'), content: 'mine'); // refused: only here
        \unlink($this->server->path('docs/a.md'));
        \rmdir($this->server->path('docs'));
        $this->server->write('docs', content: 'a file now');

        $files->poll(); // the session's first round
        $files->poll(); // the root and docs, in turn

        $this->assertSame('mine', \file_get_contents($this->cache->path('docs/a.md')), 'the user\'s, not taken away');
        $this->assertSame('Could not write docs', $this->flashText($status));
    }

    /** @return iterable<string, array{?string}> */
    public static function theServersDocs(): iterable
    {
        yield 'a file now' => ['a file now'];
        yield 'gone' => [null];
    }

    #[DataProvider('theServersDocs')]
    public function testAFolderHoldingASaveOnItsWayIsNeitherReplacedNorRemoved(?string $docs): void
    {
        $files = $this->transport->filesystem($this->cache->dir);
        $files->listed($this->cache->dir);
        $files->listed($this->cache->path('docs'));
        $files->poll(); // the session's first round
        $this->transport->hold = true;
        $this->transport->fail['docs/a.md'] = 'no such directory'; // as the server will answer it
        $files->dumpFile($this->cache->path('docs/a.md'), content: 'mine'); // on its way
        \unlink($this->server->path('docs/a.md'));
        \rmdir($this->server->path('docs'));
        if (null !== $docs) {
            $this->server->write('docs', content: $docs);
        }
        $files->poll(); // the root listed while the save waits
        $this->transport->held = \array_reverse($this->transport->held); // the listing answers first
        $this->transport->release();

        $this->assertSame('mine', \file_get_contents($this->cache->path('docs/a.md')));
    }

    #[DataProvider('theServersDocs')]
    public function testAFolderHoldingOnlyARemovalOnItsWayGoesAsTheServerSays(?string $docs): void
    {
        $files = $this->transport->filesystem($this->cache->dir);
        $files->listed($this->cache->dir);
        $files->listed($this->cache->path('docs'));
        $files->poll(); // the session's first round
        $this->transport->hold = true;
        $files->remove($this->cache->path('docs/a.md')); // on its way: nothing of it left here
        \unlink($this->server->path('docs/a.md'));
        \rmdir($this->server->path('docs'));
        if (null !== $docs) {
            $this->server->write('docs', content: $docs);
        }
        $files->poll(); // the root listed while the removal waits
        $this->transport->held = \array_reverse($this->transport->held); // the listing answers first
        $this->transport->release();

        $this->assertDirectoryDoesNotExist($this->cache->path('docs'), 'the server\'s word: nothing of ours was in it');
    }

    public function testAFolderGoneTakesAwayWhatWasTheServersAndKeepsWhatWasMadeOutsidePorta(): void
    {
        $disk = self::failingDisk();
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
        /** @var array<string, mixed> $index */
        $index = \json_decode((string) \file_get_contents($this->cache->path('.porta/remote-index.json')), associative: true);
        $known = \array_keys(\is_array($index['entries'] ?? null) ? $index['entries'] : $index);
        $this->assertSame(
            [],
            \array_values(\array_filter($known, static fn (int|string $path): bool => \str_starts_with((string) $path, 'd'))),
            'kept: the user\'s now, neither the server\'s folder nor its file',
        );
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
        $this->assertStringNotContainsString('Could not', $this->flashText($status), 'kept, not tried and failed');
    }

    public function testAFileTheServerMadeAFolderThatCannotBeMadeIsForgotten(): void
    {
        $disk = self::failingDisk();
        $files = $this->transport->filesystem($this->cache->dir, disk: $disk);
        $files->listed($this->cache->dir);
        \unlink($this->server->path('other.txt'));
        $this->server->write('other.txt/in.md', content: 'in');
        $disk->failMkdir = ['other.txt'];

        $files->poll(); // the session's first round
        $files->poll(); // the root, in turn

        $this->assertFileDoesNotExist($this->cache->path('other.txt'));
        $this->assertStringNotContainsString('other.txt', (string) \file_get_contents($this->cache->path('.porta/remote-index.json')), 'the index says what the disk does');
        $disk->failMkdir = [];
        $files->poll();
        $this->assertDirectoryExists($this->cache->path('other.txt'), 'made by the next listing');
    }

    public function testAFullDiskNamesTheFirstFewItCouldNotWrite(): void
    {
        $disk = self::failingDisk();
        $status = new StatusBarWidget();
        $files = $this->transport->filesystem($this->cache->dir, $status, disk: $disk);
        $disk->fail = ['']; // every name: four files at the root
        $files->listed($this->cache->dir);
        $this->assertMatchesRegularExpression('/^Could not write [^,]+, [^,]+, [^,]+, …$/', $this->flashText($status), 'more: the first few');

        $disk->fail = ['README.md', 'empty.txt', 'other.txt'];
        $files->poll(); // the session's first round
        $files->poll(); // the root listed again, in turn
        $this->assertSame('Could not write README.md, empty.txt, other.txt', $this->flashText($status), 'three: all named');
    }

    public function testAFetchWhoseIndexCannotBeSavedStillTellsWhoeverWaits(): void
    {
        $disk = self::failingDisk();
        $files = $this->transport->filesystem($this->cache->dir, disk: $disk);
        $files->listed($this->cache->dir);
        $disk->fail = ['remote-index.json']; // the file is written; the index, on the same full disk, is not
        $told = null;

        $files->available(
            $this->cache->path('README.md'),
            static function () use (&$told): void {
                $told = 'here';
            },
            static function () use (&$told): void {
                $told = 'failed';
            },
        );

        $this->assertSame('here', $told, 'written: here, whether or not the index is saved');
        $this->assertSame("# hi\n", \file_get_contents($this->cache->path('README.md')));
    }

    public function testACopyToANewNameThatCannotBeWrittenIsUndone(): void
    {
        $disk = self::failingDisk();
        $status = new StatusBarWidget();
        $files = $this->transport->filesystem($this->cache->dir, $status, disk: $disk);
        $files->listed($this->cache->dir); // other.txt a placeholder
        $this->transport->hold = true;
        $files->copy($this->cache->path('other.txt'), $this->cache->path('new.txt')); // made here empty, to land
        $disk->fail = ['new.txt'];

        $this->transport->release();

        $this->assertFileDoesNotExist($this->server->path('new.txt'), 'not sent: the server would hold what is not here');
        $this->assertFileDoesNotExist($this->cache->path('new.txt'), 'the stub it made goes with it');
        $this->assertSame('Could not write new.txt', $this->flashText($status));
        $this->assertSame('⇅ example.org', $files->statusCells()[0]->text, 'nothing left on its way');
    }

    public function testAFailedCopyTakesAwayOnlyTheStubItMadeWhereverItIs(): void
    {
        $this->server->write('docs/a.md', content: 'docs a, longer'); // a stamp of its own
        $disk = self::failingDisk();
        $files = $this->transport->filesystem($this->cache->dir, disk: $disk);
        $files->listed($this->cache->dir);
        $files->listed($this->cache->path('docs')); // docs/a.md and other.txt placeholders

        $files->copy($this->cache->path('other.txt'), $this->cache->path('landed.txt')); // lands: a stub no more
        $disk->fail = ['landed.txt'];
        $files->copy($this->cache->path('docs/a.md'), $this->cache->path('landed.txt'));
        $this->assertSame('other', \file_get_contents($this->cache->path('landed.txt')), 'landed: the copy\'s, not a stub');

        $disk->fail = ['twice.txt'];
        $files->copy($this->cache->path('other.txt'), $this->cache->path('twice.txt')); // fails: the stub goes
        $disk->fail = [];
        $this->transport->fail['twice.txt'] = 'denied';
        $files->dumpFile($this->cache->path('twice.txt'), content: 'mine'); // saved there since, and refused: never landed
        $disk->fail = ['twice.txt'];
        $files->copy($this->cache->path('docs/a.md'), $this->cache->path('twice.txt')); // fails again
        $this->assertSame('mine', \file_get_contents($this->cache->path('twice.txt')), 'not the first copy\'s stub any more');

        $this->transport->hold = true;
        $files->copy($this->cache->path('other.txt'), $this->cache->path('gone.txt'));
        $files->remove($this->cache->path('gone.txt'));
        $files->copy($this->cache->path('other.txt'), $this->cache->path('moving.txt'));
        $files->rename($this->cache->path('moving.txt'), $this->cache->path('moved.txt'));
        $disk->fail = ['moved.txt'];
        $this->transport->release();
        $this->assertFileDoesNotExist($this->cache->path('moved.txt'), 'its stub, moved: taken away where it is');

        $this->transport->hold = true;
        $disk->fail = [];
        $files->copy($this->cache->path('other.txt'), $this->cache->path('kept.txt'));
        $files->dumpFile($this->cache->path('kept.txt'), content: 'mine'); // saved while the copy waits
        \array_shift($this->transport->held)(); // the copy's fetch: written, and put
        $this->transport->fail['kept.txt'] = 'denied'; // the save after it is refused: only here
        $this->transport->release();
        $this->assertSame('other', \file_get_contents($this->server->path('kept.txt')));
        $disk->fail = ['kept.txt'];
        $files->copy($this->cache->path('docs/a.md'), $this->cache->path('kept.txt'));
        $this->assertSame('mine', \file_get_contents($this->cache->path('kept.txt')), 'saved there: the user\'s, not a stub');

        \file_put_contents($this->cache->path('gone.txt'), 'made again outside Porta');
        $disk->fail = ['gone.txt'];
        $files->copy($this->cache->path('docs/a.md'), $this->cache->path('gone.txt'));
        $this->assertSame('made again outside Porta', \file_get_contents($this->cache->path('gone.txt')), 'removed and made again: not its stub');
    }

    public function testACopyNotReadTakesItsStubAwayAndLeavesNoneMarked(): void
    {
        $disk = self::failingDisk();
        $files = $this->transport->filesystem($this->cache->dir, disk: $disk);
        $files->listed($this->cache->dir);
        $this->transport->fail['other.txt'] = 'permission denied';
        $files->copy($this->cache->path('other.txt'), $this->cache->path('new.txt'));
        $this->assertFileDoesNotExist($this->cache->path('new.txt'), 'not read: the stub it made goes');

        $files->dumpFile($this->cache->path('new.txt'), content: 'mine'); // made by the user since, and landed
        $disk->fail = ['new.txt'];
        $files->copy($this->cache->path('other.txt'), $this->cache->path('new.txt'));
        $this->assertSame('mine', \file_get_contents($this->cache->path('new.txt')), 'no stub of the refused copy: kept');
    }

    public function testACopyWhoseLinkIsLostKeepsItsStubToBeTriedAgain(): void
    {
        $files = $this->transport->filesystem($this->cache->dir);
        $files->listed($this->cache->dir);
        $this->transport->down = 'Network is unreachable';
        $files->copy($this->cache->path('other.txt'), $this->cache->path('new.txt'));

        $this->assertFileExists($this->cache->path('new.txt'), 'not refused: tried again once the link is back');
        $this->assertSame(1, $files->pending());
        $files->copy($this->cache->path('other.txt'), $this->cache->path('drafted.txt'));
        \file_put_contents($this->cache->path('drafted.txt'), 'draft'); // in another editor, while it waits
        $files->copy($this->cache->path('other.txt'), $this->cache->path('saved.txt'));
        $files->dumpFile($this->cache->path('saved.txt'), content: ''); // saved empty in Porta: the user's
        $files->close();
        $this->assertFileExists($this->cache->path('saved.txt'), 'saved here: kept until sent');
        $this->assertFileDoesNotExist($this->cache->path('new.txt'), 'closed first: never made there, nor here');
        $this->assertSame('draft', \file_get_contents($this->cache->path('drafted.txt')), 'written since: not its stub');
    }

    public function testACopyNotReadLeavesWhatWasMadeAtItsStubOutsidePorta(): void
    {
        $files = $this->transport->filesystem($this->cache->dir);
        $files->listed($this->cache->dir);
        $files->listed($this->cache->path('docs'));
        $this->transport->hold = true;
        $this->transport->fail = ['other.txt' => 'permission denied', 'README.md' => 'permission denied', 'docs/a.md' => 'permission denied'];
        $files->copy($this->cache->path('other.txt'), $this->cache->path('drafted.txt'));
        $files->copy($this->cache->path('README.md'), $this->cache->path('folder'));
        $files->copy($this->cache->path('docs/a.md'), $this->cache->path('linked.txt'));
        \file_put_contents($this->cache->path('drafted.txt'), 'draft'); // in another editor, while the copy waits
        \unlink($this->cache->path('folder'));
        \mkdir($this->cache->path('folder'));
        \file_put_contents($this->cache->path('folder/inside.txt'), 'inside');
        \unlink($this->cache->path('linked.txt'));
        \symlink($this->cache->path('empty.txt'), $this->cache->path('linked.txt')); // empty, but a link
        $this->transport->release();

        $this->assertSame([], $this->transport->fail, 'each read refused');
        $this->assertTrue(\is_link($this->cache->path('linked.txt')), 'a link made there: not its stub');
        $this->assertSame('draft', \file_get_contents($this->cache->path('drafted.txt')), 'written outside Porta: not its stub');
        $this->assertSame('inside', \file_get_contents($this->cache->path('folder/inside.txt')), 'a folder made there: not its stub');
    }

    public function testACopyNotReadNeverTakesAwayAFileThroughALinkMadeSince(): void
    {
        $files = $this->transport->filesystem($this->cache->dir);
        $files->listed($this->cache->dir);
        $outside = new TempProject(['new.txt' => '']);
        $this->transport->hold = true;
        $this->transport->fail['other.txt'] = 'permission denied';
        $files->copy($this->cache->path('other.txt'), $this->cache->path('dst/new.txt'));
        \rename($this->cache->path('dst'), $this->cache->path('dst-was')); // outside Porta, while the copy waits
        \symlink($outside->dir, $this->cache->path('dst'));
        $this->transport->release();

        $this->assertFileExists($outside->path('new.txt'), 'outside the project: never Porta\'s to remove');
    }

    public function testACopyNotReadKeepsWhatWasSavedInItsStubAndMarksItNoMore(): void
    {
        $this->server->write('docs/a.md', content: 'docs a, longer');
        $disk = self::failingDisk();
        $files = $this->transport->filesystem($this->cache->dir, disk: $disk);
        $files->listed($this->cache->dir);
        $files->listed($this->cache->path('docs'));
        $this->transport->hold = true;
        $this->transport->fail['other.txt'] = 'permission denied';
        $files->copy($this->cache->path('other.txt'), $this->cache->path('y.txt'));
        $files->dumpFile($this->cache->path('y.txt'), content: 'mine'); // saved while the copy waits
        $this->transport->fail['y.txt'] = 'denied'; // and refused: only here
        $this->transport->release();
        $this->assertSame('mine', \file_get_contents($this->cache->path('y.txt')), 'saved there since: not the stub any more');

        $disk->fail = ['y.txt'];
        $files->copy($this->cache->path('docs/a.md'), $this->cache->path('y.txt'));
        $this->assertSame('mine', \file_get_contents($this->cache->path('y.txt')), 'nor marked one');
    }

    public function testAStubMovedWhoseCopyLandsIsAStubNoMore(): void
    {
        $this->server->write('docs/a.md', content: 'docs a, longer');
        $disk = self::failingDisk();
        $files = $this->transport->filesystem($this->cache->dir, disk: $disk);
        $files->listed($this->cache->dir);
        $files->listed($this->cache->path('docs'));
        $this->transport->hold = true;
        $files->copy($this->cache->path('other.txt'), $this->cache->path('moving.txt'));
        $files->rename($this->cache->path('moving.txt'), $this->cache->path('moved.txt'));
        $files->dumpFile($this->cache->path('moved.txt'), content: 'mine'); // saved there since: the copy lands under it
        \array_shift($this->transport->held)(); // the copy's fetch
        \array_shift($this->transport->held)(); // the rename
        $this->transport->fail['moved.txt'] = 'denied'; // the save after it is refused: only here
        $this->transport->release();
        $this->assertSame('other', \file_get_contents($this->server->path('moved.txt')));

        $disk->fail = ['moved.txt'];
        $files->copy($this->cache->path('docs/a.md'), $this->cache->path('moved.txt'));
        $this->assertSame('mine', \file_get_contents($this->cache->path('moved.txt')), 'landed under a save: not a stub');
    }

    public function testACopyWhoseStubWasDeletedOutsidePortaIsUndoneQuietly(): void
    {
        $disk = self::failingDisk();
        $files = $this->transport->filesystem($this->cache->dir, disk: $disk);
        $files->listed($this->cache->dir);
        $this->transport->hold = true;
        $files->copy($this->cache->path('other.txt'), $this->cache->path('new.txt'));
        \unlink($this->cache->path('new.txt')); // in a shell, while the copy waits
        $disk->fail = ['new.txt'];

        $this->transport->release(); // no PHP warning that the stub is not there: a toast, and undone

        $this->assertFileDoesNotExist($this->server->path('new.txt'));
    }

    public function testACopyOverAFileThatCannotBeWrittenLeavesWhatWasThere(): void
    {
        $disk = self::failingDisk();
        $this->server->write('other.txt', content: 'other, longer'); // a stamp of its own: the fake's is size and second
        $files = $this->transport->filesystem($this->cache->dir, disk: $disk);
        $files->listed($this->cache->dir);
        $files->available($this->cache->path('README.md'), static fn (): null => null); // fetched
        $files->available($this->cache->path('empty.txt'), static fn (): null => null); // fetched, and empty
        \file_put_contents($this->cache->path('mine.txt'), 'mine'); // made outside Porta: no index entry
        $disk->fail = ['README.md', 'mine.txt', 'empty.txt'];

        $files->copy($this->cache->path('other.txt'), $this->cache->path('README.md'));
        $files->copy($this->cache->path('other.txt'), $this->cache->path('mine.txt'));
        $files->copy($this->cache->path('other.txt'), $this->cache->path('empty.txt'));

        $this->assertSame("# hi\n", \file_get_contents($this->cache->path('README.md')), 'not the copy\'s to take away');
        $this->assertSame('mine', \file_get_contents($this->cache->path('mine.txt')));
        $this->assertFileExists($this->cache->path('empty.txt'), 'empty, but the server\'s: no stub of the copy\'s');
        $this->assertSame("# hi\n", \file_get_contents($this->server->path('README.md')), 'undone there too');
        $this->assertSame('⇅ example.org', $files->statusCells()[0]->text);
    }

    /** A disk whose dumpFile() fails for any path ending in one of $fail, as a full one does. */
    private static function failingDisk(): Filesystem
    {
        return new class extends Filesystem {
            /** @var list<string> */
            public array $fail = [];

            #[\Override]
            public function dumpFile(string $filename, $content): void
            {
                $this->full($filename);
                parent::dumpFile($filename, $content);
            }

            #[\Override]
            public function touch(string|iterable $files, ?int $time = null, ?int $atime = null): void
            {
                if (\is_string($files)) {
                    $this->full($files);
                }
                parent::touch($files, $time, $atime);
            }

            /** @var list<string> */
            public array $failRemove = [];

            /** @var list<string> */
            public array $failMkdir = [];

            #[\Override]
            public function mkdir(string|iterable $dirs, int $mode = 0o777): void
            {
                if (\is_string($dirs)) {
                    $this->full($dirs, $this->failMkdir);
                }
                parent::mkdir($dirs, $mode);
            }

            #[\Override]
            public function remove(string|iterable $files): void
            {
                if (\is_string($files)) {
                    $this->full($files, $this->failRemove);
                }
                parent::remove($files);
            }

            /** @param list<string>|null $fail */
            private function full(string $filename, ?array $fail = null): void
            {
                foreach ($fail ?? $this->fail as $end) {
                    if (\str_ends_with($filename, $end)) {
                        throw new IOException('No space left on device', path: $filename);
                    }
                }
            }
        };
    }

    public function testALinkMovedInIsRefusedBeforeAnythingMoves(): void
    {
        $outside = new TempProject(['real.md' => 'real']);
        \symlink('nowhere', $outside->path('link.md'));
        $files = $this->transport->filesystem($this->cache->dir);
        $files->listed($this->cache->dir);

        try {
            $files->rename($outside->path('link.md'), $this->cache->path('README.md'), overwrite: true);
            $this->fail('moved in');
        } catch (IOException $e) {
            $this->assertStringContainsString('is a link', $e->getMessage());
        }

        $this->assertTrue(\is_link($outside->path('link.md')), 'still where it was');
        $this->assertSame("# hi\n", \file_get_contents($this->server->path('README.md')), 'not removed with nothing in its place');
        $files->rename($outside->path('real.md'), $this->cache->path('real.md'));
        $this->assertSame('real', \file_get_contents($this->server->path('real.md')), 'a file is moved in as before');
    }

    public function testALinkInAFolderMovedInIsNotWalked(): void
    {
        $outside = new TempProject(['dir/kept.md' => 'kept']);
        \symlink('.', $outside->path('dir/self'));
        $files = $this->transport->filesystem($this->cache->dir);
        $files->listed($this->cache->dir);

        $files->rename($outside->path('dir'), $this->cache->path('dir'));

        $this->assertSame('kept', \file_get_contents($this->server->path('dir/kept.md')));
        $this->assertSame([], \preg_grep('#dir/self#', $this->transport->calls));
        $files->rename($this->cache->path('dir/self'), $this->cache->path('dir/me'));
        $this->assertTrue(\is_link($this->cache->path('dir/me')), 'a link here moves where it is');
    }

    public function testAFolderIsNotCopiedIntoItselfThroughALink(): void
    {
        $files = $this->transport->filesystem($this->cache->dir);
        $files->listed($this->cache->dir);
        $files->listed($this->cache->path('docs'));
        \symlink('..', $this->cache->path('docs/up'));

        try {
            $files->copy($this->cache->path('docs/up'), $this->cache->path('dst/up'));
            $this->fail('copied into itself');
        } catch (IOException $e) {
            $this->assertStringContainsString('is inside', $e->getMessage());
        }

        $this->assertFileDoesNotExist($this->cache->path('dst/up'));
        $into = static function (string $source, string $target) use ($files): void {
            try {
                $files->copy($source, $target);
                self::fail('copied into itself: '.$target);
            } catch (IOException $e) {
                self::assertStringContainsString('is inside', $e->getMessage());
            }
        };
        $into($this->cache->path('docs/up'), $this->cache->path('dst/new/deeper/up')); // under folders not made yet
        $this->assertFileDoesNotExist($this->cache->path('dst/new'));
        \mkdir($this->cache->path('docs/sub'));
        \symlink($this->cache->path('docs/sub'), $this->cache->path('dst/docs'));
        $into($this->cache->path('docs'), $this->cache->path('dst/docs')); // a target linked into the source
        \unlink($this->cache->path('dst/docs'));
        if (\file_exists($this->cache->path('DOCS'))) { // a disk that ignores case
            $into($this->cache->path('docs'), $this->cache->path('DOCS/inner'));
        }
        $files->copy($this->cache->path('docs'), $this->cache->path('dst/docs'));
        $this->assertFileExists($this->cache->path('dst/docs/a.md'), 'a folder copied beside itself is copied');
    }

    public function testARefusedCopyOfAPlaceholderLeavesWhatWasRefusedThereKept(): void
    {
        $files = $this->transport->filesystem($this->cache->dir);
        $files->listed($this->cache->dir);
        $files->available($this->cache->path('README.md'), static fn (): null => null);
        $this->server->write('README.md', content: "# theirs, longer\n");
        $files->dumpFile($this->cache->path('README.md'), content: 'mine'); // a conflict: kept
        $this->transport->fail['other.txt'] = 'denied'; // the copy cannot read its original

        $files->copy($this->cache->path('other.txt'), $this->cache->path('README.md'));

        $this->assertSame('mine', \file_get_contents($this->cache->path('README.md')));
        $this->assertSame('⇅ example.org ⇡1', $files->statusCells()[0]->text, 'still not on the server: still said');
    }

    public function testAFolderCopiedFromOutsideOverAnotherLeavesWhatOnlyThatOneHeld(): void
    {
        $outside = new TempProject(['docs/new.md' => 'new']);
        $files = $this->transport->filesystem($this->cache->dir);
        $files->listed($this->cache->dir);
        $files->listed($this->cache->path('dst'));

        $files->copy($outside->path('docs'), $this->cache->path('dst'));

        $this->assertSame('keep', \file_get_contents($this->server->path('dst/keep.md')), 'never fetched here: not sent back empty');
        $this->assertSame('new', \file_get_contents($this->server->path('dst/new.md')));
    }

    public function testAFolderCopiedOverAnotherLeavesItsOwnFilesAsTheyAre(): void
    {
        $files = $this->transport->filesystem($this->cache->dir);
        $files->listed($this->cache->dir);
        $files->listed($this->cache->path('docs'));
        $files->listed($this->cache->path('dst'));
        $files->available($this->cache->path('dst/keep.md'), static fn (): null => null); // fetched, untouched
        $this->server->write('dst/keep.md', content: 'keep, changed there since');
        $this->transport->fail['README.md dst/p.md'] = 'denied';
        $files->rename($this->cache->path('README.md'), $this->cache->path('dst/p.md')); // refused: kept
        $this->assertSame('⇅ example.org ⇡1', $files->statusCells()[0]->text);

        $this->cache->write('dst/sub/made.md', content: 'made');
        $files->copy($this->cache->path('docs'), $this->cache->path('dst'));

        $this->assertSame('keep, changed there since', \file_get_contents($this->server->path('dst/keep.md')), 'not sent: no conflict over a file the copy never touched');
        $this->assertSame('⇅ example.org ⇡1', $files->statusCells()[0]->text, 'what was refused there is still kept');
        $this->assertFalse($files->listed($this->cache->path('dst/sub')), 'a folder only found there, never listed: still to list');
        $this->assertFileExists($this->server->path('dst/sub/made.md'), 'made here outside Porta, never on the server: sent');
    }

    public function testAFolderCopiedOverAnotherLeavesWhatOnlyThatOneHeld(): void
    {
        $files = $this->transport->filesystem($this->cache->dir);
        $files->listed($this->cache->dir);
        $files->listed($this->cache->path('docs'));
        $files->listed($this->cache->path('dst'));

        $files->copy($this->cache->path('docs'), $this->cache->path('dst'));

        $this->assertSame('keep', \file_get_contents($this->server->path('dst/keep.md')), 'never fetched here: not sent back empty');
        $this->assertSame('a', \file_get_contents($this->server->path('dst/a.md')), 'what was copied is there');
    }

    /** README.md saved over a change on the server: refused as a conflict, the server's copy being looked at — that answer held. */
    private function inConflict(StatusBarWidget $status): RemoteFilesystem
    {
        $files = $this->transport->filesystem($this->cache->dir, $status);
        $files->listed($this->cache->dir);
        $files->available($this->cache->path('README.md'), static fn (): null => null);
        $this->server->write('README.md', content: "# someone else, longer\n");
        $this->transport->hold = true;
        $files->dumpFile($this->cache->path('README.md'), content: 'mine');
        \array_shift($this->transport->held)();

        return $files;
    }

    private function emptyServerDst(): void
    {
        \unlink($this->server->path('dst/sub/s.md'));
        \rmdir($this->server->path('dst/sub'));
        \unlink($this->server->path('dst/keep.md'));
    }
}
