<?php

declare(strict_types=1);

namespace Porta\Tests\Unit\Filesystem;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Porta\Filesystem\RemoteFilesystem;
use Porta\Filesystem\RemoteStamp;
use Porta\Overlay\State\Toast;
use Porta\Overlay\State\ToastCenter;
use Porta\Tests\Support\FailingDisk;
use Porta\Tests\Support\FakeRemoteTransport;
use Porta\Tests\Support\FakeScheduler;
use Porta\Tests\Support\PumpsLoop;
use Porta\Tests\Support\StatusReads;
use Porta\Tests\Support\TempProject;
use Porta\Tests\Support\TestTui;
use Porta\Widget\StatusBarWidget;
use Porta\Workbench\NotificationLog;
use Revolt\EventLoop;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\Filesystem\Exception\IOException;
use Symfony\Component\Filesystem\Filesystem as Disk;

/**
 * What a listing or the walk could not write here: said once, what is new
 * named first, on a card of its own — not by every poll that fails it again.
 */
final class RemoteNotWrittenTest extends TestCase
{
    use PumpsLoop;
    use StatusReads;

    /** Held for the test's length: dropped, a TempProject deletes its tree. */
    private TempProject $server;
    private TempProject $cache;
    private FakeRemoteTransport $transport;

    /** The test's one reading of the clock: a stamp set twice is the same stamp, whenever a second turns. */
    private int $now;

    protected function setUp(): void
    {
        $this->now = \time();
        $this->server = new TempProject(['README.md' => "# hi\n", 'empty.txt' => '', 'other.txt' => 'other', '0' => 'zero', 'docs/a.md' => 'a', 'dst/keep.md' => 'keep', 'dst/sub/s.md' => 'sub']);
        $this->cache = new TempProject();
        $this->transport = new FakeRemoteTransport($this->server->dir);
    }

    public function testAFolderWhoseListingCouldNotWriteAllOfItIsNotMovedOutOfTheProject(): void
    {
        $this->server->write('docs/b.md', content: 'only there');
        $disk = new FailingDisk();
        $files = $this->transport->filesystem($this->cache->dir, disk: $disk);
        $files->listed($this->cache->dir);
        $disk->fail = ['docs/b.md'];
        $files->listed($this->cache->path('docs')); // b.md not here: said
        $disk->fail = [];
        $files->available($this->cache->path('docs/a.md'), static fn (): null => null); // fetched: nothing here a placeholder
        $outside = new TempProject();

        try {
            $files->rename($this->cache->path('docs'), $outside->path('docs'));
            $this->fail('moved out');
        } catch (IOException $e) {
            $this->assertSame($this->cache->path('docs'), $e->getPath(), 'the folder, not fetched yet');
        }

        $this->assertSame('only there', \file_get_contents($this->server->path('docs/b.md')), 'not removed there: it never was here');
    }

    #[TestWith(['on its way'])]
    #[TestWith(['refused'])]
    public function testAFolderWhoseNewerCopyIsNotHereIsNotMovedOutOfTheProject(string $itsFetch): void
    {
        $refused = 'refused' === $itsFetch;
        $files = $this->transport->filesystem($this->cache->dir);
        $files->listed($this->cache->dir);
        $files->listed($this->cache->path('docs'));
        $files->available($this->cache->path('docs/a.md'), static fn (): null => null); // fetched
        $this->server->write('docs/a.md', content: 'newer, there');
        \touch($this->server->path('docs/a.md'), $this->now + 60);
        $this->transport->fail = $refused ? ['docs/a.md' => 'Permission denied'] : [];
        $this->transport->hold = !$refused;
        $this->transport->calls = [];
        $files->poll(); // docs asked again: the newer one is fetched
        while (!\in_array('fetch docs/a.md', $this->transport->calls, strict: true)) {
            \array_shift($this->transport->held)(); // the listings land; the fetch is held
        }
        foreach (\array_fill(0, $refused ? 3 : 0, value: null) as $round) {
            $files->poll(); // listed again: the same stamp, not asked for again
        }
        $outside = new TempProject();

        try {
            $files->rename($this->cache->path('docs'), $outside->path('docs'));
            $this->fail('moved out');
        } catch (IOException $e) {
            $this->assertSame($this->cache->path('docs/a.md'), $e->getPath(), 'its newer copy not here');
        }

        $this->assertSame('newer, there', \file_get_contents($this->server->path('docs/a.md')), 'not removed there');
    }

    #[TestWith(['removed here, made again there'])]
    #[TestWith(['saved over, ours there'])]
    #[TestWith(['made a folder there'])]
    public function testAFolderWhoseNewerCopyWasRefusedMovesOutOnceThatFileIsNotBehind(string $then): void
    {
        $files = $this->newerCopyRefused();
        $fetch = match ($then) {
            'removed here, made again there' => $this->removedAndMadeAgain($files),
            'saved over, ours there' => $this->savedOver($files),
            default => $this->madeAFolder(),
        };
        foreach (\range(1, end: 3) as $round) {
            $files->poll(); // docs listed again: all of it here
        }
        $files->listed($this->cache->path(\dirname($fetch))); // a folder now: opened
        $files->available($this->cache->path($fetch), static fn (): null => null);
        $outside = new TempProject();

        $files->rename($this->cache->path('docs'), $outside->path('docs'));

        $this->assertDirectoryExists($outside->path('docs'), 'moved out');
        $this->assertFileExists($outside->path($fetch));
    }

    /** docs listed, its a.md fetched: then found newer there, and that copy refused — a.md behind. */
    private function newerCopyRefused(): RemoteFilesystem
    {
        $files = $this->transport->filesystem($this->cache->dir);
        $files->listed($this->cache->dir);
        $files->listed($this->cache->path('docs'));
        $files->available($this->cache->path('docs/a.md'), static fn (): null => null);
        \touch($this->server->path('docs/a.md'), $this->now + 60);
        $this->transport->fail = ['docs/a.md' => 'Permission denied'];
        $this->transport->calls = [];
        while (!\in_array('fetch docs/a.md', $this->transport->calls, strict: true)) {
            $files->poll(); // docs listed again: its newer a.md refused
        }

        return $files;
    }

    private function removedAndMadeAgain(RemoteFilesystem $files): string
    {
        $files->remove($this->cache->path('docs/a.md'));
        $this->server->write('docs/a.md', content: 'made again there'); // a name of its own: not behind

        return 'docs/a.md';
    }

    private function savedOver(RemoteFilesystem $files): string
    {
        $files->dumpFile($this->cache->path('docs/a.md'), content: 'ours'); // checked against the old stamp: a conflict
        $files->dumpFile($this->cache->path('docs/a.md'), content: 'ours'); // saved again over it: sent, landed

        return 'docs/a.md';
    }

    private function madeAFolder(): string
    {
        \unlink($this->server->path('docs/a.md'));
        $this->server->write('docs/a.md/x.md', content: 'x');

        return 'docs/a.md/x.md';
    }

    public function testAFileFoundNewerAgainWhileItsFetchIsOnItsWayIsBehindTillTheNextOneIsWritten(): void
    {
        [$files, $fetch] = $this->heldFetchThenFoundAt(120); // newer still
        $fetch(); // what the first listing found, written
        $outside = new TempProject();

        try {
            $files->rename($this->cache->path('docs'), $outside->path('docs'));
            $this->fail('moved out');
        } catch (IOException $e) {
            $this->assertSame($this->cache->path('docs/a.md'), $e->getPath(), 'the next one still to come');
        }
    }

    public function testAFetchThatBroughtTheNewerOneFoundIsFetchedAgainWhenTheServerGoesBack(): void
    {
        [$files, $fetch] = $this->heldFetchThenFoundAt(120, fetchReads: 'as answered');
        $fetch(); // brings what the second listing found: not behind
        \touch($this->server->path('docs/a.md'), $this->now + 60); // back as the first listing found it: a backup restored
        $this->transport->calls = [];

        foreach (\range(1, end: 3) as $round) {
            $files->poll();
        }

        $this->assertContains('fetch docs/a.md', $this->transport->calls, 'what is here is not what the server has now');
    }

    public function testAFileFoundBackAtTheStampItsFetchWasAskedForMovesOutOnceThatIsWritten(): void
    {
        [$files, $fetch] = $this->heldFetchThenFoundAt(120);
        \touch($this->server->path('docs/a.md'), $this->now + 60); // back as it was: a backup restored
        $this->transport->calls = [];
        foreach (\range(1, end: 3) as $round) {
            $files->poll(); // docs listed: the stamp its fetch was asked for, the latest found
        }
        $this->assertContains('list docs', $this->transport->calls);
        $fetch();
        $outside = new TempProject();

        $files->rename($this->cache->path('docs'), $outside->path('docs'));

        $this->assertFileExists($outside->path('docs/a.md'), 'the latest came: moved out');
    }

    /**
     * docs/a.md opened, then found newer by a listing — its fetch held, as
     * it was asked — then found at now + $next by the next listing.
     *
     * @return array{RemoteFilesystem, \Closure(): void} the fetch, to answer
     */
    private function heldFetchThenFoundAt(int $next, string $fetchReads = 'as asked'): array
    {
        $files = $this->transport->filesystem($this->cache->dir);
        $files->listed($this->cache->dir);
        $files->listed($this->cache->path('docs'));
        $files->available($this->cache->path('docs/a.md'), static fn (): null => null);
        \touch($this->server->path('docs/a.md'), $this->now + 60);
        $this->transport->hold = true;
        $this->transport->actNow = true; // each answer as it was when asked
        $this->transport->calls = [];
        $files->poll();
        $round = 0;
        while (!\in_array('fetch docs/a.md', $this->transport->calls, strict: true)) {
            $this->transport->actNow = 'as asked' === $fetchReads; // the fetch: what was there then, or as it is answered
            \array_shift($this->transport->held)(); // the listings land; the fetch of the newer one is held
            $this->assertLessThan(50, ++$round, 'never fetched');
        }
        $this->transport->actNow = true;
        $fetch = \array_pop($this->transport->held);
        \touch($this->server->path('docs/a.md'), $this->now + $next);
        $this->transport->calls = [];
        $files->poll();
        $round = 0;
        while (!\in_array('list docs', $this->transport->calls, strict: true)) {
            \array_shift($this->transport->held)();
            $files->poll();
            $this->assertLessThan(50, ++$round, 'docs never listed');
        }
        $this->transport->hold = false;
        $this->transport->release(); // docs listed: found at $next

        return [$files, $fetch];
    }

    public function testAFileBehindSavedOverOnAServerWhoseListingNeverMatchesTheUploadMovesOutOnceItsCopyCame(): void
    {
        $files = $this->newerCopyRefused();
        $files->dumpFile($this->cache->path('docs/a.md'), content: 'mine'); // over a server change: refused
        $files->dumpFile($this->cache->path('docs/a.md'), content: 'mine'); // then it overwrites
        $this->transport->listedAs['docs/a.md'] = new RemoteStamp(999, mtime: 1); // what its listing says, not the upload
        foreach (\range(1, end: 4) as $round) {
            $files->poll(); // docs listed: its stamp never the upload's — asked for once, written
        }
        $outside = new TempProject();

        $files->rename($this->cache->path('docs'), $outside->path('docs'));

        $this->assertSame('mine', \file_get_contents($outside->path('docs/a.md')), 'all of it came: moved out');
    }

    public function testAFetchAnsweredOnceItsFileIsAFolderHereSaysNothingOfIt(): void
    {
        $log = new NotificationLog(new MockClock(), new EventDispatcher());
        $files = $this->transport->filesystem($this->cache->dir, log: $log);
        $files->listed($this->cache->dir);
        $files->listed($this->cache->path('docs'));
        $this->transport->hold = true;
        $this->transport->actNow = true; // the fetch reads the file as it was asked
        $files->available($this->cache->path('docs/a.md'), static fn (): null => null);
        $fetch = \array_pop($this->transport->held);
        new Disk()->remove($this->server->path('docs/a.md'));
        $this->server->write('docs/a.md/inner.md', content: 'now a folder');
        $this->transport->release();
        $this->transport->calls = [];
        $round = 0;
        while (!\is_dir($this->cache->path('docs/a.md'))) {
            $files->poll(); // docs listed: a.md a folder there, so here
            $this->assertLessThan(50, ++$round, 'never a folder here');
        }

        $fetch(); // the file, as it was

        $this->assertSame([], \array_filter(\array_column($log->entries(), column_key: 'text'), static fn (string $text): bool => \str_starts_with($text, '✗')), 'overtaken: nothing to say');
        $this->assertDirectoryExists($this->cache->path('docs/a.md'), 'the folder stands');
    }

    /** @return iterable<string, array{\Closure(\Closure(string): string): void}> */
    public static function aFolderHereNoListingLanded(): iterable
    {
        yield 'a link to a folder at its name' => [static function (\Closure $path): void {
            new Disk()->mkdir($path('elsewhere'));
            new Disk()->remove($path('docs/a.md'));
            \symlink($path('elsewhere'), $path('docs/a.md'));
        }];
        yield 'a folder through a link above it' => [static function (\Closure $path): void {
            new Disk()->mkdir($path('elsewhere/a.md'));
            new Disk()->remove($path('docs'));
            \symlink($path('elsewhere'), $path('docs'));
        }];
        yield 'a folder named in another case' => [static function (\Closure $path): void {
            new Disk()->remove($path('docs/a.md'));
            new Disk()->mkdir($path('docs/A.md'));
        }];
    }

    /** @param \Closure(\Closure(string): string): void $meanwhile the user's, while the fetch is on its way */
    #[DataProvider('aFolderHereNoListingLanded')]
    public function testAFetchAnsweredOverAFolderNoListingLandedSaysItCouldNotWrite(\Closure $meanwhile): void
    {
        $log = new NotificationLog(new MockClock(), new EventDispatcher());
        $files = $this->transport->filesystem($this->cache->dir, log: $log);
        $files->listed($this->cache->dir);
        $files->listed($this->cache->path('docs'));
        $this->transport->hold = true;
        $files->available($this->cache->path('docs/a.md'), static fn (): null => null);
        $fetch = \array_pop($this->transport->held);
        $this->transport->hold = false;
        $meanwhile($this->cache->path(...));
        if (!\is_dir($this->cache->path('docs/a.md'))) {
            $this->markTestSkipped('a disk that tells cases apart: no folder at that name');
        }

        $fetch();

        $this->assertContains('✗ Could not write docs/a.md', \array_column($log->entries(), column_key: 'text'), 'a folder no listing landed: not written, and said');
    }

    public function testAFileBehindSavedOverMovesOutAsSoonAsTheSaveLands(): void
    {
        $files = $this->newerCopyRefused();
        $files->dumpFile($this->cache->path('docs/a.md'), content: 'mine'); // over a server change: refused
        $files->dumpFile($this->cache->path('docs/a.md'), content: 'mine'); // then it overwrites: the server's latest
        $outside = new TempProject();

        $files->rename($this->cache->path('docs'), $outside->path('docs'));

        $this->assertSame('mine', \file_get_contents($outside->path('docs/a.md')), 'no newer copy to come: moved out');
    }

    public function testAFileBehindTheServerRemovedThenWrittenHereIsTheUsersNotBehind(): void
    {
        $files = $this->newerCopyRefused();
        new Disk()->remove($this->server->path('docs/a.md'));
        $this->transport->calls = [];
        foreach (\range(1, end: 50) as $round) {
            $files->poll(); // docs listed: a.md gone there, taken away here
        }
        $this->assertFileDoesNotExist($this->cache->path('docs/a.md'), 'taken away here');
        $this->transport->fail = ['docs/a.md' => 'Permission denied'];
        $files->dumpFile($this->cache->path('docs/a.md'), content: 'mine'); // refused: kept here, unsent
        $outside = new TempProject();

        $files->rename($this->cache->path('docs'), $outside->path('docs'));

        $this->assertSame('mine', \file_get_contents($outside->path('docs/a.md')), 'the user\'s: moved out with its folder');
    }

    #[TestWith(['as it was asked'])]
    #[TestWith(['as it is now'])]
    public function testAnOpenedFilesFetchAnsweredAfterAListingFoundItNewerLeavesItBehindUnlessItBringsThatOne(string $answered): void
    {
        $files = $this->transport->filesystem($this->cache->dir);
        $files->listed($this->cache->dir);
        $files->listed($this->cache->path('docs'));
        $this->transport->hold = true;
        $this->transport->actNow = 'as it was asked' === $answered; // or read as it is answered: the newer one
        $files->available($this->cache->path('docs/a.md'), static fn (): null => null); // opened: asked as it is
        $fetch = \array_pop($this->transport->held);
        \touch($this->server->path('docs/a.md'), $this->now + 60); // newer since
        $this->transport->calls = [];
        $round = 0;
        while (!\in_array('list docs', $this->transport->calls, strict: true)) {
            $files->poll();
            while ([] !== $this->transport->held) {
                \array_shift($this->transport->held)(); // in order, and what they ask in turn
            }
            $this->assertLessThan(50, ++$round, 'docs never listed');
        }
        $this->transport->hold = false;
        $fetch(); // what was asked before the listing, written
        $outside = new TempProject();

        if ('as it is now' === $answered) {
            $files->rename($this->cache->path('docs'), $outside->path('docs'));
            $this->assertFileExists($outside->path('docs/a.md'), 'what the listing found came: moved out');

            return;
        }

        try {
            $files->rename($this->cache->path('docs'), $outside->path('docs'));
            $this->fail('moved out');
        } catch (IOException $e) {
            $this->assertSame($this->cache->path('docs/a.md'), $e->getPath(), 'what the listing found still to come');
        }
    }

    public function testAFileBehindRemovedAndWrittenAgainHereIsTheUsersNotBehind(): void
    {
        $files = $this->newerCopyRefused();
        $files->remove($this->cache->path('docs/a.md'));
        $this->transport->fail = ['docs/a.md' => 'Permission denied'];
        $files->dumpFile($this->cache->path('docs/a.md'), content: 'mine'); // refused: kept here, unsent
        $outside = new TempProject();

        $files->rename($this->cache->path('docs'), $outside->path('docs'));

        $this->assertSame('mine', \file_get_contents($outside->path('docs/a.md')), 'the user\'s: moved out with its folder');
    }

    public function testAFileWhoseNewerCopyIsNotHereMovedIntoAFolderAllHereKeepsItFromMovingOut(): void
    {
        $files = $this->transport->filesystem($this->cache->dir);
        $files->listed($this->cache->dir);
        $files->listed($this->cache->path('docs'));
        $files->listed($this->cache->path('dst'));
        $files->listed($this->cache->path('dst/sub'));
        $files->available($this->cache->path('docs/a.md'), static fn (): null => null);
        \array_map(fn (string $at): bool => $files->available($this->cache->path($at), static fn (): null => null), ['dst/keep.md', 'dst/sub/s.md']);
        $this->server->write('docs/a.md', content: 'newer, there');
        \touch($this->server->path('docs/a.md'), $this->now + 60);
        $this->transport->fail = ['docs/a.md' => 'Permission denied'];
        $this->transport->calls = [];
        while (!\in_array('fetch docs/a.md', $this->transport->calls, strict: true)) {
            $files->poll(); // docs listed again: its newer a.md refused
        }
        $files->rename($this->cache->path('docs/a.md'), $this->cache->path('dst/a.md')); // into a folder all here
        $outside = new TempProject();

        try {
            $files->rename($this->cache->path('dst'), $outside->path('dst'));
            $this->fail('moved out');
        } catch (IOException $e) {
            $this->assertSame($this->cache->path('dst/a.md'), $e->getPath(), 'its newer copy, moved with it there, not here');
        }

        $this->assertSame('newer, there', \file_get_contents($this->server->path('dst/a.md')), 'not removed there');
    }

    public function testAFolderHoldingANameTheWalkCouldNotWriteIsNotMovedOutOfTheProject(): void
    {
        $this->transport->walks = true;
        $disk = new FailingDisk();
        $files = $this->transport->filesystem($this->cache->dir, disk: $disk);
        $this->server->write('zz/last.md', content: 'the walk\'s last');
        $files->listed($this->cache->dir);
        $files->listed($this->cache->path('docs')); // all of it here: landed before the walk is asked
        $files->available($this->cache->path('docs/a.md'), static fn (): null => null);
        $this->server->write('docs/new.md', content: 'only there');
        $disk->fail = ['docs/new.md'];
        $round = 0;
        while (!\is_file($this->cache->path('zz/last.md'))) {
            $files->poll(); // the walk, once asked, lands
            $this->pump(0.05);
            $this->assertLessThan(500, ++$round, 'never came');
        }
        $disk->fail = [];
        $outside = new TempProject();

        try {
            $files->rename($this->cache->path('docs'), $outside->path('docs'));
            $this->fail('moved out');
        } catch (IOException $e) {
            $this->assertSame($this->cache->path('docs'), $e->getPath(), 'what the walk could not write in it is not here');
        }

        $this->assertSame('only there', \file_get_contents($this->server->path('docs/new.md')));
    }

    public function testAFolderWhoseListingNeverMatchesTheFetchedStampMovesOutOnceItCame(): void
    {
        $this->transport->listedAs['docs/a.md'] = new RemoteStamp(999, 1); // what its listing says, not its fetch
        $this->server->write('docs/sub/s.md', content: 's');
        $this->transport->listedAs['docs/sub'] = new RemoteStamp(4096, 1); // a folder stamped, as SSH and FTP list one
        $files = $this->transport->filesystem($this->cache->dir);
        $files->listed($this->cache->dir);
        $files->listed($this->cache->path('docs'));
        $files->listed($this->cache->path('docs/sub')); // opened: all of it here too
        $files->available($this->cache->path('docs/sub/s.md'), static fn (): null => null);
        $files->available($this->cache->path('docs/a.md'), static fn (): null => null);
        $files->listed($this->cache->path('docs'));
        foreach (\range(1, end: 3) as $round) {
            $files->poll(); // docs asked again: its stamp never what the fetch said — asked for once
        }
        $outside = new TempProject();

        $files->rename($this->cache->path('docs'), $outside->path('docs'));

        $this->assertSame('a', \file_get_contents($outside->path('docs/a.md')), 'all of it came: moved out');
    }

    public function testARootTheReconnectCouldNotWriteAllOfIsStillAskedForWhenNeverAsked(): void
    {
        $disk = new FailingDisk();
        $files = $this->transport->filesystem($this->cache->dir, disk: $disk);
        $this->transport->down = 'Host is down';
        $files->listed($this->cache->dir); // lost with the link: never asked
        $this->transport->down = null;
        $disk->fail = ['other.txt'];
        $files->reconnect(); // the root, as it is — other.txt not written
        $disk->fail = [];
        $this->transport->calls = [];

        $this->assertFalse($files->listed($this->cache->dir), 'not taken for asked');
        $this->assertSame(['list '], $this->transport->calls);
    }

    public function testAFolderHoldingARefusedSaveIsNotReplacedByTheServersFile(): void
    {
        $log = new NotificationLog(new MockClock(), new EventDispatcher());
        $toasts = new ToastCenter(new FakeScheduler(), TestTui::create());
        $files = $this->transport->filesystem($this->cache->dir, log: $log, toasts: $toasts);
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
        $this->assertSame(['Could not write docs'], self::notWritten($log), 'said, once');
        $cards = \array_map(static fn (Toast $toast): string => $toast->message->plain(), $toasts->toasts());
        $this->assertContains('Could not write docs', $cards, 'on a card of its own: what the server refused since hides it not');
    }

    public function testAFullDiskNamesTheFirstFewItCouldNotWrite(): void
    {
        $disk = new FailingDisk();
        $status = new StatusBarWidget();
        $files = $this->transport->filesystem($this->cache->dir, $status, disk: $disk);
        $disk->fail = ['']; // every name: four files at the root
        $files->listed($this->cache->dir);
        $this->assertMatchesRegularExpression('/^Could not write [^,]+, [^,]+, [^,]+, …$/', $this->flashText($status), 'more: the first few');
    }

    public function testAListingOfAnotherFolderDoesNotEndWhatWasSaid(): void
    {
        $disk = new FailingDisk();
        $status = new StatusBarWidget();
        $files = $this->transport->filesystem($this->cache->dir, $status, disk: $disk);
        $files->listed($this->cache->dir);
        $disk->fail = ['docs/a.md'];
        $files->listed($this->cache->path('docs'));
        $this->assertSame('Could not write docs/a.md', $this->flashText($status));
        $status->flash('-');

        foreach (\range(1, end: 4) as $round) {
            $files->poll(); // the root and docs, in turn
        }

        $this->assertSame('-', $this->flashText($status), 'failing still in docs: the root\'s listing ends nothing of it');
    }

    public function testWhatIsNotWrittenIsSaidOnceNotByEveryPoll(): void
    {
        $disk = new FailingDisk();
        $log = new NotificationLog(new MockClock(), new EventDispatcher());
        $status = new StatusBarWidget();
        $files = $this->transport->filesystem($this->cache->dir, $status, disk: $disk, log: $log);
        $disk->fail = ['README.md', 'empty.txt', 'other.txt'];
        $files->listed($this->cache->dir);
        $this->assertSame('Could not write README.md, empty.txt, other.txt', $this->flashText($status), 'three: all named');

        $files->poll(); // the session's first round
        $files->poll(); // the root listed again, in turn
        $this->assertCount(1, self::notWritten($log), 'failing still: said once, not by every poll');

        $disk->fail = ['README.md', 'empty.txt', 'other.txt', 'docs/a.md'];
        $files->listed($this->cache->path('docs'));
        $this->assertSame(['Could not write docs/a.md'], \array_slice(self::notWritten($log), offset: 1), 'a name not said yet: said');
    }

    /** Named by name, whatever order the server lists them in. */
    public function testWhatIsNotWrittenIsNamedInOrderWhateverTheServersOrder(): void
    {
        $disk = new FailingDisk();
        $status = new StatusBarWidget();
        $log = new NotificationLog(new MockClock(), new EventDispatcher());
        $this->transport->backwards = true;
        $files = $this->transport->filesystem($this->cache->dir, $status, disk: $disk, log: $log);
        $disk->fail = ['README.md', 'empty.txt', 'other.txt', 'zz.txt', 'zy.txt'];

        $files->listed($this->cache->dir);
        $this->assertSame('Could not write README.md, empty.txt, other.txt', $this->flashText($status));
        $this->server->write('zz.txt', content: 'new there');
        $this->server->write('zy.txt', content: 'new there');
        $files->poll(); // the session's first round
        $files->poll(); // the root listed again, in turn

        $this->assertSame('Could not write zy.txt, zz.txt, README.md, …', \array_last(self::notWritten($log)), 'the news first, each by name');
    }

    public function testANameNotWrittenThenWrittenIsSaidAgainWhenItFailsOnceMore(): void
    {
        $disk = new FailingDisk();
        $log = new NotificationLog(new MockClock(), new EventDispatcher());
        $files = $this->transport->filesystem($this->cache->dir, disk: $disk, log: $log);
        $disk->fail = ['README.md'];
        $files->listed($this->cache->dir);
        $disk->fail = [];
        $files->poll(); // the session's first round
        $files->poll(); // the root listed again: written now, over
        $this->assertFileExists($this->cache->path('README.md'));
        \unlink($this->cache->path('README.md')); // to be written again
        $disk->fail = ['README.md'];

        $files->poll(); // the root listed again, in turn

        $this->assertSame(['Could not write README.md', 'Could not write README.md'], self::notWritten($log), 'the disk full again: said again');
    }

    public function testWhatWasNotSaidBeforeIsNamedFirst(): void
    {
        $disk = new FailingDisk();
        $log = new NotificationLog(new MockClock(), new EventDispatcher());
        $files = $this->transport->filesystem($this->cache->dir, disk: $disk, log: $log);
        $disk->fail = ['README.md', 'empty.txt', 'other.txt', 'zz.txt'];
        $files->listed($this->cache->dir);
        $this->server->write('zz.txt', content: 'new there');

        $files->poll(); // the session's first round
        $files->poll(); // the root listed again, in turn

        $this->assertSame('Could not write zz.txt, README.md, empty.txt, …', \array_last(self::notWritten($log)), 'the news first');
    }

    public function testANameNotWrittenInAFolderThatWentIsSaidAgainWhenTheFolderIsBack(): void
    {
        $disk = new FailingDisk();
        $log = new NotificationLog(new MockClock(), new EventDispatcher());
        $files = $this->transport->filesystem($this->cache->dir, disk: $disk, log: $log);
        $files->listed($this->cache->dir);
        $disk->fail = ['docs/a.md'];
        $files->listed($this->cache->path('docs'));
        new Disk()->remove($this->server->path('docs'));
        $files->poll(); // the session's first round
        $files->poll(); // the root listed again: docs went
        $this->assertDirectoryDoesNotExist($this->cache->path('docs'));
        $this->server->write('docs/a.md', content: 'back');

        foreach (\range(1, end: 4) as $round) {
            $files->poll(); // the root, then docs, in turn
        }
        $files->listed($this->cache->path('docs'));

        $this->assertSame(['Could not write docs/a.md', 'Could not write docs/a.md'], self::notWritten($log), 'a folder new again: what fails in it is new too');
    }

    public function testAWalkOnAFullDiskSaysSoOnceNotEachChunk(): void
    {
        [, , $log] = $this->walkingOntoAFullDisk();
        $this->walkLanded();

        $this->assertCount(1, self::notWritten($log));
    }

    /** @return iterable<string, array{string}> */
    public static function takenAway(): iterable
    {
        yield 'moved away' => ['rename'];
        yield 'removed' => ['remove'];
    }

    #[DataProvider('takenAway')]
    public function testANameNotWrittenInAFolderMovedOrRemovedHereIsSaidAgainWhenItIsBack(string $how): void
    {
        $disk = new FailingDisk();
        $log = new NotificationLog(new MockClock(), new EventDispatcher());
        $files = $this->transport->filesystem($this->cache->dir, disk: $disk, log: $log);
        $files->listed($this->cache->dir);
        $disk->fail = ['docs/a.md'];
        $files->listed($this->cache->path('docs'));
        'rename' === $how ? $files->rename($this->cache->path('docs'), $this->cache->path('elsewhere')) : $files->remove($this->cache->path('docs'));
        $this->server->write('docs/a.md', content: 'back');
        $files->mkdir($this->cache->path('docs'));

        foreach (\range(1, end: 4) as $round) {
            $files->poll(); // the root, then docs, in turn
        }

        $this->assertSame(['Could not write docs/a.md', 'Could not write docs/a.md'], self::notWritten($log), 'gone from here: what fails there anew is new too');
    }

    public function testANameTheServerDroppedThenMadeAgainIsSaidAgainWhenItFails(): void
    {
        $disk = new FailingDisk();
        $log = new NotificationLog(new MockClock(), new EventDispatcher());
        $files = $this->transport->filesystem($this->cache->dir, disk: $disk, log: $log);
        $files->listed($this->cache->dir);
        $disk->fail = ['docs/new.md'];
        $this->server->write('docs/new.md', content: 'new');
        $files->listed($this->cache->path('docs'));
        \unlink($this->server->path('docs/new.md'));
        foreach (\range(1, end: 4) as $round) {
            $files->poll(); // docs listed without it: over
        }
        $this->server->write('docs/new.md', content: 'again');

        foreach (\range(1, end: 4) as $round) {
            $files->poll(); // docs listed with it again
        }

        $this->assertSame(['Could not write docs/new.md', 'Could not write docs/new.md'], self::notWritten($log));
    }

    public function testAWalkDoesNotSayAgainWhatAListingSaid(): void
    {
        $this->transport->walks = true;
        $disk = new FailingDisk();
        $disk->fail = ['README.md'];
        $log = new NotificationLog(new MockClock(), new EventDispatcher());
        $files = $this->transport->filesystem($this->cache->dir, disk: $disk, log: $log);
        $files->listed($this->cache->dir);

        $files->poll(); // the walk, failing it too
        $this->await(fn (): bool => \is_file($this->cache->path('docs/a.md')), what: 'the walk landed');
        $files->poll(); // the root listed again, failing it again

        $this->assertSame(['Could not write README.md'], self::notWritten($log), 'what the root\'s listing said, the walk forgets not');
    }

    public function testANameAWalkWroteIsSaidAgainWhenItFailsOnceMore(): void
    {
        $this->transport->walks = true;
        $disk = new FailingDisk();
        $disk->fail = ['README.md'];
        $log = new NotificationLog(new MockClock(), new EventDispatcher());
        $files = $this->transport->filesystem($this->cache->dir, disk: $disk, log: $log);
        $files->listed($this->cache->dir); // said
        $disk->fail = []; // room again
        $files->poll(); // the walk: it writes it
        $this->await(fn (): bool => \is_file($this->cache->path('README.md')), what: 'the walk wrote it');
        \unlink($this->cache->path('README.md')); // gone here, unseen
        $disk->fail = ['README.md']; // full again

        foreach (\range(1, end: 4) as $round) {
            $files->poll(); // the root listed again: failing it once more
        }

        $this->assertSame(['Could not write README.md', 'Could not write README.md'], self::notWritten($log));
    }

    public function testARefusedNameRemovedHereIsSaidAgainWhenItIsBackAndFails(): void
    {
        $disk = new FailingDisk();
        $log = new NotificationLog(new MockClock(), new EventDispatcher());
        $files = $this->transport->filesystem($this->cache->dir, disk: $disk, log: $log);
        $files->listed($this->cache->dir);
        \mkdir($this->cache->path('docs/a.md')); // the user's folder where the server has a file
        \file_put_contents($this->cache->path('docs/a.md/mine.txt'), data: 'mine');
        $files->listed($this->cache->path('docs')); // refused: said
        $files->remove($this->cache->path('docs/a.md'));
        $this->server->write('docs/a.md', content: 'back');
        $disk->fail = ['docs/a.md']; // full

        foreach (\range(1, end: 4) as $round) {
            $files->poll(); // docs listed: failing it
        }

        $this->assertSame(['Could not write docs/a.md', 'Could not write docs/a.md'], self::notWritten($log));
    }

    /** @return iterable<string, array{string}> why the walk cannot write the server's new name */
    public static function whyNotWritten(): iterable
    {
        yield 'the disk is full' => ['full'];
        yield 'the user\'s folder stands there' => ['theirs'];
    }

    #[DataProvider('whyNotWritten')]
    public function testAListingAskedBeforeTheWalkThatDidNotHaveANameEndsNothingOfIt(string $why): void
    {
        [$files, , $log] = $this->aTreeOfMoreThanAChunkOnAFullDisk();
        $this->transport->hold = true;
        $this->transport->actNow = true; // each read as asked, answered later
        $files->poll(); // the walk's prelude: composer.json
        $files->listed($this->cache->path('many')); // asked before the server made one more
        $this->server->write('many/0-new.dat', content: 'new'); // in the walk's first chunk
        if ('theirs' === $why) {
            \mkdir($this->cache->path('many/0-new.dat'));
            \file_put_contents($this->cache->path('many/0-new.dat/mine.txt'), data: 'mine');
        }
        $this->transport->held[0](); // composer.json
        $this->transport->held[2](); // the link is up: the walk asked
        $this->assertSame('walk ', \array_last($this->transport->calls));

        $this->transport->held[3](); // its first chunk fails, the new name with it
        $this->transport->held[1](); // many listed, without it
        $this->transport->hold = false;
        $this->walkLanded();

        $this->assertStringStartsWith('Could not write many/0-new.dat', (string) \array_last(self::notWritten($log)), 'the listing never had it: the walk says it');
    }

    public function testANameNotWrittenInAFolderMovedOverHereIsSaidAgainWhenItIsBack(): void
    {
        $disk = new FailingDisk();
        $disk->fail = ['docs/a.md'];
        $log = new NotificationLog(new MockClock(), new EventDispatcher());
        $files = $this->transport->filesystem($this->cache->dir, disk: $disk, log: $log);
        $files->listed($this->cache->dir);
        $files->listed($this->cache->path('docs')); // said
        \unlink($this->server->path('docs/a.md')); // the server's docs empty: a folder may be moved over it
        $files->rename($this->cache->path('dst'), $this->cache->path('docs'), overwrite: true);
        $this->server->write('docs/a.md', content: 'back');

        $files->listed($this->cache->path('docs')); // docs opened again: failing it

        $this->assertSame(['Could not write docs/a.md', 'Could not write docs/a.md'], self::notWritten($log));
    }

    public function testAWalkSaysWhatStandsOfTheUsersWhereNoListingHasBeen(): void
    {
        $this->transport->walks = true;
        $log = new NotificationLog(new MockClock(), new EventDispatcher());
        $files = $this->transport->filesystem($this->cache->dir, log: $log);
        $files->listed($this->cache->dir); // docs here, never listed
        \mkdir($this->cache->path('docs/a.md')); // the user's folder where the server has a file
        \file_put_contents($this->cache->path('docs/a.md/mine.txt'), data: 'mine');

        $files->poll(); // the walk
        $this->await(fn (): bool => \is_file($this->cache->path('dst/sub/s.md')), what: 'the walk landed');

        $this->assertSame(['Could not write docs/a.md'], self::notWritten($log));
    }

    public function testAFolderNameAWalkWroteIsSaidAgainWhenItFailsOnceMore(): void
    {
        $this->transport->walks = true;
        $disk = new FailingDisk();
        $log = new NotificationLog(new MockClock(), new EventDispatcher());
        $files = $this->transport->filesystem($this->cache->dir, disk: $disk, log: $log);
        \file_put_contents($this->cache->path('docs'), data: 'mine'); // the server's folder, the user's file here
        $files->listed($this->cache->dir); // said
        \unlink($this->cache->path('docs'));
        $files->poll(); // the walk: it makes the folder
        $this->await(fn (): bool => \is_file($this->cache->path('docs/a.md')), what: 'the walk landed');
        new Disk()->remove($this->cache->path('docs')); // gone here, unseen
        $disk->failMkdir = ['docs']; // full

        foreach (\range(1, end: 4) as $round) {
            $files->poll(); // the root listed again: not made once more
        }

        $this->assertSame(['Could not write docs', 'Could not write docs'], self::notWritten($log));
    }

    public function testAWalkSaysNothingOfWhatWentBetweenItsChunks(): void
    {
        [$files, , $log] = $this->walkingOntoAFullDisk();

        $files->remove($this->cache->path('many'));
        $this->walkLanded();

        $this->assertSame([], self::notWritten($log), 'gone before the walk landed: nothing of it to say');
    }

    public function testAWalkSaysNothingOfWhatAListingWroteBetweenItsChunks(): void
    {
        [$files, $disk, $log] = $this->walkingOntoAFullDisk();

        $disk->fail = []; // room again
        $files->listed($this->cache->path('many')); // all of it written
        $this->walkLanded();

        $this->assertSame([], self::notWritten($log), 'written before the walk landed: nothing of it to say');
    }

    public function testWhatStandsOfTheUsersAtAServersNameIsSaidOnceNotByEveryPoll(): void
    {
        $log = new NotificationLog(new MockClock(), new EventDispatcher());
        $files = $this->transport->filesystem($this->cache->dir, log: $log);
        \file_put_contents($this->cache->path('docs'), data: 'mine'); // the server's folder, the user's file here

        $files->listed($this->cache->dir);
        foreach (\range(1, end: 4) as $round) {
            $files->poll(); // the root listed again, docs refused again
        }

        $this->assertSame('mine', \file_get_contents($this->cache->path('docs')));
        $this->assertSame(['Could not write docs'], self::notWritten($log));
    }

    public function testAWalkSaysNothingOfWhatAListingAskedBeforeItWroteBetweenItsChunks(): void
    {
        [$files, $disk, $log] = $this->aTreeOfMoreThanAChunkOnAFullDisk();
        $from = \count($this->transport->calls);
        $this->transport->hold = true;
        $files->poll(); // the walk's prelude: composer.json
        $files->listed($this->cache->path('many')); // asked before the walk, landing after its first chunk
        $this->assertSame(['fetch composer.json', 'list many'], \array_slice($this->transport->calls, $from));
        $answer = function (string $call) use ($from): void {
            $at = \array_search($call, \array_slice($this->transport->calls, $from), strict: true);
            $this->assertIsInt($at, "{$call} asked");
            $this->transport->held[$at]();
        };
        $answer('fetch composer.json');
        $answer('list '); // no composer.json, the link is up: the walk asked
        $answer('walk '); // its first chunk fails

        $disk->fail = []; // room again
        $answer('list many'); // all of it written
        $this->transport->hold = false;
        $this->walkLanded();

        $this->assertSame([], self::notWritten($log), 'written before the walk landed: nothing of it to say');
    }

    public function testAWalkSaysNothingOfANameAListingAskedSinceNoLongerHas(): void
    {
        [$files, , $log] = $this->aTreeOfMoreThanAChunkOnAFullDisk();
        $this->transport->hold = true;
        $this->transport->actNow = true; // each read as asked, answered later
        $files->poll(); // the walk's prelude: composer.json
        $this->transport->held[0](); // composer.json
        $this->transport->held[1](); // the link is up: the walk asked
        $this->transport->held[2](); // its first chunk fails many/0.dat
        \unlink($this->server->path('many/0.dat')); // the server's, gone

        $files->listed($this->cache->path('many')); // asked since: without it
        $this->transport->held[3]();
        $this->transport->hold = false;
        $this->walkLanded();

        $this->assertSame([], \array_filter(self::notWritten($log), static fn (string $said): bool => \str_contains($said, 'many/0.dat')), 'gone from the server: nothing to say of it');
    }

    public function testAWalkSaysNothingOfANameAListingAskedBetweenItsChunksNoLongerHas(): void
    {
        $this->server->write('more/0.txt', content: '');
        foreach (\range(1, end: 500) as $i) {
            \touch($this->server->path("more/{$i}.txt")); // a third chunk
        }
        [$files, , $log] = $this->aTreeOfMoreThanAChunkOnAFullDisk();
        $this->transport->hold = true;
        $this->transport->actNow = true; // each read as asked, answered later
        $files->poll(); // the walk's prelude: composer.json
        $this->transport->held[0](); // composer.json
        $this->transport->held[1](); // the link is up: the walk asked
        $this->transport->held[2](); // its first chunk lands
        \unlink($this->server->path('many/99.dat')); // in its second chunk: the server's, gone
        $files->listed($this->cache->path('many')); // asked after the walk's answer: without it

        $between = [];
        EventLoop::defer(function () use (&$between): void { // after the second chunk, before the third
            $between = [\is_file($this->cache->path('more/0.txt')), \is_file($this->cache->path('zz/last.md'))];
            $this->transport->held[3]();
        });
        $this->transport->hold = false;
        $this->walkLanded();

        $this->assertSame([true, false], $between, 'the listing landed after the second chunk tried many/99.dat, before the walk landed');
        $this->assertSame([], \array_filter(self::notWritten($log), static fn (string $said): bool => \str_contains($said, 'many/99.dat')), 'gone from the server: nothing to say of it');
    }

    public function testAWalkSaysNothingOfWhatWeMadeThereSince(): void
    {
        [$files, $disk, $log] = $this->walkingOntoAFullDisk();

        $disk->fail = []; // room for ours
        $files->dumpFile($this->cache->path('many/0.dat'), 'ours');
        $disk->fail = ['.dat'];
        $this->walkLanded();

        $said = self::notWritten($log);
        $this->assertNotSame([], $said);
        $this->assertSame([], \array_filter($said, static fn (string $card): bool => \str_contains($card, 'many/0.dat')), 'ours, written: nothing to say of it');
    }

    public function testAWalkSaysNothingOfWhatWasInAFolderMovedOverSince(): void
    {
        [$files, $disk, $log] = $this->aTreeOfMoreThanAChunkOnAFullDisk();
        $disk->fail = ['.dat', 'docs/a.md'];
        $files->poll(); // the walk: its first chunk fails docs/a.md

        \unlink($this->server->path('docs/a.md')); // the server's docs empty: a folder may be moved over it
        $files->rename($this->cache->path('dst'), $this->cache->path('docs'), overwrite: true);
        $this->walkLanded();

        $this->assertSame([], \array_filter(self::notWritten($log), static fn (string $card): bool => \str_contains($card, 'docs/a.md')), 'moved over: nothing of it to say');
    }

    public function testAWalkSaysNothingOfWhatACopyIntoAFolderThatStoodWroteSince(): void
    {
        $this->server->write('docs/b.md', content: 'b');
        [$files, $disk, $log] = $this->aTreeOfMoreThanAChunkOnAFullDisk();
        $disk->fail = ['.dat', 'docs/a.md', 'docs/b.md'];
        \mkdir($this->cache->path('dst/keep.md')); // the user's folder where the server has a file: refused
        \file_put_contents($this->cache->path('dst/keep.md/mine.txt'), data: 'mine');
        $files->poll(); // the walk: its first chunk fails docs/a.md, docs/b.md, dst/keep.md
        \mkdir($this->cache->path('mine'));
        \file_put_contents($this->cache->path('mine/a.md'), data: 'mine');

        $disk->fail = ['.dat']; // room for it
        $files->copy($this->cache->path('mine'), $this->cache->path('docs')); // into docs, which stands
        $out = $this->server->dir.'-out'; // out of the project: nothing made in it
        try {
            $files->copy($this->cache->path('mine'), $out);
            $this->walkLanded();
        } finally {
            new Disk()->remove($out);
        }

        $this->assertSame('mine', \file_get_contents($this->cache->path('docs/a.md')));
        $said = (string) \array_last(self::notWritten($log));
        $this->assertStringNotContainsString('docs/a.md', $said, 'written by the copy: nothing to say of it');
        $this->assertStringStartsWith('Could not write docs/b.md, dst/keep.md', $said, 'not by the copy: said');
    }

    public function testAWalkSaysWhatStoodOfTheUsersBeforeAMakeOfOursThere(): void
    {
        [$files, , $log] = $this->aTreeOfMoreThanAChunkOnAFullDisk();
        \mkdir($this->cache->path('dst/keep.md')); // the user's folder where the server has a file: refused
        \file_put_contents($this->cache->path('dst/keep.md/mine.txt'), data: 'mine');
        $files->poll(); // the walk: its first chunk refuses dst/keep.md

        $files->mkdir($this->cache->path('dst')); // a make of ours where it stands: not its
        $this->walkLanded();

        $this->assertStringContainsString('dst/keep.md', (string) \array_last(self::notWritten($log)), 'the user\'s there before the make: said');
    }

    public function testWhatAListingOfAFolderSaidBeforeItMovedIsNotSaidWhereItIsNow(): void
    {
        [$files, , $log] = $this->walkingOntoAFullDisk(); // many/0.dat among what it could not write
        \unlink($this->server->path('many/0.dat')); // the server's, gone
        $files->listed($this->cache->path('many')); // asked after the walk's answer: without it, saying the rest

        $files->rename($this->cache->path('many'), $this->cache->path('moved'));
        $this->walkLanded();

        $this->assertNotSame([], self::notWritten($log), 'the listing said the rest');
        $this->assertSame([], \array_filter(self::notWritten($log), static fn (string $card): bool => \str_contains($card, 'moved/')), 'said, or gone, before it moved');
    }

    public function testAFolderOfOursWhereTheServerHasAFileDoesNotEndTheWalksFailure(): void
    {
        [$files, $disk, $log] = $this->aTreeOfMoreThanAChunkOnAFullDisk();
        $disk->fail = ['.dat', 'dst/keep.md'];
        $files->poll(); // the walk: its first chunk fails the server's file dst/keep.md
        $this->transport->hold = true; // the server's side of what follows: never answered

        $files->mkdir($this->cache->path('dst/keep.md')); // a folder of ours there
        $this->walkLanded();

        $this->assertStringContainsString('dst/keep.md', (string) \array_last(self::notWritten($log)), 'not the server\'s kind: not written');
    }

    public function testWhatAWalkCouldNotWriteInAFolderMovedOntoAListedNameIsSaidThere(): void
    {
        [$files, , $log] = $this->walkingOntoAFullDisk(); // many/*.dat it could not write
        $files->listed($this->cache->path('dst')); // asked after the walk's answer, landed: of what dst was
        $this->transport->hold = true; // the server's side of the move: never answered

        $files->rename($this->cache->path('many'), $this->cache->path('dst'), overwrite: true);
        $this->walkLanded();

        $this->assertStringStartsWith('Could not write dst/', (string) \array_last(self::notWritten($log)), 'that listing was of another folder');
    }

    public function testWhatAWalkCouldNotWriteInAFolderMovedHereIsSaidWhereItIsNow(): void
    {
        [$files, , $log] = $this->walkingOntoAFullDisk(); // many/0.dat among what it could not write

        $files->rename($this->cache->path('many'), $this->cache->path('moved'));
        $this->walkLanded();

        $this->assertStringStartsWith('Could not write moved/', (string) \array_last(self::notWritten($log)));
    }

    /**
     * A tree of more than a chunk, none of it written here, walked: its first
     * chunk landed, the rest a loop turn each.
     *
     * @return array{RemoteFilesystem, FailingDisk, NotificationLog}
     */
    private function walkingOntoAFullDisk(): array
    {
        [$files, $disk, $log] = $this->aTreeOfMoreThanAChunkOnAFullDisk();
        $files->poll();

        return [$files, $disk, $log];
    }

    /**
     * A tree of more than a chunk on the server, none of it to be written
     * here, the root listed: the walk not asked yet.
     *
     * @return array{RemoteFilesystem, FailingDisk, NotificationLog}
     */
    private function aTreeOfMoreThanAChunkOnAFullDisk(): array
    {
        $this->server->write('many/0.dat', content: '');
        foreach (\range(1, end: 600) as $i) {
            \touch($this->server->path("many/{$i}.dat"));
        }
        $this->transport->walks = true;
        $disk = new FailingDisk();
        $disk->fail = ['.dat'];
        $log = new NotificationLog(new MockClock(), new EventDispatcher());
        $files = $this->transport->filesystem($this->cache->dir, disk: $disk, log: $log);
        $this->server->write('zz/last.md', content: 'the walk\'s last'); // after many/ as it walks: its landing
        $files->listed($this->cache->dir); // zz here: what is in it the walk's

        return [$files, $disk, $log];
    }

    private function walkLanded(): void
    {
        $this->await(fn (): bool => \is_file($this->cache->path('zz/last.md')), what: 'the walk\'s last chunk');
    }

    /** @return iterable<string, array{string}> where what a copy into docs holds at a.md, said not written, comes from */
    public static function saidAndCopied(): iterable
    {
        yield 'the copy brings it' => ['src2/a.md'];
        yield 'only the target held it' => ['docs/a.md'];
    }

    /** Said not written or not, what a copy holds goes: what only the target held, made here outside Porta, too. */
    #[DataProvider('saidAndCopied')]
    public function testACopyHoldingANameSaidNotWrittenSendsIt(string $made): void
    {
        $disk = new FailingDisk();
        $disk->fail = ['docs/a.md'];
        $files = $this->transport->filesystem($this->cache->dir, disk: $disk);
        $files->listed($this->cache->dir);
        $files->listed($this->cache->path('docs')); // full: said
        $disk->fail = [];
        $this->cache->write($made, content: 'copied');
        $this->cache->write('src2/b.md', content: 'b');

        $files->copy($this->cache->path('src2'), $this->cache->path('docs'));

        $this->assertSame('copied', \file_get_contents($this->server->path('docs/a.md')), 'sent');
    }

    /** @return list<string> what the log says could not be written, oldest first */
    private static function notWritten(NotificationLog $log): array
    {
        $texts = \array_map(static fn (array $entry): string => $entry['text'], $log->entries());

        return \array_values(\array_map(static fn (string $text): string => (string) \strstr($text, needle: 'Could not write'), \array_filter($texts, static fn (string $text): bool => \str_contains(
            $text,
            'Could not write',
        ))));
    }
}
