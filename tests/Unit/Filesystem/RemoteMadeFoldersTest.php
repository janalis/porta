<?php

declare(strict_types=1);

namespace Porta\Tests\Unit\Filesystem;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Porta\Filesystem\RemoteFilesystem;
use Porta\Tests\Support\FakeRemoteTransport;
use Porta\Tests\Support\PumpsLoop;
use Porta\Tests\Support\StatusReads;
use Porta\Tests\Support\TempProject;
use Porta\Widget\StatusBarWidget;
use Symfony\Component\Filesystem\Filesystem;

/**
 * A folder made here at a name someone took on the server since it was last
 * listed: a plain make says yes to a folder that is there, whose content was
 * never shown. A folder new here is made only where nothing is; refused, what
 * is at its name is not ours till shown — not removed, moved or moved over
 * with the folder here.
 */
final class RemoteMadeFoldersTest extends TestCase
{
    use PumpsLoop;
    use StatusReads;

    /** Held for the test's length: dropped, a TempProject deletes its tree. */
    private TempProject $server;
    private TempProject $cache;
    private FakeRemoteTransport $transport;
    private StatusBarWidget $status;

    protected function setUp(): void
    {
        $this->server = new TempProject(['README.md' => "# hi\n", 'docs/a.md' => 'a']);
        $this->cache = new TempProject();
        $this->transport = new FakeRemoteTransport($this->server->dir);
        $this->status = new StatusBarWidget();
    }

    /**
     * Theirs there, unseen — a folder with a file in it, one with only a
     * folder, or a file — made here, then removed, at once or each answered
     * as it goes: theirs stands.
     */
    #[DataProvider('heldWithWhatIsTheirs')]
    public function testAFolderMadeOverTheirsUnseenIsNotRemovedWithIt(bool $held, string $theirs): void
    {
        $files = $this->files();
        $this->server->write($theirs, content: 'theirs');
        $this->transport->hold = $held;

        $files->mkdir($this->cache->path('docs/new'));
        $files->remove($this->cache->path('docs/new'));
        $this->transport->hold = false;
        $this->transport->release();
        $this->settle($files);

        $this->assertFileExists($this->server->path($theirs));
        $this->assertContains('mkdir docs/new', $this->transport->calls);
        $this->assertNotContains('rmdir docs/new', $this->transport->calls, 'never made there: nothing of ours to remove');
    }

    /** @return iterable<string, array{bool, string}> */
    public static function heldWithWhatIsTheirs(): iterable
    {
        foreach (self::answered() as $when => [$held]) {
            yield "a file in a folder, {$when}" => [$held, 'docs/new/theirs.md'];
            yield "a folder in a folder, {$when}" => [$held, 'docs/new/sub/deep.md'];
            yield "a file, {$when}" => [$held, 'docs/new'];
        }
    }

    /** @return iterable<string, array{bool}> */
    public static function answered(): iterable
    {
        yield 'each answered as it goes' => [false];
        yield 'both asked before any answer' => [true];
    }

    /** A file saved or copied into a folder new here makes it as a mkdir would: theirs at its name, unseen, is not removed with it. */
    public function testAFolderMadeByASaveOrACopyOverTheirsIsNotRemovedWithIt(): void
    {
        foreach (['saved', 'copied'] as $how) {
            $this->setUp();
            $files = $this->files();
            $this->server->write('docs/new/deeper/theirs.md', content: 'theirs');

            'saved' === $how
                ? $files->dumpFile($this->cache->path('docs/new/deeper/in.md'), content: 'mine')
                : $files->copy($this->cache->path('docs/a.md'), $this->cache->path('docs/new/deeper/in.md'));
            $files->remove($this->cache->path('docs/new'));
            $this->settle($files);

            $this->assertSame('theirs', \file_get_contents($this->server->path('docs/new/deeper/theirs.md')), $how);
            $this->assertSame(['mkdir docs/new', 'mkdir docs/new/deeper'], \array_values(\array_filter($this->transport->calls, static fn (string $call): bool => \str_starts_with(
                $call,
                'mkdir',
            ))), $how);
        }
    }

    /**
     * The link lost during the make — its answer lost with it, the folder made
     * there or not: asked again once the link is back, it is ours, said as
     * nothing, and removed when the user removes it.
     */
    #[DataProvider('madeOrNot')]
    public function testAFolderWhoseMakeTheLinkLostIsOurs(string $how): void
    {
        $files = $this->files();
        $this->transport->down = 'Network is unreachable';
        $files->mkdir($this->cache->path('docs/new'));
        'made' === $how ? \mkdir($this->server->path('docs/new')) : null;
        $this->transport->down = null;
        $this->await(static fn (): bool => 0 === $files->pending(), what: 'the backoff, then the make');

        $this->assertStringNotContainsString('not made over', $this->flashText($this->status));
        $files->remove($this->cache->path('docs/new'));
        $this->assertDirectoryDoesNotExist($this->server->path('docs/new'), 'ours: removed');
        $files->close();
    }

    /** @return iterable<string, array{string}> */
    public static function madeOrNot(): iterable
    {
        yield 'made, its answer lost' => ['made'];
        yield 'never made' => ['not made'];
    }

    /**
     * Refused, not over anything — no folder there to list either — a make
     * is asked again by a save in it, only where nothing is: made, it is ours,
     * and removing it removes it.
     */
    public function testAFolderWhoseMakeWasRefusedOverNothingIsOursOnceMade(): void
    {
        foreach (['saved', 'copied'] as $how) {
            $this->setUp();
            $files = $this->files();
            $this->transport->fail['docs/new'] = 'Permission denied';
            $files->mkdir($this->cache->path('docs/new'));
            $files->poll(); // what the tree waits on comes alone: not docs/, whose listing would say nothing is there
            $this->assertSame(['mkdir docs/new', 'list docs/new'], \array_values(\array_filter($this->transport->calls, static fn (string $call): bool => \str_contains($call, 'docs/new'))), $how);

            'saved' === $how
                ? $files->dumpFile($this->cache->path('docs/new/a.md'), content: 'mine')
                : $files->copy($this->cache->path('docs/a.md'), $this->cache->path('docs/new/a.md'));
            $this->settle($files);
            $this->assertCount(2, \array_keys($this->transport->calls, 'mkdir docs/new', strict: true), "{$how}: its make asked again");
            $files->remove($this->cache->path('docs/new'));
            $this->settle($files);

            $this->assertDirectoryDoesNotExist($this->server->path('docs/new'), "{$how}: ours, removed");
        }
    }

    /** Removing the folder above, or moving a folder over it, does not take theirs either. */
    public function testAFolderAboveOrOverOneMadeOverTheirsIsNotRemovedWithIt(): void
    {
        foreach (['the folder above removed', 'a folder moved over it'] as $what) {
            $this->setUp();
            $files = $this->files();
            $this->server->write('docs/new/theirs.md', content: 'theirs');
            $files->mkdir($this->cache->path('docs/old'));

            $files->mkdir($this->cache->path('docs/new'));
            'a folder moved over it' === $what
                ? $files->rename($this->cache->path('docs/old'), $this->cache->path('docs/new'), overwrite: true)
                : $files->remove($this->cache->path('docs'));
            $this->settle($files);

            $this->assertSame('theirs', \file_get_contents($this->server->path('docs/new/theirs.md')), $what);
        }
    }

    /** Renamed, the folder made over theirs is only here: theirs stays where it is, and is not removed under the new name. */
    public function testAFolderMadeOverTheirsAndRenamedLeavesTheirs(): void
    {
        $files = $this->files();
        $this->server->write('docs/new/theirs.md', content: 'theirs');

        $files->mkdir($this->cache->path('docs/new'));
        $files->rename($this->cache->path('docs/new'), $this->cache->path('docs/moved'));
        $files->remove($this->cache->path('docs/moved'));
        $this->settle($files);

        $this->assertSame('theirs', \file_get_contents($this->server->path('docs/new/theirs.md')));
    }

    /** Refused, theirs is shown as the server has it — the make done, a folder is there — then it is the user's to remove, shown. */
    public function testWhatIsInAFolderMadeOverTheirsIsShown(): void
    {
        $files = $this->files();
        $this->server->write('docs/new/theirs.md', content: 'theirs');

        $this->transport->hold = true;
        $files->mkdir($this->cache->path('docs/new'));
        $this->assertTrue($files->listed($this->cache->path('docs/new')), 'made here: nothing in it to ask for');
        $this->transport->release();
        $this->assertFalse($files->listed($this->cache->path('docs/new')), 'refused: what is there is asked for');
        $this->transport->hold = false;
        $this->settle($files);

        $this->assertFileExists($this->cache->path('docs/new/theirs.md'));
        $this->assertSame(0, $files->pending(), 'a folder is there: what the make asked for');
        $this->assertListingRefusedIsSaid($files, 'docs/new');
        $files->remove($this->cache->path('docs/new'));
        $this->assertDirectoryDoesNotExist($this->server->path('docs/new'), 'shown: removed as the user asked');
    }

    /**
     * Refused over theirs, then its listing refused too — a folder one may
     * not read, or a file: not taken for nothing there. Its folder, listed,
     * has it: theirs still, not removed nor moved with the folder here.
     */
    #[DataProvider('unreadableAndWhatIsDone')]
    public function testTheirsWhoseListingIsRefusedIsNotTakenForNothing(string $theirs, string $done): void
    {
        $files = $this->files();
        $this->server->write($theirs, content: 'theirs');
        $files->mkdir($this->cache->path('docs/new'));
        $this->transport->fail['docs/new'] = 'Permission denied'; // the listing that follows: a file's is refused anyway
        $this->settle($files);

        'removed' === $done
            ? $files->remove($this->cache->path('docs/new'))
            : $files->rename($this->cache->path('docs/new'), $this->cache->path('docs/moved'));
        $this->settle($files);

        $this->assertSame('theirs', \file_get_contents($this->server->path($theirs)), "{$theirs}, {$done}");
        $this->assertFileDoesNotExist($this->server->path('docs/moved'), "{$theirs}, {$done}");
    }

    /** @return iterable<string, array{string, string}> */
    public static function unreadableAndWhatIsDone(): iterable
    {
        foreach (['removed', 'moved'] as $done) {
            yield "a folder, {$done}" => ['docs/new/theirs.md', $done];
            yield "a file, {$done}" => ['docs/new', $done];
        }
    }

    /**
     * Moved here before its make was refused over theirs: theirs is shown at
     * its name, and the folder here, not made there either, is made only
     * where nothing is — someone's made at the new name meanwhile is shown,
     * not taken for ours.
     */
    public function testAFolderMovedBeforeItsMakeWasRefusedLeavesTheirsShown(): void
    {
        $files = $this->files();
        $this->server->write('docs/new/theirs.md', content: 'theirs');
        $this->transport->hold = true;
        $files->mkdir($this->cache->path('docs/new'));
        $files->rename($this->cache->path('docs/new'), $this->cache->path('docs/moved'));
        $this->server->write('docs/moved/also.md', content: 'theirs too'); // someone's, made meanwhile
        $this->transport->hold = false;
        $this->transport->release();
        $this->settle($files);

        $this->assertDirectoryExists($this->cache->path('docs/new'), 'theirs, shown at its name');
        $this->assertFileExists($this->cache->path('docs/moved/also.md'), 'theirs at the new name, shown');
    }

    /** Refused over theirs, then made once they took it away: ours, a listing of it refused is said as any. */
    public function testAFolderMadeOnceTheirsWentIsOurs(): void
    {
        $files = $this->files();
        $this->server->write('docs/new/theirs.md', content: 'theirs');
        $files->mkdir($this->cache->path('docs/new'));
        new Filesystem()->remove($this->server->path('docs/new'));
        $files->mkdir($this->cache->path('docs/new'));
        $this->assertDirectoryExists($this->server->path('docs/new'), 'asked again, made');

        $this->assertListingRefusedIsSaid($files, 'docs/new');
    }

    private function assertListingRefusedIsSaid(RemoteFilesystem $files, string $folder): void
    {
        $this->transport->fail[$folder] = 'Permission denied';
        $this->transport->calls = [];
        for ($poll = 0; $poll < 20 && !\in_array("list {$folder}", $this->transport->calls, strict: true); ++$poll) {
            $files->poll();
        }
        $this->assertContains("list {$folder}", $this->transport->calls);
        $this->assertStringContainsString("Cannot read {$folder}", $this->flashText($this->status), 'a folder there: its listing refused is said');
    }

    /**
     * Ours only — empty, holding a folder of ours, or a file we saved in it —
     * a folder made and removed goes from the server, however quickly.
     */
    #[DataProvider('answered')]
    public function testAFolderOfOursMadeAndRemovedGoes(bool $held): void
    {
        foreach (['empty', 'with a folder of ours', 'with a file of ours'] as $what) {
            $this->setUp();
            $files = $this->files();
            $this->transport->hold = $held;

            $files->mkdir($this->cache->path('with a folder of ours' === $what ? 'docs/new/sub' : 'docs/new'));
            'with a file of ours' === $what ? $files->dumpFile($this->cache->path('docs/new/in.md'), content: 'mine') : null;
            $files->remove($this->cache->path('docs/new'));
            $this->transport->hold = false;
            $this->transport->release();
            $this->settle($files);

            $this->assertDirectoryDoesNotExist($this->server->path('docs/new'), $what);
            $this->assertSame(0, $files->pending(), $what);
        }
    }

    /** The root and docs/ listed: what the server has there is known. */
    private function files(): RemoteFilesystem
    {
        $files = $this->transport->filesystem($this->cache->dir, $this->status);
        $files->listed($this->cache->dir);
        $files->listed($this->cache->path('docs'));

        return $files;
    }

    /** Every answer in, and what polling asks for since. */
    private function settle(RemoteFilesystem $files): void
    {
        for ($poll = 0; $poll < 6; ++$poll) {
            $files->poll();
            $this->transport->release();
        }
    }
}
