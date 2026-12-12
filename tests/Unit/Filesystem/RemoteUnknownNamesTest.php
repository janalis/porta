<?php

declare(strict_types=1);

namespace Porta\Tests\Unit\Filesystem;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Porta\Filesystem\RemoteIndex;
use Porta\Tests\Support\FakeRemoteTransport;
use Porta\Tests\Support\PumpsLoop;
use Porta\Tests\Support\StatusReads;
use Porta\Tests\Support\TempProject;
use Porta\Widget\StatusBarWidget;
use Symfony\Component\Filesystem\Exception\IOExceptionInterface;
use Symfony\Component\Filesystem\Filesystem;

/**
 * A name the index never knew, where the server has the other kind: the
 * user's in a folder whose listing landed — kept, the server's refused — a
 * stale one of the server's where the index cannot vouch for its folder.
 */
final class RemoteUnknownNamesTest extends TestCase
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

    public function testAFileOfTheUsersWhereTheServerMadeAFolderIsKept(): void
    {
        $status = new StatusBarWidget();
        $files = $this->transport->filesystem($this->cache->dir, $status);
        $files->listed($this->cache->dir);
        $files->listed($this->cache->path('dst'));
        \file_put_contents($this->cache->path('extra'), data: 'mine'); // an agent's: never known
        \file_put_contents($this->cache->path('dst/extra'), data: 'mine too');
        $this->server->write('extra/x.md', content: 'theirs');
        $this->server->write('dst/extra/y.md', content: 'theirs');

        foreach (\range(1, end: 4) as $round) {
            $files->poll(); // every folder in turn
        }

        $this->assertSame('mine', \file_get_contents($this->cache->path('extra')), 'the index knows its folder: never the server\'s');
        $this->assertSame('mine too', \file_get_contents($this->cache->path('dst/extra')));
        $this->assertStringContainsString('Could not write', $this->flashText($status), 'the server\'s folder refused, and said');
    }

    public function testAnIndexReadBackKnowsTheRootSoTheUsersFileThereIsKept(): void
    {
        $this->transport->filesystem($this->cache->dir)->listed($this->cache->dir); // a session before: kept
        \file_put_contents($this->cache->path('extra'), data: 'mine'); // an agent's: never known
        $this->server->write('extra/x.md', content: 'theirs');

        $this->transport->filesystem($this->cache->dir)->listed($this->cache->dir);

        $this->assertSame('mine', \file_get_contents($this->cache->path('extra')));
    }

    public function testOnlyTheRootsOwnListingKnowsIt(): void
    {
        $this->cache->write('docs', content: 'stale: a session\'s whose index was lost');
        $files = $this->transport->filesystem($this->cache->dir);
        $files->listed($this->cache->path('dst')); // a folder's listing first: the root's names still unknown

        $files->listed($this->cache->dir);

        $this->assertDirectoryExists($this->cache->path('docs'), 'stale: the server\'s folder is there now');
    }

    public function testBelowTheRootTooAFolderNeverListedSinceTheIndexWasLostVouchesForNothing(): void
    {
        $this->cache->write('dst/sub', content: 'stale: a session\'s whose index was lost');
        $files = $this->transport->filesystem($this->cache->dir);
        $files->listed($this->cache->dir); // dst known: a folder, its listing not landed yet

        $files->listed($this->cache->path('dst'));

        $this->assertDirectoryExists($this->cache->path('dst/sub'), 'stale: the server\'s folder is there now');
    }

    public function testAnEmptyFolderOfTheUsersWhereTheServerHasAFileGoes(): void
    {
        $files = $this->transport->filesystem($this->cache->dir);
        $files->listed($this->cache->dir);
        \mkdir($this->cache->path('build')); // an agent's: never known, nothing in it
        $this->server->write('build', content: 'theirs');

        foreach (\range(1, end: 4) as $round) {
            $files->poll();
        }

        $this->assertFileExists($this->cache->path('build'), 'nothing in it lost: the server\'s file is there now');
        $this->assertDirectoryDoesNotExist($this->cache->path('build'));
    }

    public function testAFileOfTheUsersInAFolderNeverListedOfAnIntactIndexIsKept(): void
    {
        $files = $this->transport->filesystem($this->cache->dir);
        $files->listed($this->cache->dir); // dst known: a folder, never listed
        \file_put_contents($this->cache->path('dst/extra'), data: 'mine'); // an agent's: never known
        $this->server->write('dst/extra/y.md', content: 'theirs');

        $files->listed($this->cache->path('dst'));

        $this->assertSame('mine', \file_get_contents($this->cache->path('dst/extra')));
    }

    public function testPortasOwnFolderAloneIsNoLostIndex(): void
    {
        $this->cache->write('.porta/settings.json', content: '{}'); // Porta's own, made first
        $this->cache->write('.porta.json', content: '{}');
        $this->cache->write('.DS_Store', content: 'the Finder\'s');
        $files = $this->transport->filesystem($this->cache->dir);
        $files->listed($this->cache->dir);
        \file_put_contents($this->cache->path('dst/extra'), data: 'mine'); // an agent's: never known
        $this->server->write('dst/extra/y.md', content: 'theirs');

        $files->listed($this->cache->path('dst'));

        $this->assertSame('mine', \file_get_contents($this->cache->path('dst/extra')));
        $this->assertFileDoesNotExist($this->cache->path('.porta/remote-index-lost.json'), 'nothing stale to mark');
    }

    public function testAnIndexLostStaysLostInTheSessionsAfter(): void
    {
        $this->cache->write('dst/sub', content: 'stale: a session\'s whose index was lost');
        $this->transport->filesystem($this->cache->dir)->listed($this->cache->dir); // saved knowing something, dst never listed

        $this->transport->filesystem($this->cache->dir)->listed($this->cache->path('dst'));

        $this->assertDirectoryExists($this->cache->path('dst/sub'), 'stale still: the server\'s folder is there now');
    }

    public function testWithTheIndexLostTheRootListedOnceVouchesInTheSessionsAfter(): void
    {
        $this->cache->write('old', content: 'stale: a session\'s whose index was lost');
        $this->transport->filesystem($this->cache->dir)->listed($this->cache->dir); // the root listed since
        \file_put_contents($this->cache->path('extra'), data: 'mine'); // an agent's, between the sessions
        $this->server->write('extra/x.md', content: 'theirs');

        $this->transport->filesystem($this->cache->dir)->listed($this->cache->dir);

        $this->assertSame('mine', \file_get_contents($this->cache->path('extra')));
    }

    public function testWithTheIndexLostAFolderMadeHereVouchesForWhatIsInIt(): void
    {
        $this->cache->write('old', content: 'stale: a session\'s whose index was lost');
        $files = $this->transport->filesystem($this->cache->dir);
        $files->listed($this->cache->dir);
        $files->mkdir($this->cache->path('new')); // nothing in it stale
        \file_put_contents($this->cache->path('new/notes'), data: 'mine'); // an agent's: never known
        $this->server->write('new/notes/y.md', content: 'theirs');

        foreach (\range(1, end: 4) as $round) {
            $files->poll();
        }

        $this->assertSame('mine', \file_get_contents($this->cache->path('new/notes')));
    }

    public function testWithTheIndexLostANameMadeSinceIsTheUsersInAFolderNeverListed(): void
    {
        $this->cache->write('old', content: 'stale: a session\'s whose index was lost');
        $files = $this->transport->filesystem($this->cache->dir);
        $files->listed($this->cache->dir);
        \mkdir($this->cache->path('b')); // made since: copied here, say
        \file_put_contents($this->cache->path('b/x'), data: 'mine'); // an agent's: never known
        $this->server->write('b/x/y.md', content: 'theirs');

        $files->listed($this->cache->path('b'));

        $this->assertSame('mine', \file_get_contents($this->cache->path('b/x')));
    }

    public function testWithTheIndexLostAFolderMadeWhereOneStoodVouchesForNothing(): void
    {
        $this->cache->write('dst/sub', content: 'stale: a session\'s whose index was lost');
        $files = $this->transport->filesystem($this->cache->dir);
        $files->listed($this->cache->dir);
        $files->mkdir($this->cache->path('dst')); // there already: what is in it may be stale

        $files->listed($this->cache->path('dst'));

        $this->assertDirectoryExists($this->cache->path('dst/sub'), 'stale: the server\'s folder is there now');
    }

    public function testAnIndexLostAgainForgetsWhatTheLossBeforeLearnt(): void
    {
        $this->cache->write('old', content: 'stale');
        $this->transport->filesystem($this->cache->dir)->listed($this->cache->dir); // the root listed: kept beside it
        \unlink($this->cache->path('.porta/remote-index.json')); // lost again, its mark left
        $this->cache->write('notes', content: 'stale: from before this loss');
        $this->server->write('notes/x.md', content: 'theirs');

        $this->transport->filesystem($this->cache->dir)->listed($this->cache->dir);

        $this->assertDirectoryExists($this->cache->path('notes'), 'stale: the server\'s folder is there now');
    }

    public function testACacheEmptiedButForTheMarkOfALossBeforeIsNoLostIndex(): void
    {
        $this->cache->write('old', content: 'stale');
        $this->transport->filesystem($this->cache->dir)->listed($this->cache->dir); // lost: marked
        \array_map(fn (string $name) => new Filesystem()->remove($this->cache->path($name)), ['old', 'README.md', 'docs', 'dst', '.porta/remote-index.json']);
        $files = $this->transport->filesystem($this->cache->dir); // nothing here to be stale, the old mark left
        \file_put_contents($this->cache->path('old'), data: 'mine'); // an agent's, at a name the old mark says
        $this->server->write('old/x.md', content: 'theirs');

        $files->listed($this->cache->dir);

        $this->assertSame('mine', \file_get_contents($this->cache->path('old')));
    }

    public function testAListingWithoutAStaleNameEndsIt(): void
    {
        $this->cache->write('old', content: 'stale: the server removed it before the index was lost');
        $files = $this->transport->filesystem($this->cache->dir);

        $files->listed($this->cache->dir); // all the root's learnt, and `old` the server has no more

        $this->assertFileDoesNotExist($this->cache->path('.porta/remote-index-lost.json'), 'nothing stale left');
    }

    public function testWithTheIndexLostWhatIsMadeAsTheProjectOpensIsTheUsers(): void
    {
        $this->cache->write('old', content: 'stale');
        $files = $this->transport->filesystem($this->cache->dir); // opening: what stands here taken now
        \file_put_contents($this->cache->path('config'), data: 'mine'); // an agent's, before the first listing
        $this->server->write('config/x.md', content: 'theirs');

        $files->listed($this->cache->dir);

        $this->assertSame('mine', \file_get_contents($this->cache->path('config')));
    }

    public function testWithTheIndexLostAStaleNameRenamedFirstThingIsStaleWhereItWent(): void
    {
        $this->cache->write('old', content: 'stale');
        $files = $this->transport->filesystem($this->cache->dir);
        $files->rename($this->cache->path('old'), $this->cache->path('moved')); // before any listing

        $this->assertSame(['moved'], \json_decode((string) \file_get_contents($this->cache->path('.porta/remote-index-lost.json')), associative: true, flags: \JSON_THROW_ON_ERROR));
    }

    public function testWithTheIndexLostAStaleFolderTheServerMadeAFileIsReplaced(): void
    {
        $this->cache->write('a/f.php', content: 'stale');
        $this->server->write('a', content: 'theirs now');
        $files = $this->transport->filesystem($this->cache->dir);

        $files->listed($this->cache->dir);

        $this->assertFileExists($this->cache->path('a'), 'the server\'s file: its placeholder');
        $this->assertDirectoryDoesNotExist($this->cache->path('a'));
    }

    public function testWithTheIndexLostTheWalkVouchesForNothing(): void
    {
        $this->cache->write('dst/sub', content: 'stale: a session\'s whose index was lost');
        $this->transport->walks = true;
        $files = $this->transport->filesystem($this->cache->dir);
        $files->listed($this->cache->dir);

        $files->poll(); // the walk: dst, then dst/sub
        $this->turn();

        $this->assertFileExists($this->cache->path('dst/sub/s.md'), 'stale: the server\'s folder is there now');
    }

    public function testAFolderTheWalkLandedKnowsWhatIsInIt(): void
    {
        $this->transport->walks = true;
        $files = $this->transport->filesystem($this->cache->dir);
        $files->listed($this->cache->dir);
        $files->poll(); // the walk: dst and all in it
        $this->turn();
        \file_put_contents($this->cache->path('dst/extra'), data: 'mine'); // an agent's: never known
        $this->server->write('dst/extra/y.md', content: 'theirs');

        $files->listed($this->cache->path('dst'));

        $this->assertSame('mine', \file_get_contents($this->cache->path('dst/extra')));
    }

    public function testAFolderMadeHereKnowsWhatIsInIt(): void
    {
        $files = $this->transport->filesystem($this->cache->dir);
        $files->listed($this->cache->dir);
        $files->mkdir($this->cache->path('made')); // all of what is in it ours
        \file_put_contents($this->cache->path('made/extra'), data: 'mine'); // an agent's: never known
        $this->server->write('made/extra/y.md', content: 'theirs');

        foreach (\range(1, end: 4) as $round) {
            $files->poll();
        }

        $this->assertSame('mine', \file_get_contents($this->cache->path('made/extra')));
    }

    public function testWithTheIndexLostAStaleFolderRemovedThenMadeHereAgainHoldsTheUsers(): void
    {
        $this->cache->write('d/x', content: 'stale: a session\'s whose index was lost');
        $files = $this->transport->filesystem($this->cache->dir);
        new Filesystem()->remove($this->cache->path('d')); // gone outside Porta
        $files->mkdir($this->cache->path('d')); // made where nothing stood: nothing in it stale
        \file_put_contents($this->cache->path('d/x'), data: 'mine'); // an agent's: never known
        $this->server->write('d/x/y.md', content: 'theirs');

        foreach (\range(1, end: 4) as $round) {
            $files->poll();
        }

        $this->assertSame('mine', \file_get_contents($this->cache->path('d/x')));
    }

    public function testWithTheIndexLostAStaleFolderRemovedThenCopiedOverHoldsTheUsers(): void
    {
        $this->cache->write('d/x', content: 'stale: a session\'s whose index was lost');
        $this->cache->write('src/kept.md', content: 'k');
        $files = $this->transport->filesystem($this->cache->dir);
        new Filesystem()->remove($this->cache->path('d')); // gone outside Porta
        $files->copy($this->cache->path('src'), $this->cache->path('d')); // made where nothing stood
        \file_put_contents($this->cache->path('d/x'), data: 'mine'); // an agent's: never known
        $this->server->write('d/x/y.md', content: 'theirs');

        foreach (\range(1, end: 4) as $round) {
            $files->poll();
        }

        $this->assertSame('mine', \file_get_contents($this->cache->path('d/x')));
    }

    /** @return iterable<string, array{string}> */
    public static function makes(): iterable
    {
        yield 'a folder made' => ['mkdir'];
        yield 'a folder copied' => ['copy'];
        yield 'a file written' => ['write'];
        yield 'a folder moved' => ['move'];
    }

    #[DataProvider('makes')]
    public function testWithTheIndexLostWhatAMakeMakesWhereNothingStoodHoldsNothingStaleItsParentsToo(string $make): void
    {
        $this->cache->write('a/z', content: 'stale: a session\'s whose index was lost');
        $this->cache->write('src/kept.md', content: 'k');
        $files = $this->transport->filesystem($this->cache->dir);
        new Filesystem()->remove($this->cache->path('a')); // gone outside Porta
        $this->transport->hold = true; // nothing answered: told as it is made

        match ($make) {
            'mkdir' => $files->mkdir($this->cache->path('a/b')),
            'copy' => $files->copy($this->cache->path('src'), $this->cache->path('a/b')),
            'write' => $files->dumpFile($this->cache->path('a/b'), 'new'),
            default => $files->rename($this->cache->path('src'), $this->cache->path('a/b')),
        };

        $this->assertSame(['a/z'], new RemoteIndex($this->cache->dir)->theUsers(['a/z']), 'a made anew, nothing in it stale — read back too');
    }

    public function testWithTheIndexLostANameAFolderThatCannotBeSearchedHidesStaysStale(): void
    {
        if (0 === \posix_geteuid()) {
            $this->markTestSkipped('root searches any folder');
        }
        $this->cache->write('a/b', content: 'stale: a session\'s whose index was lost');
        $files = $this->transport->filesystem($this->cache->dir);
        \chmod($this->cache->path('a'), permissions: 0o600); // a/b there, unseen
        $refused = null;
        try {
            $files->dumpFile($this->cache->path('a/b'), 'new');
        } catch (IOExceptionInterface $error) {
            $refused = $error; // nothing made
        } finally {
            \chmod($this->cache->path('a'), permissions: 0o755);
        }

        $this->assertInstanceOf(\Throwable::class, $refused, 'written into a folder that cannot be searched');
        $this->assertSame([], new RemoteIndex($this->cache->dir)->theUsers(['a/b']), 'still the server\'s leftover');
    }

    public function testAMakeWithNothingStaleInItWritesNoIndexOfItsOwn(): void
    {
        $files = $this->transport->filesystem($this->cache->dir);
        \unlink($this->cache->path('.porta/remote-index.json'));
        $this->transport->hold = true; // nothing answered: nothing learnt to save

        $files->dumpFile($this->cache->path('new.md'), 'new');

        $this->assertFileDoesNotExist($this->cache->path('.porta/remote-index.json'), 'nothing stale went: nothing to save');
    }
}
