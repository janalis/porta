<?php

declare(strict_types=1);

namespace Porta\Tests\Unit\Filesystem;

use PHPUnit\Framework\TestCase;
use Porta\Filesystem\RemoteFilesystem;
use Porta\Filesystem\RemoteIndex;
use Porta\Tests\Support\FakeRemoteTransport;
use Porta\Tests\Support\PumpsLoop;
use Porta\Tests\Support\StatusReads;
use Porta\Tests\Support\TempProject;
use Porta\Widget\StatusBarWidget;
use Symfony\Component\Filesystem\Exception\IOException;
use Symfony\Component\Filesystem\Filesystem;

/**
 * A link here is the user's — Porta makes none in the cache: nothing the
 * server answers is written, made or taken away through one, and one at a
 * name the index never knew is refused, never removed.
 */
final class RemoteLinkOfTheUsersTest extends TestCase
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

    private function index(): RemoteIndex
    {
        return new RemoteIndex($this->cache->dir);
    }

    public function testALinkOfTheUsersAtANameTheIndexNeverKnewIsRefusedNotRemoved(): void
    {
        $status = new StatusBarWidget();
        $outside = $this->cache->path('.porta/elsewhere');
        \mkdir($outside, recursive: true);
        \symlink($outside, $this->cache->path('vendor')); // the user's: never known
        $this->server->write('vendor/x.php', content: '<?php');
        $files = $this->transport->filesystem($this->cache->dir, $status);

        $files->listed($this->cache->dir);

        $this->assertTrue(\is_link($this->cache->path('vendor')), 'kept');
        $this->assertStringContainsString('vendor', $this->flashText($status), 'refused, and said');
    }

    public function testALinkOfTheUsersWhereTheServerHasAFileIsRefusedNotFollowed(): void
    {
        $status = new StatusBarWidget();
        $outside = new TempProject(); // a folder that is: a touch through the link would land there
        $elsewhere = $outside->path('elsewhere.md');
        \symlink($elsewhere, $this->cache->path('README.md')); // the user's, dangling: never known
        $files = $this->transport->filesystem($this->cache->dir, $status);

        $files->listed($this->cache->dir);

        $this->assertFileDoesNotExist($elsewhere, 'not touched through the link');
        $this->assertTrue(\is_link($this->cache->path('README.md')), 'kept');
        $this->assertNull($this->index()->get('README.md'), 'not the server\'s');
    }

    public function testAFetchThatLandsWhereALinkOfTheUsersNowIsWritesNothingThroughIt(): void
    {
        $status = new StatusBarWidget();
        $files = $this->transport->filesystem($this->cache->dir, $status);
        $files->listed($this->cache->dir);
        $outside = new TempProject(['bashrc' => 'the user\'s']);
        $this->transport->hold = true;
        $told = [];
        $files->available(
            $this->cache->path('README.md'),
            static function () use (&$told): void {
                $told[] = 'here';
            },
            static function () use (&$told): void {
                $told[] = 'not';
            },
        );
        \unlink($this->cache->path('README.md')); // the placeholder, swapped while its fetch is on its way
        \symlink($outside->path('bashrc'), $this->cache->path('README.md'));

        while ([] !== $this->transport->held) {
            \array_shift($this->transport->held)();
        }

        $this->assertSame('the user\'s', \file_get_contents($outside->path('bashrc')), 'never written through');
        $this->assertTrue(\is_link($this->cache->path('README.md')));
        $this->assertSame(['not'], $told, 'told: not opened as the server\'s, nor left waiting');
        $this->assertStringContainsString('README.md', $this->flashText($status));
    }

    public function testAListingOfAKnownFolderNowALinkOfTheUsersTakesNothingAwayThroughIt(): void
    {
        $files = $this->transport->filesystem($this->cache->dir);
        $files->listed($this->cache->dir);
        $files->listed($this->cache->path('dst'));
        $files->listed($this->cache->path('dst/sub'));
        $files->poll(); // the session's first round
        $this->transport->hold = true;
        $polls = 0;
        do { // the others answered as they come: one held holds the poll
            while ([] !== $this->transport->held) {
                \array_shift($this->transport->held)();
            }
            $this->transport->calls = [];
            $files->poll();
            $this->assertLessThan(20, ++$polls, 'dst is listed in turn');
        } while (!\in_array('list dst', $this->transport->calls, strict: true));
        $outside = new TempProject(['keep.md' => 'the user\'s', 'sub/s.md' => 'the user\'s']);
        new Filesystem()->remove($this->cache->path('dst'));
        \symlink($outside->dir, $this->cache->path('dst')); // swapped while its listing is on its way
        \unlink($this->server->path('dst/keep.md')); // gone there: known here, under the link
        new Filesystem()->remove($this->server->path('dst/sub'));
        $this->server->write('dst/sub', content: 'a file now'); // a known folder made a file: room made under the link

        $this->transport->held[\array_search('list dst', $this->transport->calls, strict: true)]();

        $this->assertSame('the user\'s', \file_get_contents($outside->path('keep.md')), 'not taken away through it');
        $this->assertSame('the user\'s', \file_get_contents($outside->path('sub/s.md')), 'no room made through it');
    }

    public function testAPlaceholderCopiedIntoAFolderOfTheUsersLinkedHereIsRefusedBeforeAnyStub(): void
    {
        $files = $this->transport->filesystem($this->cache->dir);
        $files->listed($this->cache->dir);
        $outside = new TempProject();
        \symlink($outside->dir, $this->cache->path('lib'));

        try {
            $files->copy($this->cache->path('README.md'), $this->cache->path('lib/README.md'));
            $this->fail('refused: no server copy lands through a link');
        } catch (IOException $e) {
            $this->assertStringContainsString('through a link', $e->getMessage());
        }

        $this->assertFileDoesNotExist($outside->path('README.md'), 'no stub left there');
    }

    public function testACopyThatLandsWhereALinkOfTheUsersNowIsWritesNothingThroughIt(): void
    {
        $status = new StatusBarWidget();
        $files = $this->transport->filesystem($this->cache->dir, $status);
        $files->listed($this->cache->dir);
        $files->listed($this->cache->path('dst'));
        $outside = new TempProject(['bashrc' => 'the user\'s']);
        $this->transport->hold = true;
        $files->copy($this->cache->path('README.md'), $this->cache->path('dst/copy.md')); // a placeholder: read there first
        \unlink($this->cache->path('dst/copy.md')); // its stub, swapped while the read is on its way
        \symlink($outside->path('bashrc'), $this->cache->path('dst/copy.md'));

        while ([] !== $this->transport->held) {
            \array_shift($this->transport->held)();
        }

        $this->assertSame('the user\'s', \file_get_contents($outside->path('bashrc')), 'never written through');
        $this->assertFileDoesNotExist($this->server->path('dst/copy.md'), 'not written here: not sent');
    }

    public function testAListingThatLandsInAKnownFolderNowALinkOfTheUsersWritesNothingThroughIt(): void
    {
        $files = $this->transport->filesystem($this->cache->dir);
        $files->listed($this->cache->dir);
        $files->listed($this->cache->path('dst'));
        $files->poll(); // the session's first round
        $outside = new TempProject();
        $this->server->write('dst/new.md', content: 'new');
        $this->transport->hold = true;
        $this->transport->calls = [];
        $polls = 0;
        while (!\in_array('list dst', $this->transport->calls, strict: true)) {
            $files->poll();
            $this->assertLessThan(20, ++$polls, 'dst is listed in turn');
        }
        new Filesystem()->remove($this->cache->path('dst'));
        \symlink($outside->dir, $this->cache->path('dst')); // a known folder, swapped while its listing is on its way

        $this->transport->held[\array_search('list dst', $this->transport->calls, strict: true)]();

        $this->assertSame([], \array_values(\array_diff((array) \scandir($outside->dir), ['.', '..'])), 'nothing landed through it');
    }

    public function testAPlaceholderCopiedOntoALinkOfTheUsersDeepInTheTargetIsRefusedBeforeAnyStub(): void
    {
        $files = $this->transport->filesystem($this->cache->dir);
        $files->listed($this->cache->dir);
        $files->listed($this->cache->path('docs')); // docs/a.md: a placeholder
        $outside = new TempProject();
        \mkdir($this->cache->path('dst/docs')); // the user's, merged onto
        \symlink($outside->path('a.md'), $this->cache->path('dst/docs/a.md'));

        try {
            $files->copy($this->cache->path('docs'), $this->cache->path('dst/docs'));
            $this->fail('refused: its server copy would land through a link');
        } catch (IOException $e) {
            $this->assertStringContainsString('through a link', $e->getMessage());
        }

        $this->assertFileDoesNotExist($outside->path('a.md'), 'no stub through it');
    }

    public function testAPlaceholderMovedIntoAFolderOfTheUsersLinkedHereIsRefused(): void
    {
        $files = $this->transport->filesystem($this->cache->dir);
        $files->listed($this->cache->dir);
        $outside = new TempProject();
        \symlink($outside->dir, $this->cache->path('lib'));

        try {
            $files->rename($this->cache->path('README.md'), $this->cache->path('lib/README.md'));
            $this->fail('refused: an empty stub there, never to be fetched through the link');
        } catch (IOException $e) {
            $this->assertStringContainsString('not fetched', $e->getMessage());
        }

        $this->assertFileDoesNotExist($outside->path('README.md'));
        $this->assertFileExists($this->server->path('README.md'));
    }

    public function testAPlaceholderMovedOutOfTheProjectIsRefusedAndTheServersCopyKept(): void
    {
        $files = $this->transport->filesystem($this->cache->dir);
        $files->listed($this->cache->dir);
        $files->listed($this->cache->path('docs'));
        $outside = new TempProject();

        try {
            $files->rename($this->cache->path('docs'), $outside->path('docs')); // a.md in it never fetched
            $this->fail('refused: the server\'s copy would go, and only an empty file come out');
        } catch (IOException $e) {
            $this->assertStringContainsString('a.md', $e->getMessage());
        }

        $this->assertFileExists($this->server->path('docs/a.md'), 'not removed there');
        $this->assertDirectoryDoesNotExist($outside->path('docs'));
        $this->assertDirectoryExists($this->cache->path('docs'));
    }

    public function testAFolderNeverListedHereMovedOutOfTheProjectIsRefusedAndTheServersCopyKept(): void
    {
        $files = $this->transport->filesystem($this->cache->dir);
        $files->listed($this->cache->dir); // docs/ made here, empty: what is in it never seen
        $outside = new TempProject();

        try {
            $files->rename($this->cache->path('docs'), $outside->path('docs'));
            $this->fail('refused: the server\'s docs/a.md would go with it');
        } catch (IOException $e) {
            $this->assertStringContainsString('not fetched', $e->getMessage());
        }

        $this->assertFileExists($this->server->path('docs/a.md'));
    }

    public function testAFolderAllFetchedMovesOutOfTheProject(): void
    {
        $files = $this->transport->filesystem($this->cache->dir);
        $files->listed($this->cache->dir);
        $files->listed($this->cache->path('docs'));
        $files->available($this->cache->path('docs/a.md'), static fn (): null => null);
        $outside = new TempProject();

        $files->rename($this->cache->path('docs'), $outside->path('docs'));

        $this->assertSame('a', \file_get_contents($outside->path('docs/a.md')), 'all of it here: moved out whole');
        $this->assertDirectoryDoesNotExist($this->server->path('docs'), 'and gone there, as a move out does');
    }

    public function testAFolderThatCannotBeListedIsNotMovedOutOfTheProject(): void
    {
        $files = $this->transport->filesystem($this->cache->dir);
        $files->listed($this->cache->dir);
        $files->listed($this->cache->path('docs'));
        $files->available($this->cache->path('docs/a.md'), static fn (): null => null);
        $outside = new TempProject();
        \chmod($this->cache->path('docs'), permissions: 0o300); // searched, not listed: what is in it cannot be asked
        try {
            $files->rename($this->cache->path('docs'), $outside->path('docs'));
            $this->fail('refused');
        } catch (IOException $e) {
            $this->assertStringContainsString('cannot be read', $e->getMessage());
        } finally {
            \chmod($this->cache->path('docs'), permissions: 0o755);
        }

        $this->assertFileExists($this->server->path('docs/a.md'));
    }

    public function testAnEmptyFolderListedHereMovesOutOfTheProject(): void
    {
        \mkdir($this->server->path('empty'));
        $files = $this->transport->filesystem($this->cache->dir);
        $files->listed($this->cache->dir);
        $files->listed($this->cache->path('empty')); // seen empty: nothing only the server's
        $outside = new TempProject();

        $files->rename($this->cache->path('empty'), $outside->path('empty'));

        $this->assertDirectoryExists($outside->path('empty'));
    }

    public function testAFolderFetchedInAnEarlierSessionMovesOutOnceListedAgain(): void
    {
        $before = $this->transport->filesystem($this->cache->dir);
        $before->listed($this->cache->dir);
        $before->listed($this->cache->path('docs'));
        $before->available($this->cache->path('docs/a.md'), static fn (): null => null);
        $files = $this->transport->filesystem($this->cache->dir); // the next session: docs not listed yet
        $this->server->write('docs/new.md', content: 'since'); // what only a listing says
        $outside = new TempProject();
        try {
            $files->rename($this->cache->path('docs'), $outside->path('docs'));
            $this->fail('refused: what came since is only the server\'s');
        } catch (IOException $e) {
            $this->assertStringContainsString('not fetched', $e->getMessage());
        }
        $files->listed($this->cache->path('docs'));
        $files->available($this->cache->path('docs/new.md'), static fn (): null => null);

        $files->rename($this->cache->path('docs'), $outside->path('docs'));

        $this->assertSame('since', \file_get_contents($outside->path('docs/new.md')));
    }

    public function testAFolderWhoseListingIsOnItsWayIsNotMovedOutOfTheProject(): void
    {
        $files = $this->transport->filesystem($this->cache->dir);
        $files->listed($this->cache->dir);
        $this->transport->hold = true;
        $files->listed($this->cache->path('docs')); // asked: not landed
        $outside = new TempProject();

        try {
            $files->rename($this->cache->path('docs'), $outside->path('docs'));
            $this->fail('refused: what is in it is not here yet');
        } catch (IOException $e) {
            $this->assertStringContainsString('not fetched', $e->getMessage());
        }

        $this->assertFileExists($this->server->path('docs/a.md'));
    }

    public function testAFolderMovedWithinTheProjectIsNotWalked(): void
    {
        $files = $this->transport->filesystem($this->cache->dir);
        $files->listed($this->cache->dir);
        $files->listed($this->cache->path('dst'));
        \chmod($this->cache->path('dst/sub'), permissions: 0o300); // cannot be listed: a move within needs not
        try {
            $files->rename($this->cache->path('dst'), $this->cache->path('moved'));
        } finally {
            \chmod($this->cache->path(\is_dir($this->cache->path('moved/sub')) ? 'moved/sub' : 'dst/sub'), permissions: 0o755);
        }

        $this->assertFileExists($this->server->path('moved/keep.md'), 'the server moves its copy');
    }

    public function testAPlaceholderMovedOverALinkOfTheUsersReplacesTheLinkNotWhatItPointsAt(): void
    {
        $files = $this->transport->filesystem($this->cache->dir);
        $files->listed($this->cache->dir);
        $outside = new TempProject(['notes.md' => 'the user\'s']);
        \symlink($outside->path('notes.md'), $this->cache->path('notes.md'));

        $files->rename($this->cache->path('README.md'), $this->cache->path('notes.md'), overwrite: true); // a name replaced: nothing passed

        $this->assertFalse(\is_link($this->cache->path('notes.md')));
        $this->assertSame('the user\'s', \file_get_contents($outside->path('notes.md')));
        $this->assertSame("# hi\n", \file_get_contents($this->server->path('notes.md')), 'moved there too');
    }

    /** @return string what refused moving $folder out of the project; '' if it moved */
    private function movingOut(RemoteFilesystem $files, string $folder): string
    {
        $outside = new TempProject();
        try {
            $files->rename($this->cache->path($folder), $outside->path($folder));
        } catch (IOException $e) {
            return $e->getMessage();
        }

        return '';
    }

    public function testAFolderWhoseListingWasDroppedAsOutOfDateIsNotMovedOut(): void
    {
        $files = $this->transport->filesystem($this->cache->dir);
        $files->listed($this->cache->dir);
        $this->transport->hold = true;
        $files->listed($this->cache->path('docs'));
        $files->dumpFile($this->cache->path('docs/x.md'), content: 'saved while it was asked'); // the listing out of date
        while ([] !== $this->transport->held) {
            \array_shift($this->transport->held)();
        }

        $this->assertStringContainsString('not fetched', $this->movingOut($files, 'docs'));
        $this->assertFileExists($this->server->path('docs/a.md'));
    }

    public function testAFolderMovedWithinWhileItsListingWasOnItsWayIsNotMovedOut(): void
    {
        $files = $this->transport->filesystem($this->cache->dir);
        $files->listed($this->cache->dir);
        $this->transport->hold = true;
        $files->listed($this->cache->path('docs'));
        $files->rename($this->cache->path('docs'), $this->cache->path('docs2'));

        $this->assertStringContainsString('not fetched', $this->movingOut($files, 'docs2'));
    }

    public function testAFolderMadeAgainWhereTheServerHasOneIsNotTakenAsSeen(): void
    {
        $files = $this->transport->filesystem($this->cache->dir);
        $files->listed($this->cache->dir);
        $files->mkdir($this->cache->path('docs')); // as a move into it makes it first

        $this->assertStringContainsString('not fetched', $this->movingOut($files, 'docs'));
    }

    public function testAFolderMadeHereNewMovesOut(): void
    {
        $files = $this->transport->filesystem($this->cache->dir);
        $files->listed($this->cache->dir);
        $files->mkdir($this->cache->path('fresh'));

        $this->assertSame('', $this->movingOut($files, 'fresh'), 'all of it here: made here');
    }

    public function testAFolderIsNotMovedOntoALinkOfTheUsersToAFolder(): void
    {
        $files = $this->transport->filesystem($this->cache->dir);
        $files->listed($this->cache->dir);
        $files->listed($this->cache->path('dst'));
        $outside = new TempProject(['mine.md' => 'the user\'s']);
        \symlink($outside->dir, $this->cache->path('lib'));

        try {
            $files->rename($this->cache->path('dst'), $this->cache->path('lib'), overwrite: true);
            $this->fail('refused: a mirror through it would replace what it points at');
        } catch (IOException $e) {
            $this->assertStringContainsString('link to a folder', $e->getMessage());
        }

        $this->assertSame('the user\'s', \file_get_contents($outside->path('mine.md')));
        $this->assertDirectoryExists($this->cache->path('dst'));
    }

    public function testAFolderThePollAsksForAgainIsNotSeenUntilItsListingLands(): void
    {
        $files = $this->transport->filesystem($this->cache->dir);
        $files->listed($this->cache->dir);
        $this->transport->hold = true;
        $files->listed($this->cache->path('docs'));
        $files->dumpFile($this->cache->path('docs/x.md'), content: 'saved while it was asked'); // dropped: asked again by the poll
        while ([] !== $this->transport->held) {
            \array_shift($this->transport->held)();
        }
        $this->transport->calls = [];
        $polls = 0;
        while (!\in_array('list docs', $this->transport->calls, strict: true)) {
            $files->poll();
            $this->assertLessThan(20, ++$polls, 'docs is asked again');
        }

        $this->assertStringContainsString('not fetched', $this->movingOut($files, 'docs'), 'asked, not landed');
    }

    public function testAFolderListedThatThePollAsksForAgainIsStillSeen(): void
    {
        $files = $this->transport->filesystem($this->cache->dir);
        $files->listed($this->cache->dir);
        $files->listed($this->cache->path('docs')); // landed
        $files->available($this->cache->path('docs/a.md'), static fn (): null => null);
        $files->poll(); // the session's first round
        $this->transport->hold = true;
        $this->transport->calls = [];
        $polls = 0;
        while (!\in_array('list docs', $this->transport->calls, strict: true)) {
            $files->poll();
            $this->assertLessThan(20, ++$polls, 'docs is listed in turn');
        }
        $files->dumpFile($this->cache->path('docs/x.md'), content: 'saved while it was asked'); // dropped: asked again
        while ([] !== $this->transport->held) {
            \array_shift($this->transport->held)();
        }
        $this->transport->calls = [];
        $polls = 0;
        while (!\in_array('list docs', $this->transport->calls, strict: true)) {
            $files->poll();
            $this->assertLessThan(20, ++$polls, 'docs is asked again');
        }

        $this->assertSame('', $this->movingOut($files, 'docs'), 'landed before: asked again, all of it here still');
    }

    public function testAFolderMadeInOneNeverOpenedIsNotTakenAsMadeNew(): void
    {
        $this->server->write('docs/deep/secret.md', content: 'only there');
        $files = $this->transport->filesystem($this->cache->dir);
        $files->listed($this->cache->dir); // docs never opened: what is in it unknown
        $files->mkdir($this->cache->path('docs/deep'));

        $this->assertStringContainsString('not fetched', $this->movingOut($files, 'docs/deep'));
        $this->assertFileExists($this->server->path('docs/deep/secret.md'));
    }

    public function testAFolderMadeWhereTheIndexHeldAFileIsMadeNew(): void
    {
        $files = $this->transport->filesystem($this->cache->dir);
        $files->listed($this->cache->dir);
        \unlink($this->cache->path('README.md')); // known as a file still: gone there too, not listed since
        \unlink($this->server->path('README.md'));
        $files->mkdir($this->cache->path('README.md'));

        $this->assertSame('', $this->movingOut($files, 'README.md'), 'all of it here: made here');
    }

    public function testAFolderIsNotCopiedOntoALinkOfTheUsersToAFolder(): void
    {
        $files = $this->transport->filesystem($this->cache->dir);
        $files->listed($this->cache->dir);
        $files->listed($this->cache->path('dst'));
        $files->available($this->cache->path('dst/keep.md'), static fn (): null => null);
        $outside = new TempProject(['keep.md' => 'the user\'s']);
        \symlink($outside->dir, $this->cache->path('lib'));

        try {
            $files->copy($this->cache->path('dst'), $this->cache->path('lib'));
            $this->fail('refused: written over what it points at');
        } catch (IOException $e) {
            $this->assertStringContainsString('through a link', $e->getMessage());
        }

        $this->assertSame('the user\'s', \file_get_contents($outside->path('keep.md')));
    }

    public function testAFolderIsNotCopiedOverOneHoldingALinkOfTheUsersAtANameItHasToo(): void
    {
        $files = $this->transport->filesystem($this->cache->dir);
        $files->listed($this->cache->dir);
        $files->listed($this->cache->path('dst'));
        $files->available($this->cache->path('dst/keep.md'), static fn (): null => null);
        $outside = new TempProject(['keep.md' => 'the user\'s']);
        \mkdir($this->cache->path('proj'));
        \symlink($outside->path('keep.md'), $this->cache->path('proj/keep.md')); // one level down

        try {
            $files->copy($this->cache->path('dst'), $this->cache->path('proj'));
            $this->fail('refused: written over what it points at');
        } catch (IOException $e) {
            $this->assertStringContainsString('through a link', $e->getMessage());
        }

        $this->assertSame('the user\'s', \file_get_contents($outside->path('keep.md')));
    }

    public function testAFolderMadeTwoDeepMovesOut(): void
    {
        $files = $this->transport->filesystem($this->cache->dir);
        $files->listed($this->cache->dir);
        $files->mkdir($this->cache->path('a/b')); // a too: made by it

        $this->assertDirectoryExists($this->server->path('a/b'), 'made there, outermost first');
        $this->assertSame('', $this->movingOut($files, 'a'), 'all of it here: made here');
    }

    public function testAFolderMadeInOneWhoseListingIsOnItsWayIsNotListedBeforeItsMakeLands(): void
    {
        $files = $this->transport->filesystem($this->cache->dir);
        $files->listed($this->cache->dir);
        $this->transport->hold = true;
        $files->listed($this->cache->path('docs')); // on its way
        $files->mkdir($this->cache->path('docs/new'));
        $this->transport->calls = [];

        $this->assertTrue($files->listed($this->cache->path('docs/new')), 'not asked: its make is on its way');
        $this->assertNotContains('list docs/new', $this->transport->calls);
    }

    public function testAFifoWhereAPlaceholderWasIsNotReadWhenItsFolderMovesOut(): void
    {
        if (!\function_exists('posix_mkfifo')) {
            $this->markTestSkipped('no posix_mkfifo');
        }
        $files = $this->transport->filesystem($this->cache->dir);
        $files->listed($this->cache->dir);
        $files->listed($this->cache->path('docs')); // docs/a.md: a placeholder
        \unlink($this->cache->path('docs/a.md'));
        \posix_mkfifo($this->cache->path('docs/a.md'), permissions: 0o600); // read, it would block for good

        $this->assertSame('', $this->movingOut($files, 'docs'), 'no placeholder: a FIFO is the user\'s');
    }

    public function testAFolderMadeInOneWhoseListingWasOnItsWayIsListedOnceItsMakeLands(): void
    {
        $files = $this->transport->filesystem($this->cache->dir);
        $files->listed($this->cache->dir);
        $files->poll(); // the session's first round
        $this->transport->hold = true;
        $files->listed($this->cache->path('docs'));
        $files->mkdir($this->cache->path('docs/new'));
        while ([] !== $this->transport->held) {
            \array_shift($this->transport->held)(); // the listing, then the make
        }
        $this->transport->calls = [];

        $files->poll();

        $this->assertContains('list docs/new', $this->transport->calls, 'made there: listed now');
    }

    public function testAFolderMovedOntoOneHoldingALinkOfTheUsersReplacesItNotWhatTheLinkPointsAt(): void
    {
        $files = $this->transport->filesystem($this->cache->dir);
        $files->listed($this->cache->dir);
        $files->listed($this->cache->path('dst'));
        $files->listed($this->cache->path('dst/sub'));
        $files->available($this->cache->path('dst/sub/s.md'), static fn (): null => null);
        $outside = new TempProject(['s.md' => 'the user\'s']);
        \mkdir($this->cache->path('proj'));
        \symlink($outside->dir, $this->cache->path('proj/sub')); // rename(2) refuses a full folder: Symfony would mirror through it

        $files->rename($this->cache->path('dst'), $this->cache->path('proj'), overwrite: true);

        $this->assertSame('the user\'s', \file_get_contents($outside->path('s.md')), 'not written through');
        $this->assertFalse(\is_link($this->cache->path('proj/sub')), 'replaced: the link went as a name');
        $this->assertSame('sub', \file_get_contents($this->cache->path('proj/sub/s.md')));
        $this->assertSame([], \glob($this->cache->path('.porta-replaced-*')), 'what it replaced is gone, not left aside');
    }

    public function testAFolderIsNotMovedIntoItself(): void
    {
        $files = $this->transport->filesystem($this->cache->dir);
        $files->listed($this->cache->dir);
        $files->listed($this->cache->path('dst'));

        try {
            $files->rename($this->cache->path('dst'), $this->cache->path('dst/sub'), overwrite: true);
            $this->fail('refused: mirrored into itself, then removed, it would be gone');
        } catch (IOException $e) {
            $this->assertStringContainsString('inside', $e->getMessage());
        }

        $this->assertDirectoryExists($this->cache->path('dst/sub'));
        $this->assertFileExists($this->cache->path('dst/keep.md'));
    }

    public function testALinkOfTheUsersIsNotMovedOntoAFolder(): void
    {
        $files = $this->transport->filesystem($this->cache->dir);
        $files->listed($this->cache->dir);
        $outside = new TempProject(['a.md' => 'the user\'s']);
        \symlink($outside->dir, $this->cache->path('home'));
        \mkdir($this->cache->path('backup'));

        try {
            $files->rename($this->cache->path('home'), $this->cache->path('backup'), overwrite: true);
            $this->fail('refused: mirrored, what it points at would be copied in');
        } catch (IOException $e) {
            $this->assertStringContainsString('it is not moved onto a folder', $e->getMessage());
        }

        $this->assertTrue(\is_link($this->cache->path('home')));
        $this->assertFileDoesNotExist($this->cache->path('backup/a.md'));
    }

    public function testAFolderRenamedInAnotherCaseOnlyIsNotRemovedFirst(): void
    {
        $files = $this->transport->filesystem($this->cache->dir);
        $files->listed($this->cache->dir);
        $files->listed($this->cache->path('dst'));
        if (!\is_dir($this->cache->path('DST'))) {
            $this->markTestSkipped('a case-sensitive disk: DST is another name');
        }

        $files->rename($this->cache->path('dst'), $this->cache->path('DST'), overwrite: true);

        $this->assertFileExists($this->cache->path('DST/keep.md'), 'the same folder: renamed, not removed');
    }

    public function testAFolderIsNotMovedOntoAFolderItIsIn(): void
    {
        $files = $this->transport->filesystem($this->cache->dir);
        $files->listed($this->cache->dir);
        $files->listed($this->cache->path('dst'));

        try {
            $files->rename($this->cache->path('dst/sub'), $this->cache->path('dst'), overwrite: true);
            $this->fail('refused: replacing dst would take dst/sub with it');
        } catch (IOException $e) {
            $this->assertStringContainsString('inside', $e->getMessage());
        }

        $this->assertDirectoryExists($this->cache->path('dst/sub'));
        $this->assertFileExists($this->cache->path('dst/keep.md'));
    }

    public function testAFolderMovedOntoItselfThroughALinkedFolderIsNotRemovedFirst(): void
    {
        $files = $this->transport->filesystem($this->cache->dir);
        $files->listed($this->cache->dir);
        $files->listed($this->cache->path('dst'));
        $files->available($this->cache->path('dst/keep.md'), static fn (): null => null);
        \symlink($this->cache->dir, $this->cache->path('alias')); // the user's: alias/dst is dst itself

        try {
            $files->rename($this->cache->path('dst'), $this->cache->path('alias/dst'), overwrite: true);
        } catch (IOException) {
            $this->addToAssertionCount(1); // refused or not: what matters is that dst is not taken for another folder and removed
        }

        $this->assertSame('keep', \file_get_contents($this->cache->path('dst/keep.md')));
    }

    public function testALinkMovedOntoALinkToAFolderReplacesTheName(): void
    {
        $files = $this->transport->filesystem($this->cache->dir);
        $files->listed($this->cache->dir);
        $outside = new TempProject(['a.md' => 'the user\'s']);
        \symlink($outside->dir, $this->cache->path('one'));
        \symlink($outside->dir, $this->cache->path('two'));

        $files->rename($this->cache->path('one'), $this->cache->path('two'), overwrite: true);

        $this->assertTrue(\is_link($this->cache->path('two')));
        $this->assertFalse(\is_link($this->cache->path('one')));
        $this->assertSame('the user\'s', \file_get_contents($outside->path('a.md')));
    }

    public function testAFolderNotMovedLeavesTheOneItWouldReplaceAsItWas(): void
    {
        if (0 === \posix_geteuid()) {
            $this->markTestSkipped('run as root: nothing is read-only');
        }
        $files = $this->transport->filesystem($this->cache->dir);
        $files->listed($this->cache->dir);
        \mkdir($this->cache->path('locked/inner'), recursive: true);
        \file_put_contents($this->cache->path('locked/inner/a.md'), data: 'moved, if it could be');
        \mkdir($this->cache->path('proj'));
        \file_put_contents($this->cache->path('proj/mine.md'), data: 'the user\'s');
        \chmod($this->cache->path('locked'), permissions: 0o500); // inner cannot leave it: set aside first, then refused
        try {
            $files->rename($this->cache->path('locked/inner'), $this->cache->path('proj'), overwrite: true);
            $this->fail('not moved');
        } catch (IOException $e) {
            $this->assertStringContainsString('Cannot rename', $e->getMessage());
        } finally {
            \chmod($this->cache->path('locked'), permissions: 0o755);
        }

        $this->assertSame('the user\'s', \file_get_contents($this->cache->path('proj/mine.md')), 'put back');
        $this->assertFileExists($this->cache->path('locked/inner/a.md'));
        $this->assertSame(
            ['locked', 'proj'],
            \array_values(\array_filter((array) \scandir($this->cache->dir), static fn (string $name): bool => \in_array($name, ['locked', 'proj'], strict: true) || \str_contains($name, 'replaced'))),
            'nothing left aside',
        );
    }

    public function testAFolderRefusedThenMadeIsSentWhereverItWasMovedMeanwhile(): void
    {
        $files = $this->transport->filesystem($this->cache->dir);
        $files->listed($this->cache->dir);
        $this->transport->fail['made'] = 'permission denied';
        $files->mkdir($this->cache->path('made')); // refused: kept unsent
        $this->assertSame(1, $files->pending());
        $this->transport->hold = true;
        $files->mkdir($this->cache->path('made')); // asked again
        $files->rename($this->cache->path('made'), $this->cache->path('moved'));
        $this->transport->release();

        $this->assertSame(0, $files->pending(), 'made there, then moved: nothing left unsent');
    }

    public function testALinkIsNotMovedOntoTheFolderItPointsAt(): void
    {
        $files = $this->transport->filesystem($this->cache->dir);
        $files->listed($this->cache->dir);
        \mkdir($this->cache->path('b/dir'), recursive: true);
        \file_put_contents($this->cache->path('b/dir/f.md'), data: 'precious');
        \symlink('../b/dir', $this->cache->path('dst/dir')); // the user's

        try {
            $files->rename($this->cache->path('dst/dir'), $this->cache->path('b/dir'), overwrite: true);
            $this->fail('refused: mirrored onto itself, every file in it emptied');
        } catch (IOException $e) {
            $this->assertStringContainsString('it is not moved onto a folder', $e->getMessage());
        }

        $this->assertSame('precious', \file_get_contents($this->cache->path('b/dir/f.md')));
    }

    public function testAMoveMadeStandsThoughWhatItReplacedCannotAllBeRemoved(): void
    {
        if (0 === \posix_geteuid()) {
            $this->markTestSkipped('run as root: nothing is read-only');
        }
        $files = $this->transport->filesystem($this->cache->dir);
        $files->listed($this->cache->dir);
        $files->listed($this->cache->path('dst'));
        \mkdir($this->cache->path('proj/ro'), recursive: true);
        \file_put_contents($this->cache->path('proj/ro/x.md'), data: 'stuck');
        \chmod($this->cache->path('proj/ro'), permissions: 0o500);
        try {
            $files->rename($this->cache->path('dst'), $this->cache->path('proj'), overwrite: true);
        } finally {
            $left = \glob($this->cache->path('{.porta-replaced-*,proj}/ro'), flags: \GLOB_BRACE);
            \array_map(static fn (string $ro): bool => \chmod($ro, permissions: 0o755), \is_array($left) ? $left : []);
        }

        $this->assertFileExists($this->cache->path('proj/keep.md'), 'moved');
        $this->assertContains('rename dst proj', $this->transport->calls, 'and sent');
    }

    public function testAFolderIsNotMovedOntoAFile(): void
    {
        $files = $this->transport->filesystem($this->cache->dir);
        $files->listed($this->cache->dir);
        $files->listed($this->cache->path('dst'));
        \file_put_contents($this->cache->path('plain'), data: 'mine');

        try {
            $files->rename($this->cache->path('dst'), $this->cache->path('plain'), overwrite: true);
            $this->fail('refused: Symfony would mirror into a file, and throw what no caller catches');
        } catch (IOException $e) {
            $this->assertStringContainsString('it is not moved onto a file', $e->getMessage());
        }

        $this->assertSame('mine', \file_get_contents($this->cache->path('plain')));
        $this->assertFileExists($this->cache->path('dst/keep.md'));
    }

    public function testAFolderWithALongNameIsReplacedAllTheSame(): void
    {
        $files = $this->transport->filesystem($this->cache->dir);
        $files->listed($this->cache->dir);
        $files->listed($this->cache->path('dst'));
        $long = \str_repeat('a', times: 240);
        \mkdir($this->cache->path($long));
        \file_put_contents($this->cache->path($long.'/old.md'), data: 'replaced');

        $files->rename($this->cache->path('dst'), $this->cache->path($long), overwrite: true);

        $this->assertFileExists($this->cache->path($long.'/keep.md'));
    }

    public function testAMakeLandingClearsNoRefusalOfWhatNowStandsAtItsOldName(): void
    {
        $files = $this->transport->filesystem($this->cache->dir);
        $files->listed($this->cache->dir);
        $this->transport->fail['x.md'] = 'permission denied';
        $files->dumpFile($this->cache->path('x.md'), content: 'mine'); // refused: kept unsent
        $this->transport->fail['made'] = 'permission denied';
        $files->mkdir($this->cache->path('made')); // refused too
        $this->transport->hold = true;
        $files->mkdir($this->cache->path('made')); // asked again
        $files->rename($this->cache->path('made'), $this->cache->path('moved'));
        $files->rename($this->cache->path('x.md'), $this->cache->path('made')); // x.md's refusal goes with it
        \array_shift($this->transport->held)(); // the make lands, and nothing after it yet

        $this->assertSame(3, $files->pending(), 'the two moves on their way, and x.md\'s refusal, now at made');
    }

    public function testAFolderIsNotMovedOntoItselfByAnotherPath(): void
    {
        $files = $this->transport->filesystem($this->cache->dir);
        $files->listed($this->cache->dir);
        $files->mkdir($this->cache->path('mine')); // made here: nothing in it to fetch
        \symlink($this->cache->dir, $this->cache->path('alias')); // the user's: alias/mine is mine itself

        try {
            $files->rename($this->cache->path('mine'), $this->cache->path('alias/mine'), overwrite: true);
            $this->fail('refused: rename(2) would do nothing, and the server would be told it moved');
        } catch (IOException $e) {
            $this->assertStringContainsString('already there', $e->getMessage());
        }

        $this->assertSame([], \preg_grep('/^rename /', $this->transport->calls));
        $this->assertDirectoryExists($this->cache->path('mine'));
    }

    public function testAFolderRenamedWhereRenameCannotIsNotCopiedThere(): void
    {
        if (0 === \posix_geteuid()) {
            $this->markTestSkipped('run as root: nothing is read-only');
        }
        $files = $this->transport->filesystem($this->cache->dir);
        $files->listed($this->cache->dir);
        \mkdir($this->cache->path('locked/inner'), recursive: true);
        \file_put_contents($this->cache->path('locked/inner/a.md'), data: 'here');
        \chmod($this->cache->path('locked'), permissions: 0o500);
        try {
            $files->rename($this->cache->path('locked/inner'), $this->cache->path('fresh'));
            $this->fail('not moved');
        } catch (IOException $e) {
            $this->assertStringContainsString('Cannot rename', $e->getMessage());
        } finally {
            \chmod($this->cache->path('locked'), permissions: 0o755);
        }

        $this->assertFileDoesNotExist($this->cache->path('fresh'), 'not mirrored: no copy nobody knows of');
    }
}
