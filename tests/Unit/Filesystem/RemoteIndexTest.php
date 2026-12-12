<?php

declare(strict_types=1);

namespace Porta\Tests\Unit\Filesystem;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Porta\Filesystem\RemoteIndex;
use Porta\Filesystem\RemoteStamp;
use Porta\Tests\Support\FailingDisk;
use Porta\Tests\Support\TempProject;

/** What the server said of each path, kept across sessions. */
final class RemoteIndexTest extends TestCase
{
    public function testItRemembersFilesAndDirectoriesAcrossSessions(): void
    {
        $dir = new TempProject();
        $index = new RemoteIndex($dir->dir);

        $index->directory('src');
        $index->file('src/A.php', new RemoteStamp(12, 34), fetched: true);
        $index->file('B.php', new RemoteStamp(5, 6), fetched: false);
        $this->assertNull(new RemoteIndex($dir->dir)->get('src'), 'nothing is written before a save');
        $index->save();

        $again = new RemoteIndex($dir->dir);
        $this->assertSame(['dir' => true, 'size' => 0, 'mtime' => 0, 'fetched' => false], $again->get('src'), 'a folder: its fetched, whether its listing landed');
        $this->assertEquals(new RemoteStamp(12, 34), $again->stamp('src/A.php'));
        $this->assertNull($again->stamp('B.php'), 'no content here: nothing it was fetched at');
        $this->assertNull($again->stamp('nope'));
        $this->assertEquals(new RemoteStamp(0, 0), $again->stamp('src'), 'a folder, listed or not, as an upload over it has always been checked');
        $this->assertTrue($again->isPlaceholder('B.php'));
        $this->assertFalse($again->isPlaceholder('src/A.php'));
        $this->assertFalse($again->isPlaceholder('src'));
        $this->assertFalse($again->isPlaceholder('nope'));
    }

    public function testWhatIsUnderANameEndsAtAKeyThatIsNoRelativePath(): void
    {
        $dir = new TempProject();
        $entry = ['dir' => false, 'size' => 1, 'mtime' => 1, 'fetched' => false];
        // A hand-edited or corrupted index: dirname('/x') is '/', and dirname('/') is '/' again.
        $dir->write('.porta/remote-index.json', content: \json_encode(['/x' => $entry, 'dst/a.md' => $entry, 'dst' => ['dir' => true] + $entry], \JSON_THROW_ON_ERROR));
        $index = new RemoteIndex($dir->dir);

        $this->assertSame(['dst/a.md' => false, 'dst' => true], $index->under(['dst']), 'and returns');
        $this->assertSame([], $index->under([]));
    }

    public function testTheNamesInAFolderAreItsOwnOnly(): void
    {
        $dir = new TempProject();
        $index = new RemoteIndex($dir->dir);
        $index->directory('src');
        $index->file('src/A.php', new RemoteStamp(1, 1), fetched: false);
        $index->file('src/sub/B.php', new RemoteStamp(1, 1), fetched: false);
        $index->directory('src/sub');
        $index->file('srcs/C.php', new RemoteStamp(1, 1), fetched: false);
        $index->file('123', new RemoteStamp(1, 1), fetched: false); // a key of digits: an int

        $this->assertSame(['src', '123'], $index->namesIn(''));
        $this->assertSame(['A.php', 'sub'], $index->namesIn('src'));
        $this->assertSame(['B.php'], $index->namesIn('src/sub'));
        $this->assertSame([], $index->namesIn('nope'));
    }

    public function testItIsNeverSavedThroughALinkedPortaFolder(): void
    {
        $dir = new TempProject();
        $outside = new TempProject();
        \symlink($outside->dir, $dir->path('.porta')); // a clone's: aims Porta's own writes anywhere
        $index = new RemoteIndex($dir->dir);
        $index->directory('src');

        $index->save();

        $this->assertFileDoesNotExist($outside->path('remote-index.json'));
    }

    public function testMovingAndForgettingTakeEverythingUnder(): void
    {
        $dir = new TempProject();
        $index = new RemoteIndex($dir->dir);
        $index->directory('src');
        $index->file('src/A.php', new RemoteStamp(1, 1), fetched: true);
        $index->file('srcx.php', new RemoteStamp(1, 1), fetched: true);

        $index->move('src', to: 'lib');
        $index->save();
        $this->assertNotNull(new RemoteIndex($dir->dir)->get('lib/A.php'), 'a move is saved');

        $this->assertNull($index->get('src/A.php'));
        $this->assertNotNull($index->get('lib/A.php'));
        $this->assertNotNull($index->get('lib'));
        $this->assertNotNull($index->get('srcx.php'), 'a sibling sharing the prefix is not under it');

        $index->forget('lib');
        $index->save();

        $this->assertNull($index->get('lib'));
        $this->assertNull($index->get('lib/A.php'));
        $this->assertNotNull($index->get('srcx.php'));
        $this->assertNull(new RemoteIndex($dir->dir)->get('lib/A.php'), 'and it is saved');
    }

    public function testAMalformedFileReadsAsWhatCanBeRead(): void
    {
        $dir = new TempProject(['.porta/remote-index.json' => '{"b": 3, "0": {"dir": true}, "a": {"dir": false, "size": "7", "fetched": true}}']);

        $index = new RemoteIndex($dir->dir);

        $this->assertSame(['dir' => false, 'size' => 0, 'mtime' => 0, 'fetched' => true], $index->get('a'));
        $this->assertNull($index->get('b'));
        $this->assertSame(['dir' => true, 'size' => 0, 'mtime' => 0, 'fetched' => false], $index->get('0'), 'a path of digits is a path: JSON hands it back as an int key');
        $none = new TempProject();
        $this->assertNull(new RemoteIndex($none->dir)->get('a'), 'none kept: nothing known');
    }

    /** A top-level folder named by digits — `2024/` in a site's uploads — moves and is forgotten like any other. */
    public function testAPathOfDigitsMovesAndIsForgotten(): void
    {
        $dir = new TempProject();
        $index = new RemoteIndex($dir->dir);
        $index->directory('2024');
        $index->file('a.txt', new RemoteStamp(1, 1), fetched: true);

        $index->move('a.txt', to: 'b.txt');
        $index->move('2024', to: '2025');
        $this->assertNull($index->get('a.txt'));
        $this->assertNotNull($index->get('b.txt'));
        $this->assertNotNull($index->get('2025'));
        $index->forget('2025');
        $this->assertNull($index->get('2025'));
    }

    /** A write before any read keeps what the file already held. */
    public function testRecordingFirstStillKeepsWhatWasSaved(): void
    {
        $dir = new TempProject();
        $first = new RemoteIndex($dir->dir);
        $first->directory('kept');
        $first->save();

        $second = new RemoteIndex($dir->dir);
        $second->directory('added');
        $second->save();

        $this->assertNotNull(new RemoteIndex($dir->dir)->get('kept'));
    }

    public function testMovedRerootsOnlyWhatIsUnder(): void
    {
        $this->assertSame('lib', RemoteIndex::moved('src', from: 'src', to: 'lib'));
        $this->assertSame('lib/a/b', RemoteIndex::moved('src/a/b', from: 'src', to: 'lib'));
        $this->assertNull(RemoteIndex::moved('srcx', from: 'src', to: 'lib'));
        $this->assertNull(RemoteIndex::moved('other', from: 'src', to: 'lib'));
    }

    public function testALostIndexMarksWhatStoodHereUntilItLearntIt(): void
    {
        $dir = new TempProject(['old' => 'stale', 'src/A.php' => 'stale', '.porta/settings.json' => '{}']);
        \symlink($dir->path('src'), $dir->path('lnk')); // the user's: never stale, never looked into
        $index = new RemoteIndex($dir->dir);
        $index->directory('src'); // learnt
        $index->save();

        $this->assertSame(['old', 'src/A.php'], \json_decode((string) \file_get_contents($dir->path('.porta/remote-index-lost.json')), associative: true), 'Porta\'s own is never stale');
        $again = new RemoteIndex($dir->dir);
        $this->assertSame(['new'], $again->theUsers(['old', 'src/A.php', 'new']), 'kept across sessions; one made since is the user\'s');
        $again->file('a', new RemoteStamp(1, 2), fetched: true);
        $again->move('a', 'lnk'); // learnt as it was moved over
        $again->forget('lnk');
        $this->assertSame(['lnk'], $again->theUsers(['lnk']), 'gone here and there since: one made there later is the user\'s');
        $again->file('old', new RemoteStamp(1, 2), fetched: true);
        $again->file('src/A.php', new RemoteStamp(1, 2), fetched: true);
        $again->forget('src/A.php'); // gone here and there: a name made there later is the user's
        $again->save();
        $this->assertFileDoesNotExist($dir->path('.porta/remote-index-lost.json'), 'all learnt: nothing stale left');
        $this->assertSame(['src/A.php'], new RemoteIndex($dir->dir)->theUsers(['src/A.php']));
    }

    public function testAMarkThatCannotGoIsLeftQuietly(): void
    {
        if (0 === \posix_geteuid()) {
            $this->markTestSkipped('root removes what a mode forbids');
        }
        $dir = new TempProject(['old' => 'stale']);
        $index = new RemoteIndex($dir->dir);
        $index->directory('src');
        $index->save();
        \unlink($dir->path('.porta/remote-index-lost.json'));
        \mkdir($dir->path('.porta/remote-index-lost.json/x'), recursive: true);
        \chmod($dir->path('.porta/remote-index-lost.json'), permissions: 0o500); // its own cannot be removed

        try {
            $index->file('old', new RemoteStamp(1, 2), fetched: true);
            $index->save();
        } finally {
            \chmod($dir->path('.porta/remote-index-lost.json'), permissions: 0o700);
        }

        $this->assertNotNull(new RemoteIndex($dir->dir)->get('old'), 'the index saved all the same');
        $index->save();
        $this->assertFileDoesNotExist($dir->path('.porta/remote-index-lost.json'), 'tried again at the next save');
    }

    public function testAMarkFoundThatCannotGoLeavesTheIndexSavedAllTheSame(): void
    {
        if (0 === \posix_geteuid()) {
            $this->markTestSkipped('root removes what a mode forbids');
        }
        $dir = new TempProject(['.porta/remote-index.json' => '{"src": {"dir": true, "size": 0, "mtime": 0, "fetched": false}}', '.porta/remote-index-lost.json/x' => '']);
        \chmod($dir->path('.porta/remote-index-lost.json'), permissions: 0o500);
        $index = new RemoteIndex($dir->dir);
        $index->directory('lib');

        try {
            $index->save();
        } finally {
            \chmod($dir->path('.porta/remote-index-lost.json'), permissions: 0o700);
        }

        $this->assertNotNull(new RemoteIndex($dir->dir)->get('lib'));
    }

    public function testALostIndexNotMarkedSoIsNotSavedEither(): void
    {
        $dir = new TempProject(['old' => 'stale: what a lost index left']);
        \mkdir($dir->path('.porta/remote-index-lost.json'), recursive: true); // its mark cannot be written
        $index = new RemoteIndex($dir->dir);
        $index->directory('src');

        $index->save();
        $index->save(); // its mark failed: tried again, not taken as said

        $this->assertFileDoesNotExist($dir->path('.porta/remote-index.json'), 'read back unmarked, it would vouch as intact');
    }

    public function testAStaleNameOfDigitsIsMarkedAsAName(): void
    {
        $dir = new TempProject(['2024/x' => 'stale']);
        $index = new RemoteIndex($dir->dir);
        $index->directory('src');
        $index->save();

        $this->assertSame([], new RemoteIndex($dir->dir)->theUsers(['2024', '2024/x']));
        $this->assertSame(['2024', '2024/x'], \json_decode((string) \file_get_contents($dir->path('.porta/remote-index-lost.json')), associative: true));
    }

    public function testAMarkThatShrinksIsWrittenOnlyOnceTheIndexIs(): void
    {
        $dir = new TempProject(['old' => 'stale']);
        $index = new RemoteIndex($dir->dir);
        $index->directory('src');
        $index->save();
        \unlink($dir->path('.porta/remote-index.json'));
        \mkdir($dir->path('.porta/remote-index.json')); // the index cannot be written now

        $index->file('old', new RemoteStamp(1, 2), fetched: true); // learnt
        $index->save();

        $this->assertSame(['old'], \json_decode((string) \file_get_contents($dir->path('.porta/remote-index-lost.json')), associative: true), 'read back, the index does not know it: stale still');
    }

    public function testWhatIsStaleGoesWhereItIsMovedAndIsForgottenWithIt(): void
    {
        $dir = new TempProject(['d/x' => 'stale', 'old' => 'stale', 'gone' => 'stale', 'e/y' => 'stale']);
        $index = new RemoteIndex($dir->dir);

        $index->move('d', 'e'); // over e: what stood there went
        $index->forget('old');
        $index->forgetEach(['gone']);

        $this->assertSame(['d/x', 'old', 'gone', 'e/y'], $index->theUsers(['d/x', 'e/x', 'old', 'gone', 'e/y']));
    }

    public function testAListingOfItsFolderWithoutItEndsAStaleName(): void
    {
        $dir = new TempProject(['old' => 'stale', 'src/A.php' => 'stale', 'src/B.php' => 'stale']);
        $index = new RemoteIndex($dir->dir);

        $index->listedIn('', ['src']); // the server has no `old` any more
        $index->listedIn('src', ['B.php']);

        $this->assertSame(['old', 'src/A.php'], $index->theUsers(['old', 'src', 'src/A.php', 'src/B.php']));
    }

    public function testAMarkLeftFromALossBeforeGoesWithNothingHereStale(): void
    {
        $dir = new TempProject(['.porta/remote-index-lost.json' => '{"root": true}']);
        $index = new RemoteIndex($dir->dir);
        $index->directory('src');

        $index->save();

        $this->assertFileDoesNotExist($dir->path('.porta/remote-index-lost.json'));
    }

    public function testAMarkReadBackSaysNothingOfWhatTheIndexKnows(): void
    {
        $dir = new TempProject(['.porta/remote-index.json' => '{"old": {"dir": false, "size": 1, "mtime": 2, "fetched": true}}', '.porta/remote-index-lost.json' => '["old", "else"]']);
        $index = new RemoteIndex($dir->dir);

        $index->forget('old'); // gone here and there: one made there later is the user's

        $this->assertSame(['old'], $index->theUsers(['old', 'else']));
    }

    public function testAMarkReadBackOfNamesAllKnownGoes(): void
    {
        $dir = new TempProject(['.porta/remote-index.json' => '{"old": {"dir": false, "size": 1, "mtime": 2, "fetched": true}}', '.porta/remote-index-lost.json' => '["old"]']);
        $index = new RemoteIndex($dir->dir);
        $index->directory('src');

        $index->save();

        $this->assertFileDoesNotExist($dir->path('.porta/remote-index-lost.json'), 'all of it learnt: the loss is over');
    }

    public function testAListingBeforeTheIndexIsReadEndsAStaleNameAllTheSame(): void
    {
        $dir = new TempProject(['.porta/remote-index.json' => '{"src": {"dir": true, "size": 0, "mtime": 0, "fetched": false}}', '.porta/remote-index-lost.json' => '["old"]']);
        $index = new RemoteIndex($dir->dir);

        $index->listedIn('', ['src']); // first thing: the server has no `old`

        $this->assertSame(['old'], $index->theUsers(['old']));
    }

    public function testAnIndexUnreadableIsLostToo(): void
    {
        $dir = new TempProject(['old' => 'stale', '.porta/remote-index.json' => 'not json']);

        $this->assertSame([], new RemoteIndex($dir->dir)->theUsers(['old']));
    }

    public function testAStaleNameMovedIsMarkedWhereItWent(): void
    {
        $dir = new TempProject(['a' => 'stale', 'b' => 'stale']);
        $index = new RemoteIndex($dir->dir);
        $index->directory('src');
        $index->save();

        $index->move('a', 'c'); // as many stale as before
        $index->save();

        $this->assertSame([], new RemoteIndex($dir->dir)->theUsers(['b', 'c']));
    }

    public function testAMoveFirstThingMovesWhatTheMarkSays(): void
    {
        $dir = new TempProject(['.porta/remote-index.json' => '{"src": {"dir": true, "size": 0, "mtime": 0, "fetched": false}}', '.porta/remote-index-lost.json' => '["a"]']);
        $index = new RemoteIndex($dir->dir);

        $index->move('a', 'c');

        $this->assertSame(['a'], $index->theUsers(['a', 'c']));
    }

    public function testAFolderAListingNoLongerNamesTakesWhatIsUnderIt(): void
    {
        $dir = new TempProject(['d/x' => 'stale', 'd/y' => 'stale', 'e/z' => 'stale']);
        $index = new RemoteIndex($dir->dir);

        $index->listedIn('', ['e']);

        $this->assertSame(['d', 'd/x', 'd/y'], $index->theUsers(['d', 'd/x', 'd/y', 'e', 'e/z']));
    }

    public function testAMarkOfBeforeWithANumberForANameReadsItAsOne(): void
    {
        $dir = new TempProject(['.porta/remote-index.json' => '{"src": {"dir": true, "size": 0, "mtime": 0, "fetched": false}}', '.porta/remote-index-lost.json' => '[2024]']);

        $this->assertSame([], new RemoteIndex($dir->dir)->theUsers(['2024']));
    }

    public function testAStaleNameMovedIsMarkedBeforeTheIndexIsWritten(): void
    {
        $dir = new TempProject(['a' => 'stale', 'b' => 'stale']);
        $index = new RemoteIndex($dir->dir);
        $index->directory('src');
        $index->save();
        \unlink($dir->path('.porta/remote-index.json'));
        \mkdir($dir->path('.porta/remote-index.json')); // the index cannot be written now

        $index->move('a', 'c');
        $index->save();

        $marked = (array) \json_decode((string) \file_get_contents($dir->path('.porta/remote-index-lost.json')), associative: true, flags: \JSON_THROW_ON_ERROR);
        \sort($marked);
        $this->assertSame(['a', 'b', 'c'], $marked, 'all it said and the more: the index not written, its say kept');
    }

    public function testAllLearntOfALossWhoseOldMarkCannotGoSavesTheIndexAllTheSame(): void
    {
        if (0 === \posix_geteuid()) {
            $this->markTestSkipped('root removes what a mode forbids');
        }
        $dir = new TempProject(['old' => 'stale', '.porta/remote-index-lost.json/x' => '']);
        \chmod($dir->path('.porta/remote-index-lost.json'), permissions: 0o500);
        $index = new RemoteIndex($dir->dir);
        $index->file('old', new RemoteStamp(1, 2), fetched: true); // all of it learnt before the first save

        try {
            $index->save();
        } finally {
            \chmod($dir->path('.porta/remote-index-lost.json'), permissions: 0o700);
        }

        $this->assertFileExists($dir->path('.porta/remote-index.json'));
    }

    public function testANameLearntAsAnotherMovedIsKeptMarkedUntilTheIndexIsWritten(): void
    {
        $dir = new TempProject(['a' => 'stale', 'x' => 'stale']);
        $index = new RemoteIndex($dir->dir);
        $index->directory('src');
        $index->save();
        \unlink($dir->path('.porta/remote-index.json'));
        \mkdir($dir->path('.porta/remote-index.json')); // the index cannot be written now

        $index->file('x', new RemoteStamp(1, 2), fetched: true); // learnt
        $index->move('a', 'c'); // and grew
        $index->save();

        $marked = (array) \json_decode((string) \file_get_contents($dir->path('.porta/remote-index-lost.json')), associative: true, flags: \JSON_THROW_ON_ERROR);
        $this->assertContains('x', $marked, 'not in the index on disk: stale still');
    }

    public function testOneListingDroppingManyFoldersTakesWhatIsUnderEach(): void
    {
        $dir = new TempProject(['d/x' => 'stale', 'e/y/z' => 'stale', 'f/w' => 'stale']);
        $index = new RemoteIndex($dir->dir);

        $index->listedIn('', ['f']);

        $this->assertSame(['d', 'd/x', 'e', 'e/y', 'e/y/z'], $index->theUsers(['d', 'd/x', 'e', 'e/y', 'e/y/z', 'f', 'f/w']));
    }

    public function testALossIsMarkedAsTheIndexIsOpenedThoughNothingIsSaved(): void
    {
        $dir = new TempProject(['old' => 'stale']);

        new RemoteIndex($dir->dir)->open(); // a session that never saves
        \file_put_contents($dir->path('new'), data: 'mine'); // made between

        $this->assertSame(['new'], new RemoteIndex($dir->dir)->theUsers(['old', 'new']));
    }

    public function testAStaleNameForgottenIsUnmarkedThoughOthersAreLeft(): void
    {
        $dir = new TempProject(['a' => 'stale', 'b' => 'stale']);
        $index = new RemoteIndex($dir->dir);
        $index->directory('src');
        $index->save();

        $index->forget('a'); // gone here and there
        $index->save();

        $this->assertSame(['a'], new RemoteIndex($dir->dir)->theUsers(['a', 'b']));
    }

    public function testAnIndexOfNothingButMalformedEntriesIsLost(): void
    {
        $dir = new TempProject(['old' => 'stale', '.porta/remote-index.json' => '{"a": 1, "b": "x"}']);

        $this->assertSame([], new RemoteIndex($dir->dir)->theUsers(['old']));
    }

    public function testAFolderThatCannotBeReadIsPassedQuietly(): void
    {
        if (0 === \posix_geteuid()) {
            $this->markTestSkipped('root reads what a mode forbids');
        }
        $dir = new TempProject(['old' => 'stale', 'shut/x' => 'stale']);
        \chmod($dir->path('shut'), permissions: 0o000);

        $warned = [];
        \set_error_handler(static function (int $level, string $message) use (&$warned): bool {
            $warned[] = $message;

            return true;
        });
        try {
            $users = new RemoteIndex($dir->dir)->theUsers(['old', 'shut']);
        } finally {
            \restore_error_handler();
            \chmod($dir->path('shut'), permissions: 0o700);
        }

        $this->assertSame([], $users);
        $this->assertSame([], $warned, 'no warning on the way');
    }

    public function testWhatIsStaleUnderAFolderIsTheServersToTakeAway(): void
    {
        $dir = new TempProject(['a/f.php' => 'stale', 'b' => 'stale']);
        $index = new RemoteIndex($dir->dir);

        $this->assertSame(['a' => true, 'a/f.php' => false], $index->staleUnder(['a']));
    }

    /** @return iterable<string, array{\Closure(RemoteIndex): void}> */
    public static function drops(): iterable
    {
        yield 'removed alone' => [static fn (RemoteIndex $index) => $index->forgetEach(['a'])];
        yield 'moved away' => [static fn (RemoteIndex $index) => $index->move('a', 'c')];
        yield 'a listing without it' => [static fn (RemoteIndex $index) => $index->listedIn('', ['b', 'src'])];
    }

    /** @param \Closure(RemoteIndex): void $drop */
    #[DataProvider('drops')]
    public function testAStaleNameDroppedIsUnmarked(\Closure $drop): void
    {
        $dir = new TempProject(['a' => 'stale', 'b' => 'stale']);
        $index = new RemoteIndex($dir->dir);
        $index->directory('src');
        $index->save();

        $drop($index);
        $index->save();

        $this->assertSame(['a'], new RemoteIndex($dir->dir)->theUsers(['a', 'b']));
    }

    public function testALinkAMarkOfBeforeNamesIsNeverTheServersToTakeAway(): void
    {
        $outside = new TempProject(['mine.md' => 'mine']);
        $dir = new TempProject(['.porta/remote-index.json' => '[]', '.porta/remote-index-lost.json' => '["a", "a/f"]', 'a/keep' => '']);
        \symlink($outside->path('mine.md'), $dir->path('a/f')); // the user's since

        $this->assertSame(['a' => true], new RemoteIndex($dir->dir)->staleUnder(['a']));
    }

    public function testALossAnewMarksWhatStandsNotWhatAMarkOfBeforeSaid(): void
    {
        $dir = new TempProject(['a' => 'stale', '.porta/remote-index-lost.json' => '["x"]']); // the index gone again

        new RemoteIndex($dir->dir)->open();

        $this->assertSame(['x'], new RemoteIndex($dir->dir)->theUsers(['a', 'x']), 'x, made later, is the user\'s');
    }

    public function testAnIndexWrittenEmptyWhoseMarkIsUnreadableIsLostAnew(): void
    {
        $dir = new TempProject(['a' => 'stale', '.porta/remote-index.json' => '[]', '.porta/remote-index-lost.json' => '["a"']);

        $this->assertSame([], new RemoteIndex($dir->dir)->theUsers(['a']));
    }

    /** @return iterable<string, array{\Closure(RemoteIndex): void}> */
    public static function forgets(): iterable
    {
        yield 'forgotten' => [static fn (RemoteIndex $index) => $index->forget('a')];
        yield 'removed alone' => [static fn (RemoteIndex $index) => $index->forgetEach(['a'])];
        yield 'moved away' => [static fn (RemoteIndex $index) => $index->move('a', 'c')];
    }

    /** @param \Closure(RemoteIndex): void $forget */
    #[DataProvider('forgets')]
    public function testANameLearntThenGoneIsNotStaleAgain(\Closure $forget): void
    {
        $dir = new TempProject(['a' => 'stale', 'd/b' => 'stale']);
        $index = new RemoteIndex($dir->dir);
        $index->open();
        $index->file('a', new RemoteStamp(1, 2), fetched: true); // learnt
        $index->save();

        $forget($index);
        $index->save();

        $this->assertSame(['a'], new RemoteIndex($dir->dir)->theUsers(['a']), 'one made there later is the user\'s');
    }

    public function testALossAllOfItTheUsersStaysOverWithTheIndexStillEmpty(): void
    {
        $dir = new TempProject(['notes.md' => 'mine']);
        $index = new RemoteIndex($dir->dir);
        $index->open();

        $index->listedIn('', []); // the server has none of it
        $index->save();

        $this->assertSame(['notes.md'], new RemoteIndex($dir->dir)->theUsers(['notes.md']));
    }

    public function testAnIndexEmptiedLaterSaysSoBesideIt(): void
    {
        $dir = new TempProject(['a' => 'stale', 'notes.md' => 'mine']);
        $index = new RemoteIndex($dir->dir);
        $index->open();
        $index->file('a', new RemoteStamp(1, 2), fetched: true);
        $index->listedIn('', ['a']); // notes.md: the user's
        $index->save();

        $index->forget('a');
        $index->save();

        $this->assertSame(['notes.md'], new RemoteIndex($dir->dir)->theUsers(['notes.md']), 'read back, not lost anew');
    }

    public function testAnEmptyMarkGoesOnceTheIndexKnowsSomething(): void
    {
        $dir = new TempProject();
        $index = new RemoteIndex($dir->dir);
        $index->open();
        $index->save();
        $this->assertFileExists($dir->path('.porta/remote-index-lost.json'), 'the index empty: said beside it');

        $index->file('a', new RemoteStamp(1, 2), fetched: true);
        $index->save();

        $this->assertFileDoesNotExist($dir->path('.porta/remote-index-lost.json'));
    }

    public function testAMarkUnreadableBesideAnIndexGoes(): void
    {
        $dir = new TempProject(['.porta/remote-index.json' => '{"a": {"dir": false, "size": 1, "mtime": 2, "fetched": true}}', '.porta/remote-index-lost.json' => 'garbled']);
        $index = new RemoteIndex($dir->dir);
        $index->directory('src');

        $index->save();

        $this->assertFileDoesNotExist($dir->path('.porta/remote-index-lost.json'));
    }

    public function testAMarkOfALossBeforeIsTakenAwayByALossAnew(): void
    {
        $dir = new TempProject(['.porta/remote-index-lost.json' => '["x"]']); // the index gone, nothing here
        $index = new RemoteIndex($dir->dir);
        $index->open();
        $index->file('a', new RemoteStamp(1, 2), fetched: true);

        $index->save();

        $this->assertSame(['x'], new RemoteIndex($dir->dir)->theUsers(['x']), 'x, made later, is the user\'s');
    }

    public function testAnIndexForgottenWholeIsNeverWrittenEmptyPastItsMark(): void
    {
        $dir = new TempProject(['a' => 'stale', 'notes.md' => 'mine']);
        $disk = new FailingDisk();
        $index = new RemoteIndex($dir->dir, $disk);
        $index->open();
        $index->file('a', new RemoteStamp(1, 2), fetched: true);
        $index->listedIn('', ['a']); // notes.md: the user's
        $index->save();
        $disk->fail = ['remote-index-lost.json'];

        $index->forget('a');
        $index->save();

        $this->assertSame(['notes.md'], new RemoteIndex($dir->dir)->theUsers(['notes.md']), 'read back, not lost anew');
    }

    public function testAMarkOfALossBeforeIsMadeEmptyAsALossAnewOpens(): void
    {
        $dir = new TempProject(['.porta/remote-index-lost.json' => '["x"]']); // the index gone, nothing here
        new RemoteIndex($dir->dir)->open(); // a session that never saves

        \file_put_contents($dir->path('x'), data: 'mine');

        $this->assertSame(['x'], new RemoteIndex($dir->dir)->theUsers(['x']));
    }

    public function testAMarkUnsureIsWrittenBeforeTheIndexIs(): void
    {
        $dir = new TempProject(['a' => 'stale', 'b' => 'stale']);
        $disk = new FailingDisk();
        $disk->fail = ['remote-index-lost.json'];
        $index = new RemoteIndex($dir->dir, $disk);
        $index->open(); // its mark failed: nothing on disk says a is stale

        $index->file('b', new RemoteStamp(1, 2), fetched: true);
        $index->save(); // the mark failing still: the index not written past it

        $this->assertSame([], new RemoteIndex($dir->dir)->theUsers(['a']), 'a stale still');
    }

    public function testAMarkThatFailedIsWrittenAgainThoughNothingChanged(): void
    {
        $dir = new TempProject(['a' => 'stale', 'c' => 'stale']);
        $disk = new FailingDisk();
        $index = new RemoteIndex($dir->dir, $disk);
        $index->open();
        $disk->fail = ['remote-index-lost.json'];
        $index->file('c', new RemoteStamp(1, 2), fetched: true);
        $index->save(); // made exact: failed
        $disk->fail = [];

        $index->save();

        $this->assertSame(['a'], \json_decode((string) \file_get_contents($dir->path('.porta/remote-index-lost.json')), associative: true, flags: \JSON_THROW_ON_ERROR));
    }

    public function testANewProjectOpenedAndNeverSavedLeavesWhatIsMadeSinceTheUsers(): void
    {
        $dir = new TempProject();
        new RemoteIndex($dir->dir)->open();

        \file_put_contents($dir->path('x'), data: 'mine');

        $this->assertSame(['x'], new RemoteIndex($dir->dir)->theUsers(['x']));
    }
}
