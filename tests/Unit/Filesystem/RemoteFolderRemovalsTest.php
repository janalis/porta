<?php

declare(strict_types=1);

namespace Porta\Tests\Unit\Filesystem;

use PHPUnit\Framework\TestCase;
use Porta\Filesystem\RemoteFilesystem;
use Porta\Filesystem\RemoteStamp;
use Porta\Tests\Support\FakeRemoteTransport;
use Porta\Tests\Support\StatusReads;
use Porta\Tests\Support\TempProject;
use Porta\Widget\StatusBarWidget;
use Symfony\Component\Filesystem\Filesystem;

/**
 * A folder removed here is removed there only as this session's listings
 * showed it: what someone put in it since, or changed, is not deleted with
 * it unseen. A folder whose listing never landed whole is removed as before.
 */
final class RemoteFolderRemovalsTest extends TestCase
{
    use StatusReads;

    /** Held for the test's length: dropped, a TempProject deletes its tree. */
    private TempProject $server;
    private TempProject $cache;
    private FakeRemoteTransport $transport;
    private StatusBarWidget $status;
    private RemoteFilesystem $files;

    protected function setUp(): void
    {
        $this->server = new TempProject(['README.md' => "# hi\n", 'docs/a.md' => 'a', 'docs/empty.md' => '', 'docs/sub/b.md' => 'b', 'docs/sub/deep/c.md' => 'c']);
        $this->cache = new TempProject();
        $this->transport = new FakeRemoteTransport($this->server->dir);
        $this->status = new StatusBarWidget();
        $this->files = $this->transport->filesystem($this->cache->dir, $this->status);
        $this->files->listed($this->cache->dir);
        $this->files->listed($this->cache->path('docs'));
    }

    public function testAFolderAsItWasListedIsRemovedAfterItsListingIsAsked(): void
    {
        $this->files->listed($this->cache->path('docs/sub'));
        $this->transport->calls = [];

        $this->files->remove($this->cache->path('docs'));

        $this->assertDirectoryDoesNotExist($this->server->path('docs'));
        $this->assertSame(['list docs', 'list docs/sub', 'rmdir docs'], $this->transport->calls);
    }

    /** What someone put in it since: not removed, said, and shown with the next listing. */
    public function testAFolderSomeonePutAFileInSinceIsNotRemoved(): void
    {
        $this->server->write('docs/theirs.md', content: 'theirs');

        $this->files->remove($this->cache->path('docs'));

        $this->assertSame('theirs', \file_get_contents($this->server->path('docs/theirs.md')));
        $this->assertFileExists($this->server->path('docs/a.md'), 'nothing of it removed');
        $this->assertSame('Cannot change docs on the server: docs/theirs.md is on the server as it never was here: not removed', $this->flashText($this->status));
        $this->files->poll();
        $this->assertDirectoryExists($this->cache->path('docs'), 'back with the next listing');
        $this->files->listed($this->cache->path('docs'));
        $this->assertFileExists($this->cache->path('docs/theirs.md'), 'theirs in it, listed');
    }

    public function testAFolderWithAFileChangedSinceIsNotRemoved(): void
    {
        $this->server->write('docs/a.md', content: 'a, theirs, longer');

        $this->files->remove($this->cache->path('docs'));

        $this->assertSame('a, theirs, longer', \file_get_contents($this->server->path('docs/a.md')));
    }

    /** As its listing gave it, a file is told by its time too: one changed there to the same size is not removed. */
    public function testAFileChangedToTheSameSizeSinceItsListingIsNotRemoved(): void
    {
        $this->server->write('docs/a.md', content: 'b');
        \touch($this->server->path('docs/a.md'), \time() + 60);

        $this->files->remove($this->cache->path('docs'));

        $this->assertSame('b', \file_get_contents($this->server->path('docs/a.md')));
    }

    /** A file moved over another keeps its own listing's stamp, not the one it replaced: our move is no change of theirs. */
    public function testAFileMovedOverAnotherInItIsRemovedWithIt(): void
    {
        $this->files->rename($this->cache->path('docs/a.md'), $this->cache->path('docs/empty.md'), overwrite: true);

        $this->files->remove($this->cache->path('docs'));

        $this->assertDirectoryDoesNotExist($this->server->path('docs'));
    }

    /** A folder moved is told by size till listed again: a server that renames by copying gives every file a new time. */
    public function testAFolderMovedIsToldBySizeTillListedAgain(): void
    {
        $this->files->rename($this->cache->path('docs'), $this->cache->path('moved'));
        \touch($this->server->path('moved/a.md'), \time() + 60);

        $this->files->remove($this->cache->path('moved'));

        $this->assertDirectoryDoesNotExist($this->server->path('moved'));
    }

    /** A listing that found theirs newer than what was fetched told nothing seen here: their change is not removed unseen. */
    public function testAFileListedNewerThanFetchedIsNotRemovedBeforeItLands(): void
    {
        $this->files->available($this->cache->path('docs/a.md'), static fn (): null => null);
        $this->server->write('docs/a.md', content: 'abcdef, theirs');
        $this->transport->fail['docs/a.md'] = 'refused';
        $this->transport->calls = [];
        $this->files->poll();
        $this->assertContains('list docs', $this->transport->calls, 'listed again, theirs found newer');

        $this->files->remove($this->cache->path('docs'));

        $this->assertSame('abcdef, theirs', \file_get_contents($this->server->path('docs/a.md')));
    }

    /** A walk that lands a file at the stamp its listing gave says nothing new of it: still told by that listing's time. */
    public function testAWalkAtTheSameStampKeepsItsListingsTime(): void
    {
        $this->transport->walks = true;
        $this->transport->calls = [];
        $this->files->poll();
        $this->assertContains('walk ', $this->transport->calls, 'walked');
        $this->server->write('docs/a.md', content: 'b');
        \touch($this->server->path('docs/a.md'), \time() + 60);

        $this->files->remove($this->cache->path('docs'));

        $this->assertSame('b', \file_get_contents($this->server->path('docs/a.md')));
    }

    /** Saved here, then found newer there by a listing — to the same size — its fetch on its way: not removed till theirs lands. */
    public function testAFileSavedThenFoundNewerAtTheSameSizeIsNotRemovedWhileItsFetchIsOnItsWay(): void
    {
        $this->files->available($this->cache->path('docs/a.md'), static fn (): null => null);
        $this->files->dumpFile($this->cache->path('docs/a.md'), content: 'mine');
        $this->server->write('docs/a.md', content: 'them');
        \touch($this->server->path('docs/a.md'), \time() + 60);
        $this->transport->hold = true;
        $this->transport->calls = [];
        $this->files->poll();
        while (!\in_array('fetch docs/a.md', $this->transport->calls, strict: true) && [] !== $this->transport->held) {
            \array_shift($this->transport->held)(); // the listings answer, till theirs is asked for
        }
        $this->transport->hold = false; // the fetch stays on its way

        $this->files->remove($this->cache->path('docs'));

        $this->assertSame('them', \file_get_contents($this->server->path('docs/a.md')));
        $this->assertSame('Cannot change docs on the server: docs/a.md changed on the server and is still on its way here: not removed', $this->flashText($this->status));
    }

    /** A file just opened, its fetch on its way, is no newer copy found there: removed with it. */
    public function testAFileOpenedWithItsFetchOnItsWayIsRemovedWithIt(): void
    {
        $this->transport->hold = true;
        $this->files->available($this->cache->path('docs/a.md'), static fn (): null => null);
        $this->transport->hold = false; // the fetch stays on its way

        $this->files->remove($this->cache->path('docs'));

        $this->assertDirectoryDoesNotExist($this->server->path('docs'));
    }

    /** Found newer, its fetch refused: told by size again — the server will not send theirs, and a removal is not refused for good. */
    public function testAFileFoundNewerWhoseFetchWasRefusedIsToldBySize(): void
    {
        $this->files->available($this->cache->path('docs/a.md'), static fn (): null => null);
        $this->files->dumpFile($this->cache->path('docs/a.md'), content: 'mine');
        \touch($this->server->path('docs/a.md'), \time() + 60);
        $this->transport->fail['docs/a.md'] = 'refused';
        $this->files->poll();

        $this->files->remove($this->cache->path('docs'));

        $this->assertDirectoryDoesNotExist($this->server->path('docs'));
    }

    /** A file saved here since its listing is ours there: removed with it. */
    public function testAFileSavedSinceItsListingIsRemovedWithIt(): void
    {
        $this->files->available($this->cache->path('docs/a.md'), static fn (): null => null);
        $this->files->dumpFile($this->cache->path('docs/a.md'), content: 'mine, longer');

        $this->files->remove($this->cache->path('docs'));

        $this->assertDirectoryDoesNotExist($this->server->path('docs'));
    }

    /** A folder in it listed too is asked too, deepest last. */
    public function testAFolderWithSomethingNewInAListedFolderInItIsNotRemoved(): void
    {
        $this->files->listed($this->cache->path('docs/sub'));
        $this->server->write('docs/sub/theirs.md', content: 'theirs');

        $this->files->remove($this->cache->path('docs'));

        $this->assertFileExists($this->server->path('docs/sub/theirs.md'));
        $this->assertStringContainsString('docs/sub/theirs.md is on the server as it never was here', $this->flashText($this->status));
    }

    /** `.` and `..` from a transport that lists them are no names never shown: as reconcile() never lands them. */
    public function testDotsATransportListsAreNotAsked(): void
    {
        $this->transport->listsDots = true;

        $this->files->remove($this->cache->path('docs'));

        $this->assertDirectoryDoesNotExist($this->server->path('docs'));
    }

    /** A removal of ours in it, or a rename away, leaves nothing there: the rest is asked all the same. */
    public function testAFolderWithARemovalOrMoveOfOursInItStillToLandIsAsked(): void
    {
        $this->transport->hold = true;
        $this->files->remove($this->cache->path('docs/a.md'));
        $this->files->rename($this->cache->path('docs/empty.md'), $this->cache->path('moved.md'));
        $this->server->write('docs/theirs.md', content: 'theirs');
        $this->files->remove($this->cache->path('docs'));

        $this->transport->release();

        $this->assertFileExists($this->server->path('docs/theirs.md'));
        $this->assertFileExists($this->server->path('moved.md'), 'the rename went');
        $this->assertFileDoesNotExist($this->server->path('docs/a.md'), 'the removal went');
    }

    /** One never listed this session was never shown whole: what is in it is not asked, as before. */
    public function testWhatIsInAFolderNeverListedIsNotAsked(): void
    {
        $this->server->write('docs/sub/theirs.md', content: 'theirs');

        $this->files->remove($this->cache->path('docs'));

        $this->assertDirectoryDoesNotExist($this->server->path('docs'));
    }

    public function testAFolderNeverListedIsRemovedUnasked(): void
    {
        $this->transport->calls = [];

        $this->files->remove($this->cache->path('docs/sub'));

        $this->assertDirectoryDoesNotExist($this->server->path('docs/sub'));
        $this->assertSame(['rmdir docs/sub'], $this->transport->calls);
    }

    /** A folder someone made in it is no more what was shown than a file. */
    public function testAFolderSomeoneMadeAFolderInSinceIsNotRemoved(): void
    {
        \mkdir($this->server->path('docs/theirs'));

        $this->files->remove($this->cache->path('docs'));

        $this->assertDirectoryExists($this->server->path('docs/theirs'));
    }

    /** A file turned into a folder is not what was shown, whatever stamp a listing gives the folder. */
    public function testAFileTurnedIntoAFolderWithItsStampIsNotRemoved(): void
    {
        $this->transport->listedAs['docs/a.md'] = $this->transport->stamp('docs/a.md');
        \unlink($this->server->path('docs/a.md'));
        \mkdir($this->server->path('docs/a.md'));

        $this->files->remove($this->cache->path('docs'));

        $this->assertDirectoryExists($this->server->path('docs/a.md'));
    }

    /** Once a conflict in it was said, it is removed knowing: theirs goes, as a file's does. */
    public function testAFolderWithAConflictSaidInItIsRemoved(): void
    {
        $this->files->available($this->cache->path('docs/a.md'), static fn (): null => null);
        $this->server->write('docs/a.md', content: 'a, theirs, longer');
        $this->files->dumpFile($this->cache->path('docs/a.md'), content: 'mine');

        $this->files->remove($this->cache->path('docs'));

        $this->assertDirectoryDoesNotExist($this->server->path('docs'));
    }

    /** A file turned into a folder, or a folder into a file, is not what was shown. */
    public function testAFileOrFolderTurnedIntoTheOtherIsNotRemoved(): void
    {
        \unlink($this->server->path('docs/a.md'));
        $this->server->write('docs/a.md/theirs.md', content: 'theirs');
        $this->files->remove($this->cache->path('docs'));
        $this->assertFileExists($this->server->path('docs/a.md/theirs.md'), 'a file turned folder');

        $this->files->poll();
        $this->files->listed($this->cache->path('docs'));
        new Filesystem()->remove($this->server->path('docs/sub'));
        $this->server->write('docs/sub', content: 'theirs');
        $this->files->remove($this->cache->path('docs'));
        $this->assertFileExists($this->server->path('docs/sub'), 'a folder turned file');
    }

    /** Fetched since its listing, a file's size is asked, not its time: a listing and a fetch may read times otherwise (an FTP MLSD and its HEAD). */
    public function testAFileFetchedSinceWhoseTimeAListingReadsOtherwiseIsTheSame(): void
    {
        $this->listedFromTheStartAs(new RemoteStamp(1, mtime: 12_345));
        $this->files->available($this->cache->path('docs/a.md'), static fn (): null => null);

        $this->files->remove($this->cache->path('docs'));

        $this->assertDirectoryDoesNotExist($this->server->path('docs'));
    }

    /** A folder in it gone there since holds nothing to keep: the rest is asked, and it is removed. */
    public function testAListedFolderInItGoneSinceIsNotAsked(): void
    {
        $this->files->listed($this->cache->path('docs/sub'));
        $this->files->listed($this->cache->path('docs/sub/deep'));
        new Filesystem()->remove($this->server->path('docs/sub'));
        $this->transport->calls = [];

        $this->files->remove($this->cache->path('docs'));

        $this->assertDirectoryDoesNotExist($this->server->path('docs'));
        $this->assertSame(['list docs', 'list docs/sub', 'list docs', 'rmdir docs'], $this->transport->calls, 'nor what it held');
    }

    /** A file someone put in its place is theirs: refused. */
    public function testAFolderAFileWasPutInThePlaceOfIsNotRemoved(): void
    {
        new Filesystem()->remove($this->server->path('docs'));
        $this->server->write('docs', content: 'theirs');

        $this->files->remove($this->cache->path('docs'));

        $this->assertSame('theirs', \file_get_contents($this->server->path('docs')));
    }

    /** Its folder's listing failing too, it may be there still: refused. */
    public function testAFolderWhoseListingAndItsFoldersFailIsNotRemoved(): void
    {
        $this->transport->fail['docs'] = 'docs: permission denied';
        $this->transport->fail[''] = 'lost';

        $this->files->remove($this->cache->path('docs'));

        $this->assertFileExists($this->server->path('docs/a.md'));
    }

    /** Asked and not answered: not removed, the listing's failure said. */
    public function testAFolderWhoseListingFailsIsNotRemoved(): void
    {
        $this->transport->fail['docs'] = 'docs: permission denied';

        $this->files->remove($this->cache->path('docs'));

        $this->assertFileExists($this->server->path('docs/a.md'));
        $this->assertSame('Cannot change docs on the server: docs: permission denied', $this->flashText($this->status));
    }

    /** A save in it still waiting is dropped by the removal: what is there is asked all the same. */
    public function testAFolderWithASaveInItStillWaitingIsAskedAllTheSame(): void
    {
        $this->transport->hold = true;
        $this->files->dumpFile($this->cache->path('README.md'), content: 'mine, first');
        $this->files->dumpFile($this->cache->path('docs/mine.md'), content: 'mine');
        $this->server->write('docs/theirs.md', content: 'theirs');
        $this->files->remove($this->cache->path('docs'));

        $this->transport->release();

        $this->assertFileExists($this->server->path('docs/theirs.md'));
    }

    /** A save of ours queued in it before a rename of a folder above it counts under the old name: not asked, as before. */
    public function testAFolderWithASaveQueuedBeforeARenameAboveItIsRemovedUnasked(): void
    {
        $this->files->listed($this->cache->path('docs/sub'));
        $this->transport->hold = true;
        $this->files->dumpFile($this->cache->path('README.md'), content: 'mine, first');
        $this->files->dumpFile($this->cache->path('docs/sub/b.md'), content: 'mine, longer than theirs');
        $this->files->rename($this->cache->path('docs'), $this->cache->path('moved'));
        $this->files->remove($this->cache->path('moved/sub'));

        $this->transport->release();

        $this->assertDirectoryDoesNotExist($this->server->path('moved/sub'));
    }

    /** A listing with no size for a file fetched since — an MLSD without the fact — reads 0: not taken for a change. */
    public function testAFileFetchedSinceListedWithNoSizeIsTheSame(): void
    {
        $this->listedFromTheStartAs(new RemoteStamp(0, mtime: 0));
        $this->files->available($this->cache->path('docs/a.md'), static fn (): null => null);

        $this->files->remove($this->cache->path('docs'));

        $this->assertDirectoryDoesNotExist($this->server->path('docs'));
    }

    /** With a change of ours in it still on its way, what is there is about to be ours: removed unasked, as a file is. */
    public function testAFolderWithAChangeOfOursOnItsWayIsRemovedUnasked(): void
    {
        $this->transport->hold = true;
        $this->files->dumpFile($this->cache->path('docs/mine.md'), content: 'mine');
        $this->files->remove($this->cache->path('docs'));

        $this->transport->release();

        $this->assertDirectoryDoesNotExist($this->server->path('docs'));
    }

    /** docs/a.md listed at $stamp from the start, as a server whose listing reads another time than its fetch: the project opened again. */
    private function listedFromTheStartAs(RemoteStamp $stamp): void
    {
        $this->transport->listedAs['docs/a.md'] = $stamp;
        new Filesystem()->remove($this->cache->path('.porta'));
        $this->files = $this->transport->filesystem($this->cache->dir, $this->status);
        $this->files->listed($this->cache->dir);
        $this->files->listed($this->cache->path('docs'));
    }
}
