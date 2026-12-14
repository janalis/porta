<?php

declare(strict_types=1);

namespace Porta\Tests\Unit\Filesystem;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Porta\Filesystem\RefusedMoves;
use Porta\Filesystem\RemoteFile;
use Porta\Filesystem\RemoteStamp;
use Porta\Tests\Support\FakeRemoteTransport;
use Porta\Tests\Support\TempProject;
use Symfony\Component\Filesystem\Exception\IOException;
use Symfony\Component\Filesystem\Filesystem;

/** What is sent for a name here, once a move to it, or of a folder above it, was refused. */
final class RefusedMovesTest extends TestCase
{
    private const string FILE = '.porta/remote-refused-moves.json';

    private TempProject $server;
    private TempProject $cache;
    private FakeRemoteTransport $transport;
    private RefusedMoves $moves;
    private int $settled = 0;

    protected function setUp(): void
    {
        $this->server = new TempProject(['a' => 'ours', 't' => 'theirs', 'b' => 'b', 'src/x' => 'our x', 'src/y' => 'our y', 'lib/x' => 'their x', '0' => 'zero']);
        $this->transport = new FakeRemoteTransport($this->server->dir);
        $this->cache = new TempProject();
        $this->moves = new RefusedMoves($this->cache->dir, new Filesystem());
    }

    /** Kept for the next session, a folder not shown and a name of digits too; gone once nothing is left to tell. */
    public function testWhatItIsToldOutlivesTheSessionUntilNothingIsLeft(): void
    {
        $this->moves->refused('0', '1');
        $this->moves->refused('a', 't');
        $this->moves->made('t/in');
        $this->moves->listed('', ['lib'], []);
        $this->moves->refused('src', 'lib');
        $this->moves->refused('lib', 'b');
        $this->moves->named('lib');
        $this->assertFileDoesNotExist($this->cache->path(self::FILE), 'not by each change');
        $this->moves->save();
        $this->assertSame(['1', 't', 'b'], \array_values(\array_intersect(['1', 't', 'b'], $this->moves->kept())));

        $again = $this->again();
        $this->assertEqualsCanonicalizing($this->moves->kept(), $again->kept());
        $this->assertTrue($again->elsewhere('1'));
        $again->remove('lib', isDir: true)($this->transport, function (?string $why): void {
            $this->assertSame('lib is not here as the server has it: not removed', $why, 'not shown yet');
        });
        $this->assertFileExists($this->server->path('lib/x'));

        $again->landed('b/theirs');
        $this->assertTrue($again->elsewhere('b/x'));
        $this->assertNotContains('b/theirs', $again->kept(), 'in a folder kept here, but the server\'s by its own name');
        foreach (['0', '1', 'a', 't', 'b', 'src', 'lib', 't/in', 'b/theirs'] as $shown) {
            $again->landed($shown);
        }
        $again->save();
        $this->assertFileDoesNotExist($this->cache->path(self::FILE));
        $this->assertSame([], $this->again()->kept());
    }

    /** Read back, what is no path of the server's is left out, whatever the file holds. */
    #[DataProvider('filesOfOthers')]
    public function testWhatItCannotReadItLeavesOut(string $json): void
    {
        $this->cache->write(self::FILE, content: $json);

        $again = $this->again();
        $this->assertSame([], $again->kept());
        $this->assertFalse($again->elsewhere('t'));
        $again->remove('src', isDir: true)($this->transport, function (?string $why): void {
            $this->assertNull($why);
        });
    }

    /** @return iterable<string, array{string}> */
    public static function filesOfOthers(): iterable
    {
        yield 'not JSON' => ['{'];
        yield 'no maps' => ['{"there": "t", "unshown": 3}'];
        yield 'no names' => ['{"there": {"t": 3, "../t": "a", ".porta/x": null}, "unshown": [3, ["src"]]}'];
        yield 'no path of the server for it' => ['{"there": {"t": "../a"}}'];
    }

    /** Not written — a file where `.porta/` goes — it is by the next save, though nothing changed since; nor does one not removed throw. */
    public function testAFailedSaveIsTriedAgainByTheNext(): void
    {
        $this->cache->write('.porta', content: 'in the way');
        $this->moves->refused('a', 't');
        $this->moves->save();
        $this->assertFileDoesNotExist($this->cache->path(self::FILE));
        \unlink($this->cache->path('.porta'));
        $this->moves->save();
        $this->assertTrue($this->again()->elsewhere('t'));

        $stuck = new class extends Filesystem {
            public bool $stuck = true;

            #[\Override]
            public function remove(string|iterable $files): void
            {
                $this->stuck ? throw new IOException('busy') : parent::remove($files);
            }
        };
        $again = new RefusedMoves($this->cache->dir, $stuck);
        $again->open();
        $again->landed('t');
        $again->landed('a');
        $again->save();
        $this->assertFileExists($this->cache->path(self::FILE));
        $stuck->stuck = false;
        $again->save();
        $this->assertFileDoesNotExist($this->cache->path(self::FILE));
    }

    /** Nothing changed, nothing written: every listing saves. */
    public function testASaveOfWhatTheFileSaysWritesNothing(): void
    {
        $this->moves->refused('a', 't');
        $this->moves->save();
        $this->cache->write(self::FILE, content: 'untouched');
        $this->moves->save();
        $this->assertSame('untouched', \file_get_contents($this->cache->path(self::FILE)));
    }

    /** The next session's. */
    private function again(): RefusedMoves
    {
        $again = new RefusedMoves($this->cache->dir, new Filesystem());
        $again->open();

        return $again;
    }

    public function testMovedBackWhereItStillIsNothingIsSent(): void
    {
        $this->moves->refused('a', 't');

        $this->assertNull($this->move('t', 'a', seen: true));
        $this->assertSame(['list '], $this->transport->calls, 'asked whether it is there still');
        $this->assertSame(1, $this->settled, 'told: nothing is unsent of it');
        $this->assertSame('ours', $this->fetched('a'));
        $this->assertNull($this->move('a', 'free', seen: false));
        $this->assertSame(1, $this->settled, 'a move like any other');
    }

    public function testRefusedAgainElsewhereItIsStillWhereItWas(): void
    {
        $this->moves->refused('a', 't');
        $this->assertSame('b is on the server: not moved over', $this->move('t', 'b', seen: false));
        $this->moves->refused('t', 'b');

        $this->assertSame('ours', $this->fetched('b'));
        $this->assertSame('t is only here: save it to send it', $this->fetched('t'), 'theirs, not shown yet');
        $this->moves->landed('t');
        $this->assertSame('theirs', $this->fetched('t'), 'nothing of ours at the first name any more');
    }

    public function testSeenOrNotANameWhereOursIsNotIsNotMovedOver(): void
    {
        $this->moves->refused('a', 't');

        $this->assertSame('t is on the server: not moved over', $this->move('b', 't', seen: true));
        $this->moves->landed('t');
        $this->assertNull($this->move('b', 't', seen: true), 'landed there since: ours, replaced');
        $this->assertSame('b', \file_get_contents($this->server->path('t')));
    }

    /** Back with a listing and the user's again — moved or saved — it is not taken from there by what the refused move left here. */
    public function testWhatTheUserDidWithTheNameItStillHadIsNotUndone(): void
    {
        $ways = [
            'moved' => fn (): ?string => $this->move('a', 'z', seen: false),
            'saved' => fn () => $this->moves->sent('a'),
        ];
        foreach ($ways as $how => $way) {
            $this->setUp();
            $this->moves->refused('a', 't');
            $this->moves->landed('a'); // back with a listing
            $way();
            $this->transport->calls = [];

            $this->assertSame('t is only here: save it to send it', $this->move('t', 'u', seen: false), $how);
            $this->assertSame('t is only here: save it to send it', $this->fetched('t'), $how);
            $this->moves->refused('t', 'u');
            $this->assertSame('u is only here: save it to send it', $this->fetched('u'), $how);
            $this->assertSame([], $this->transport->calls, $how);
        }
    }

    /** Back with a listing, it is all the server has of what is kept here under the new name: not removed nor moved over, till that is saved. */
    public function testWhatIsKeptHereUnderAnotherNameIsNotRemoved(): void
    {
        $this->moves->refused('a', 't');
        $this->moves->landed('a');
        $this->notRemoved('a');
        $this->assertSame('a is on the server: not moved over', $this->move('b', 'a', seen: true));
        $this->assertFileExists($this->server->path('a'));
        $this->moves->sent('t');
        $this->removed('a');
        $this->assertFileDoesNotExist($this->server->path('a'));

        $this->moves->refused('src', 'lib');
        $this->moves->listed('src', ['x', 'y'], []);
        $this->notRemoved('src/y');
        $this->assertSame('our y', $this->fetched('lib/y'), 'in a folder');
        $this->moves->sent('lib/y');
        $this->removed('src/y');
        $this->assertFileDoesNotExist($this->server->path('src/y'));
    }

    /** A listing tells of the names it lacks that nothing is there — not of what is elsewhere, nor of one it has and could not land. */
    public function testAListingTellsOnlyOfTheNamesThatAreNotOurs(): void
    {
        $this->moves->refused('a', 't');
        $this->moves->listed('', ['a', 'b', 'src', 'lib'], []);
        $this->assertSame('ours', $this->fetched('t'), 'lacked: elsewhere still');

        $this->removed('t');
        $this->moves->listed('', ['a', 't'], []);
        $this->assertTrue($this->moves->elsewhere('t'), 'there, not landed here');
        $this->moves->listed('', ['a'], []);
        $this->assertFalse($this->moves->elsewhere('t'), 'nothing there');

        $this->moves->refused('src', 'lib');
        $this->moves->sent('src/x');
        $this->moves->listed('lib', [], []);
        $this->assertSame('lib/x is only here: save it to send it', $this->fetched('lib/x'), 'theirs lacks it, as ours does');
    }

    /** One it could not write here was not shown: the folder is not, till a listing lands whole. */
    public function testAFolderNotAllWrittenHereIsNotRemoved(): void
    {
        $this->moves->refused('a', 'lib');
        $this->removed('lib');
        $this->moves->named('lib');
        $this->moves->listed('lib', ['x'], ['lib/x']);
        $this->notRemoved('lib');

        $this->moves->listed('lib', ['x'], []);
        $this->removed('lib');
        $this->assertDirectoryDoesNotExist($this->server->path('lib'));
    }

    /** A folder made again at a name that was taken is not removed, nor that left unsaid. */
    public function testAFolderMadeWhereTheirsMayBeIsNotRemovedUnsaid(): void
    {
        $this->moves->refused('a', 'lib');
        $this->removed('lib');
        $this->moves->made('lib');
        $this->notRemoved('lib');
        $this->moves->made('fresh');
        $this->assertFalse($this->moves->isTaken('fresh', null));
    }

    /** Where theirs is known to be, one there says nothing of a move tried again. */
    public function testTriedAgainOntoTheirsItIsNotTakenForMade(): void
    {
        $this->moves->refused('a', 't');
        $move = $this->moves->move('b', 't', true, null, new RemoteStamp(1, 1), static fn (): null => null);
        $said = [];
        $told = static function (?string $why) use (&$said): void {
            $said[] = $why;
        };
        $move($this->transport, $told);
        \unlink($this->server->path('b'));
        $move($this->transport, $told);

        $this->assertNotContains(null, $said);
        $this->assertCount(2, $said);
    }

    /** Refused in its turn and moved on, a folder not shown is not shown there either. */
    public function testAFolderNotShownIsNotShownWhereItIsMoved(): void
    {
        $this->moves->refused('src', 'lib');
        $this->moves->named('src');
        $this->moves->refused('src', 'x');
        $this->assertNull($this->move('x', 'free', seen: false));

        $this->notRemoved('free');
    }

    /** Its removal refused, a folder not shown is not shown once named again. */
    public function testAFolderNotShownAndNotRemovedIsNotShownStill(): void
    {
        $this->moves->refused('a', 'lib');
        $this->removed('lib');
        $this->moves->named('lib');
        $this->moves->notRemoved('lib');
        $this->moves->named('lib');
        $this->notRemoved('lib');
    }

    /** What lands at the name of a folder not shown, gone from here, is the user's: theirs is no more there. */
    public function testAFileSentWhereAFolderWasNotShownIsTheUsers(): void
    {
        $this->moves->refused('src', 'lib');
        $this->moves->named('src');
        $this->moves->notRemoved('src');
        $this->moves->sent('src');
        $this->assertFalse($this->moves->isTaken('src', null), 'not removed');

        $this->setUp();
        $this->moves->refused('src', 'lib');
        $this->moves->named('src');
        $this->moves->refused('src', 'x');
        $this->removed('x');
        $this->moves->sent('x');
        $this->assertFalse($this->moves->isTaken('x', null), 'gone');
    }

    /** Marked by what it lacks and what failed only where a refused move left something to be shown. */
    public function testAListingMarksNothingElse(): void
    {
        $this->moves->refused('a', 'lib');
        $this->moves->listed('src', ['x', 'y'], ['src/x']);
        $this->assertFalse($this->moves->isTaken('src', null), 'never refused: as any folder');

        $this->removed('lib');
        $this->moves->named('lib');
        $this->moves->named('lib/sub');
        $this->moves->listed('lib', ['x'], []);
        $this->assertFalse($this->moves->isTaken('lib', null), 'the folder in it went');
    }

    /** Moved on with what it holds, a folder not shown leaves its name free. */
    public function testAFolderMadeWhereOneNotShownWentFromIsTheUsers(): void
    {
        $this->moves->refused('src', 'lib');
        $this->moves->named('src');
        $this->assertNull($this->move('lib', 'free', seen: false));
        $this->moves->made('src');

        $this->assertFalse($this->moves->isTaken('src', null));
    }

    /** Listed at the name it was refused at, what is shown is theirs: the folder here is elsewhere still. */
    public function testAFolderElsewhereListedIsElsewhereStill(): void
    {
        $this->moves->refused('src', 'lib');
        $this->moves->named('src');
        $this->moves->refused('src', 'x');
        $this->moves->listed('x', [], []);
        $this->removed('x');
        $this->assertDirectoryExists($this->server->path('src'));
        $this->assertTrue($this->moves->elsewhere('x'));
    }

    /** A name lacked says nothing of what is in the folder here of that name, elsewhere there. */
    public function testAFolderElsewhereLackedKeepsWhatIsToldInIt(): void
    {
        $this->moves->refused('src', 'new');
        $this->moves->named('src');
        $this->moves->refused('src', 'free');
        $this->moves->sent('src/x');
        $this->moves->listed('', ['a', 'b', 'src'], []);

        $this->assertSame('free/x is only here: save it to send it', $this->fetched('free/x'));
        $this->assertNull($this->move('free/y', 'y', seen: false));
        $this->moves->listed('src', ['x'], []);
        $this->assertTrue($this->moves->isTaken('free', null), 'not shown still');
    }

    /** Over a folder, one there tells nothing: a move that was not made is not taken for made. */
    public function testAFolderTriedAgainOverAFolderIsNotTakenForMade(): void
    {
        $this->transport->fail = ['src lib' => 'Broken pipe'];
        $move = $this->moves->move('src', 'lib', true, null, null, static fn (): null => null);
        $said = [];
        $told = static function (?string $why) use (&$said): void {
            $said[] = $why;
        };
        $move($this->transport, $told);
        \rename($this->server->path('src'), $this->server->path('gone'));
        $move($this->transport, $told);

        $this->assertSame(['Broken pipe', 'src: no such file'], $said);
    }

    /** Onto a free name, a folder there when tried again is the one moved. */
    public function testAFolderTriedAgainOntoAFreeNameIsMade(): void
    {
        $this->transport->fail = ['src free' => 'Broken pipe'];
        $move = $this->moves->move('src', 'free', false, null, null, static fn (): null => null);
        $said = [];
        $told = static function (?string $why) use (&$said): void {
            $said[] = $why;
        };
        $move($this->transport, $told);
        \rename($this->server->path('src'), $this->server->path('free'));
        $move($this->transport, $told);

        $this->assertSame(['Broken pipe', null], $said);
    }

    /** Its name here lacked there, a folder elsewhere and not shown is not shown when it is moved on. */
    public function testAFolderElsewhereLackedIsNotShownStill(): void
    {
        $this->moves->refused('src', 'lib');
        $this->moves->named('src');
        $this->moves->refused('src', 'x');
        $this->moves->listed('', ['a', 'src'], []);
        $this->assertNull($this->move('x', 'free', seen: false));

        $this->notRemoved('free');
    }

    /** One of theirs in a folder elsewhere, under its own name: not all written here, it is not shown. */
    public function testAFolderOfTheirsNotAllWrittenHereIsNotShown(): void
    {
        $this->moves->refused('src', 'lib');
        $this->moves->named('lib/sub');
        $this->moves->listed('lib/sub', ['p', 'q'], ['lib/sub/p']);
        $this->notRemoved('lib/sub');

        $this->moves->listed('lib/sub', ['p', 'q'], []);
        $this->assertFalse($this->moves->isTaken('lib/sub', null), 'all shown');
    }

    /** Made again once its removal was refused, the old folder is what it was: a make says yes to one there, and it holds what is kept here under the new name. */
    public function testTheOldFolderMadeAgainHoldsWhatIsKeptHereStill(): void
    {
        $this->moves->refused('src', 'lib');
        $this->moves->listed('src', ['x', 'y'], []);
        $this->notRemoved('src');
        $this->moves->notRemoved('src');
        $this->moves->made('src');

        $this->assertSame('our x', $this->fetched('lib/x'));
        $this->notRemoved('src');
    }

    /** A folder not shown made a file there, landed: shown. */
    public function testAFileLandedWhereAFolderWasNotShownIsShown(): void
    {
        $this->moves->refused('a', 'lib');
        $this->removed('lib');
        $this->moves->named('lib');
        $this->moves->landed('lib');

        $this->assertFalse($this->moves->isTaken('lib', null));
    }

    /** A login refused is not asked about: each ask is one more refused. */
    public function testALoginRefusedIsNotAskedAbout(): void
    {
        $this->transport->fail = ['a free' => FakeRemoteTransport::LOGIN_DENIED];

        $this->assertSame(FakeRemoteTransport::LOGIN_DENIED, $this->move('a', 'free', seen: false));
        $this->assertSame(['rename a free'], $this->transport->calls);
    }

    /** Shown again, what a refused move left in a folder is all the server has of it. */
    public function testAFolderWithWhatIsKeptHereUnderAnotherNameIsNotRemoved(): void
    {
        $this->moves->refused('src/x', 't');
        $this->moves->landed('src/x');

        $this->notRemoved('src');
    }

    /** The name it was left at is another one's here by now: that one is where it was. */
    public function testMovedOnItLeavesWhatTookItsOldNameHereAlone(): void
    {
        $this->moves->refused('a', 't');
        $this->moves->refused('b', 'a');
        $this->assertNull($this->move('t', 'free', seen: false));

        $this->assertSame('b', $this->fetched('a'));
    }

    public function testAFolderRefusedTakesWhatIsInItAndWhatLandedInItSinceIsThere(): void
    {
        $this->moves->refused('src', 'lib');
        $this->assertSame('our y', $this->fetched('lib/y'));
        $this->assertSame(['our x', 'libs/x: no such file'], [$this->fetched('lib/x'), $this->fetched('libs/x')]);

        $this->moves->landed('lib/x');
        $this->assertSame(['their x', 'our y'], [$this->fetched('lib/x'), $this->fetched('lib/y')], 'a listing landed theirs');
        $this->assertNull($this->move('b', 'lib/n', seen: false));
        $this->assertSame('b', $this->fetched('lib/n'), 'made there, in their folder');
        $this->removed('lib/n');
        $this->assertFileDoesNotExist($this->server->path('lib/n'));
    }

    /** The folder it still is in, or the one it was moved to here, moved: followed. */
    public function testAFolderMovedOnEitherSideIsFollowed(): void
    {
        $this->moves->refused('src/x', 'lib/x');
        $this->assertNull($this->move('src', 'old', seen: false));
        $this->assertNull($this->move('lib', 'new', seen: false));

        $this->assertSame('our x', $this->fetched('new/x'));
        $this->removed('new/x');
        $this->assertSame('their x', \file_get_contents($this->server->path('new/x')));
        $this->moves->landed('new/x');
        $this->assertSame('their x', $this->fetched('new/x'), 'shown since');
    }

    public function testAFolderRefusedWhereOneWasMovedOverSaysNothingOfWhatThatHeld(): void
    {
        $this->moves->refused('a', 'lib/y');
        $this->moves->refused('src', 'lib');

        $this->assertSame('our y', $this->fetched('lib/y'));
    }

    public function testAFolderAFileWasMovedBackFromIsNotMovedOnWithIt(): void
    {
        $this->moves->refused('src', 'lib');
        $this->assertNull($this->move('lib/y', 'src/y', seen: false));

        $this->assertSame('lib is not on the server as it is here: move what is in it', $this->move('lib', 'free', seen: false));
        $this->assertSame(['list src'], $this->transport->calls, 'only asked, for the one moved back');
        $this->assertNull($this->move('lib/x', 'x', seen: false), 'what is in it is');
        $this->assertSame('our x', \file_get_contents($this->server->path('x')));
    }

    public function testANameInARefusedFolderIsNotMovedOver(): void
    {
        $this->moves->refused('src', 'lib');

        $this->assertSame('lib/x is on the server: not moved over', $this->move('b', 'lib/x', seen: true));
    }

    /** Removed, a refused folder leaves nothing known of what had landed in it. */
    public function testARefusedFolderRemovedTakesWhatIsKnownInItAlong(): void
    {
        $this->moves->refused('src', 'lib');
        $this->moves->landed('lib/x');
        $this->removed('lib');

        $this->assertSame('lib/x is only here: save it to send it', $this->fetched('lib/x'));
        $this->assertSame('their x', \file_get_contents($this->server->path('lib/x')));
    }

    /** A move that was made leaves nothing at its old name: the folder that was in goes as any does. */
    public function testAMoveMadeDoesNotKeepItsFolder(): void
    {
        $this->assertNull($this->move('src/x', 'free', seen: false));
        $this->removed('src');

        $this->assertDirectoryDoesNotExist($this->server->path('src'));
    }

    public function testAFileNamedZeroIsFollowed(): void
    {
        $this->moves->refused('a', '0');

        $this->assertSame('ours', $this->fetched('0'));
        $this->removed('0');
        $this->assertFileExists($this->server->path('0'));
    }

    private function move(string $source, string $target, bool $seen): ?string
    {
        $answer = 'unanswered';
        $this->moves->move($source, $target, $seen, null, null, function (): void {
            ++$this->settled;
        })($this->transport, static function (?string $why) use (&$answer): void {
            $answer = $why;
        });

        return $answer;
    }

    private function notRemoved(string $relative): void
    {
        $why = null;
        $this->moves->remove($relative, isDir: false)($this->transport, static function (?string $said) use (&$why): void {
            $why = $said;
        });
        $this->assertSame($relative.' is not here as the server has it: not removed', $why);
    }

    private function removed(string $relative): void
    {
        $answer = 'unanswered';
        $this->moves->remove($relative, isDir: false)($this->transport, static function (?string $why) use (&$answer): void {
            $answer = $why;
        });
        $this->assertNull($answer);
    }

    private function fetched(string $relative): string
    {
        $answer = 'unanswered';
        $this->moves->fetch($this->transport, $relative, static function (RemoteFile|string $file) use (&$answer): void {
            $answer = $file instanceof RemoteFile ? $file->bytes : $file;
        });

        return $answer;
    }
}
