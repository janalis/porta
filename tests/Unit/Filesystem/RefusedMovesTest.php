<?php

declare(strict_types=1);

namespace Porta\Tests\Unit\Filesystem;

use PHPUnit\Framework\TestCase;
use Porta\Filesystem\RefusedMoves;
use Porta\Filesystem\RemoteFile;
use Porta\Tests\Support\FakeRemoteTransport;
use Porta\Tests\Support\TempProject;

/** What is sent for a name here, once a move to it, or of a folder above it, was refused. */
final class RefusedMovesTest extends TestCase
{
    private TempProject $server;
    private FakeRemoteTransport $transport;
    private RefusedMoves $moves;
    private int $settled = 0;

    protected function setUp(): void
    {
        $this->server = new TempProject(['a' => 'ours', 't' => 'theirs', 'b' => 'b', 'src/x' => 'our x', 'src/y' => 'our y', 'lib/x' => 'their x', '0' => 'zero']);
        $this->transport = new FakeRemoteTransport($this->server->dir);
        $this->moves = new RefusedMoves();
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
        $this->moves->listed('src', ['x', 'y']);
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
        $this->moves->listed('', ['a', 'b', 'src', 'lib']);
        $this->assertSame('ours', $this->fetched('t'), 'lacked: elsewhere still');

        $this->removed('t');
        $this->moves->listed('', ['a', 't']);
        $this->assertTrue($this->moves->elsewhere('t'), 'there, not landed here');
        $this->moves->listed('', ['a']);
        $this->assertFalse($this->moves->elsewhere('t'), 'nothing there');

        $this->moves->refused('src', 'lib');
        $this->moves->sent('src/x');
        $this->moves->listed('lib', []);
        $this->assertSame('lib/x is only here: save it to send it', $this->fetched('lib/x'), 'theirs lacks it, as ours does');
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
        $this->moves->move($source, $target, $seen, null, function (): void {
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
