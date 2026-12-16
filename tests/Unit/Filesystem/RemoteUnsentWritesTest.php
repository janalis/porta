<?php

declare(strict_types=1);

namespace Porta\Tests\Unit\Filesystem;

use PHPUnit\Framework\TestCase;
use Porta\Editor\BufferManager;
use Porta\Filesystem\ProjectLocation;
use Porta\Filesystem\RemoteFilesystem;
use Porta\Filesystem\RemoteSpec;
use Porta\Filesystem\RemoteTransport;
use Porta\Filesystem\RemoteTransportSource;
use Porta\I18n\Translator;
use Porta\Search\FileIndex;
use Porta\Tests\Support\FakeRemoteTransport;
use Porta\Tests\Support\StatusReads;
use Porta\Tests\Support\TempProject;
use Porta\Tests\Support\TestTui;
use Porta\Ui\Glyphs;
use Porta\Widget\StatusBarWidget;
use Porta\Workbench\Notifier;
use Symfony\Component\EventDispatcher\EventDispatcher;

/**
 * A save that had not reached the server when the project closed — the link
 * down, the server refusing — is sent by the next session, as a save of it
 * is: against what the server had, so a copy changed there since is a
 * conflict, said, and the user's bytes here are not written over by it.
 */
final class RemoteUnsentWritesTest extends TestCase
{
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

    /** Saved with the link down, or refused by the server: sent once the project is opened again. */
    public function testASaveNotSentIsSentNextSession(): void
    {
        foreach (['the link down' => 'Network is unreachable', 'refused' => 'Permission denied'] as $how => $why) {
            $this->setUp();
            $this->unsent(fn (RemoteFilesystem $files) => $files->dumpFile($this->cache->path('docs/a.md'), content: 'mine'), $why);
            $this->assertFileExists($this->cache->path('.porta/remote-unsent.jsonl'), $how);

            $files = $this->nextSession();

            $this->assertSame('mine', \file_get_contents($this->server->path('docs/a.md')), $how);
            $this->assertSame(0, $files->pending(), $how);
            $this->assertFileDoesNotExist($this->cache->path('.porta/remote-unsent.jsonl'), "{$how}: nothing left unsent");
        }
    }

    /** Changed there since: a conflict, said — theirs stays there, the user's here, unsent still. */
    public function testOneChangedOnTheServerSinceIsAConflict(): void
    {
        $this->unsent(fn (RemoteFilesystem $files) => $files->dumpFile($this->cache->path('docs/a.md'), content: 'mine'), 'Network is unreachable');
        $this->server->write('docs/a.md', content: 'theirs, longer');

        $files = $this->nextSession();

        $this->assertSame('theirs, longer', \file_get_contents($this->server->path('docs/a.md')));
        $this->assertSame('mine', \file_get_contents($this->cache->path('docs/a.md')), 'not written over by the newer copy there');
        $this->assertSame(1, $files->pending());
        $this->assertStringContainsString('docs/a.md', $this->flashText($this->status));
    }

    /** New here — moved before the project closed, too — it is sent against nothing: one someone made there since is not written over. */
    public function testANewFileIsSentAgainstNothing(): void
    {
        $this->unsent(function (RemoteFilesystem $files): void {
            $files->dumpFile($this->cache->path('docs/new.md'), content: 'mine');
            $files->rename($this->cache->path('docs/new.md'), $this->cache->path('docs/moved.md'));
        }, 'Network is unreachable');
        $this->server->write('docs/moved.md', content: 'theirs');

        $files = $this->nextSession();

        $this->assertSame('theirs', \file_get_contents($this->server->path('docs/moved.md')));
        $this->assertSame('mine', \file_get_contents($this->cache->path('docs/moved.md')));
        $this->assertFileDoesNotExist($this->server->path('docs/new.md'));
        $this->assertSame(1, $files->pending());
    }

    /** Removed here before the project closed: nothing to send. */
    public function testOneRemovedBeforeClosingIsNotSent(): void
    {
        $this->unsent(function (RemoteFilesystem $files): void {
            $files->dumpFile($this->cache->path('docs/new.md'), content: 'mine');
            $files->remove($this->cache->path('docs/new.md'));
        }, 'Network is unreachable');

        $this->nextSession();

        $this->assertNotContains('put docs/new.md', $this->transport->calls);
        $this->assertFileDoesNotExist($this->server->path('docs/new.md'));
        $this->assertFileDoesNotExist($this->cache->path('.porta/remote-unsent.jsonl'));
    }

    /** Sent in the session it was saved in: nothing kept for the next. */
    public function testASaveThatLandedLeavesNothingForTheNextSession(): void
    {
        $files = $this->files();
        $files->dumpFile($this->cache->path('docs/a.md'), content: 'mine');
        $files->poll();

        $this->assertSame('mine', \file_get_contents($this->server->path('docs/a.md')));
        $this->assertFileDoesNotExist($this->cache->path('.porta/remote-unsent.jsonl'));
    }

    /** Answered after it was saved — the server slow — it is no longer kept once it landed. */
    public function testASaveAnsweredLateLeavesNothingForTheNextSession(): void
    {
        $files = $this->files();
        $this->transport->hold = true;
        $files->dumpFile($this->cache->path('docs/a.md'), content: 'mine');
        $this->assertFileExists($this->cache->path('.porta/remote-unsent.jsonl'), 'on its way');
        $this->transport->hold = false;
        $this->transport->release();

        $this->assertSame('mine', \file_get_contents($this->server->path('docs/a.md')));
        $this->assertFileDoesNotExist($this->cache->path('.porta/remote-unsent.jsonl'), 'landed');
    }

    /**
     * Gone from here between sessions, or a link there now — or above it:
     * nothing of the user's to send — never an empty file, nor what a link
     * points at, out of the project maybe.
     */
    public function testOneGoneOrALinkSinceIsNotSent(): void
    {
        $elsewhere = new TempProject(['a.md' => 'not the project\'s']);
        foreach (['gone', 'a link', 'a link above'] as $what) {
            $this->setUp();
            $this->unsent(fn (RemoteFilesystem $files) => $files->dumpFile($this->cache->path('docs/a.md'), content: 'mine'), 'Network is unreachable');
            \unlink($this->cache->path('docs/a.md'));
            'a link' === $what ? \symlink($elsewhere->path('a.md'), $this->cache->path('docs/a.md')) : null;
            'a link above' === $what ? \rename($this->cache->path('docs'), $this->cache->path('docs-was')) : null;
            'a link above' === $what ? \symlink($elsewhere->dir, $this->cache->path('docs')) : null;

            $this->nextSession();

            $this->assertNotContains('put docs/a.md', $this->transport->calls, $what);
            $this->assertSame('a', \file_get_contents($this->server->path('docs/a.md')), $what);
            $this->assertFileDoesNotExist($this->cache->path('.porta/remote-unsent.jsonl'), "{$what}: not kept for the session after");
        }
    }

    /** New at the root under a name of digits: still new next session — sent against nothing, theirs made there since not written over. */
    public function testANewFileNamedByDigitsStaysNew(): void
    {
        $this->unsent(fn (RemoteFilesystem $files) => $files->dumpFile($this->cache->path('2024'), content: 'mine'), 'Network is unreachable');
        $this->server->write('2024', content: 'theirs');

        $files = $this->nextSession();

        $this->assertSame('theirs', \file_get_contents($this->server->path('2024')));
        $this->assertSame('mine', \file_get_contents($this->cache->path('2024')));
        $this->assertSame(1, $files->pending());
        $this->assertFileDoesNotExist($this->cache->path('0'));
    }

    /**
     * Saved again, or moved, before a plugin gave the server — a change then
     * waits for one: what is unsent is sent once it is there, behind the
     * move, by the name it has then.
     */
    public function testOneSavedOrMovedBeforeThereIsAServerIsSent(): void
    {
        foreach (['saved', 'moved'] as $how) {
            $this->setUp();
            $this->unsent(fn (RemoteFilesystem $files) => $files->dumpFile($this->cache->path('docs/a.md'), content: 'mine'), 'Network is unreachable');
            [$files, $plugin] = $this->beforeAnyPlugin();
            'saved' === $how
                ? $files->dumpFile($this->cache->path('docs/a.md'), content: 'mine again')
                : $files->rename($this->cache->path('docs/a.md'), $this->cache->path('docs/b.md'));
            $plugin->transport = $this->transport;
            for ($poll = 0; $poll < 4; ++$poll) {
                $files->poll();
            }

            if ('saved' === $how) {
                $this->assertSame('mine again', \file_get_contents($this->server->path('docs/a.md')), $how);
                $this->assertSame(0, $files->pending(), $how);

                continue;
            }
            // Moved there first, then sent over what it moved: no conflict, nothing left at the old name.
            $this->assertSame('mine', \file_get_contents($this->server->path('docs/b.md')), $how);
            $this->assertFileDoesNotExist($this->server->path('docs/a.md'), $how);
            $this->assertSame(0, $files->pending(), $how);
        }
    }

    /**
     * A move, a removal or a make in the moments before a plugin gives the
     * server waits for one, and is sent then: let go, the server kept what
     * the user moved or removed, and its next listing put it back here.
     */
    public function testAMoveARemovalOrAMakeBeforeThereIsAServerIsSent(): void
    {
        $this->files(); // the session before: what the root and docs/ hold is known
        [$files, $plugin] = $this->beforeAnyPlugin();

        $files->rename($this->cache->path('README.md'), $this->cache->path('READ.md'));
        $files->remove($this->cache->path('docs/a.md'));
        $files->mkdir($this->cache->path('new'));
        $files->poll();
        $this->assertFileExists($this->server->path('README.md'), 'waiting for a plugin, not let go');
        $this->assertStringContainsString(Glyphs::UPLOADING.'3', $files->statusCells()[0]->text, 'waiting for a plugin, not let go');

        $plugin->transport = $this->transport;
        for ($poll = 0; $poll < 4; ++$poll) {
            $files->poll();
        }

        $this->assertSame(0, $files->pending());
        $this->assertFileDoesNotExist($this->server->path('README.md'));
        $this->assertSame("# hi\n", \file_get_contents($this->server->path('READ.md')));
        $this->assertFileDoesNotExist($this->server->path('docs/a.md'));
        $this->assertDirectoryExists($this->server->path('new'));
        $this->assertFileDoesNotExist($this->cache->path('README.md'), 'not put back here by a listing');
        $this->assertFileDoesNotExist($this->cache->path('docs/a.md'), 'not put back here by a listing');
    }

    /** Unreadable here when the next session sends it: not sent as nothing over the server's — kept till it can be read. */
    public function testOneUnreadableIsNotSentAsNothing(): void
    {
        $this->unsent(fn (RemoteFilesystem $files) => $files->dumpFile($this->cache->path('docs/a.md'), content: 'mine'), 'Network is unreachable');
        \chmod($this->cache->path('docs/a.md'), permissions: 0o000);

        try {
            $this->nextSession();
        } finally {
            \chmod($this->cache->path('docs/a.md'), permissions: 0o644);
        }

        $this->assertSame('a', \file_get_contents($this->server->path('docs/a.md')), 'not emptied');
        $this->assertFileExists($this->cache->path('.porta/remote-unsent.jsonl'), 'still to send');
        $this->assertSame('mine', \file_get_contents($this->cache->path('docs/a.md')));
    }

    /**
     * The index lost between sessions — nothing to check it against: sent
     * only where the server holds nothing, never over what it has now.
     */
    public function testOneWithNoStampLeftIsNotSentOverTheServers(): void
    {
        $this->unsent(fn (RemoteFilesystem $files) => $files->dumpFile($this->cache->path('docs/a.md'), content: 'mine'), 'Network is unreachable');
        \unlink($this->cache->path('.porta/remote-index.json'));
        \file_put_contents($this->server->path('docs/a.md'), data: 'theirs, since');

        $this->nextSession();

        $this->assertSame('theirs, since', \file_get_contents($this->server->path('docs/a.md')));
        $this->assertSame('mine', \file_get_contents($this->cache->path('docs/a.md')), 'kept here');
    }

    /** A copy of a file never fetched, made before there is a server: the server's copy is made, not an empty one. */
    public function testACopyOfOneNeverFetchedBeforeThereIsAServerIsNotSentEmpty(): void
    {
        $this->files();
        [$files, $plugin] = $this->beforeAnyPlugin();
        $files->copy($this->cache->path('README.md'), $this->cache->path('COPY.md'));

        $plugin->transport = $this->transport;
        for ($poll = 0; $poll < 4; ++$poll) {
            $files->poll();
        }

        $this->assertSame("# hi\n", \file_get_contents($this->server->path('COPY.md')));
        $this->assertSame(0, $files->pending());
    }

    /**
     * Left unsent by a session that ended without closing — killed — a
     * copy's stub is still here, empty: not the user's bytes, not sent as an
     * empty file next time.
     */
    public function testACopyLeftUnsentIsNotSentEmptyNextSession(): void
    {
        $files = $this->files();
        $this->transport->down = 'Network is unreachable';
        $files->copy($this->cache->path('README.md'), $this->cache->path('COPY.md'));
        $this->assertFileExists($this->cache->path('COPY.md'), 'its stub, left by the kill');
        $this->transport->down = null;

        $this->nextSession();

        $this->assertFileDoesNotExist($this->server->path('COPY.md'));
    }

    /**
     * Nor when what is kept is written as another change is answered — the
     * copy behind it, on its way — or as the server is first reached, the
     * copy made before there was one.
     */
    public function testACopyOnItsWayWhenKilledIsNotSentEmptyNextSession(): void
    {
        $killed = [
            'another answered' => function (RemoteFilesystem $files): void {
                $files->dumpFile($this->cache->path('docs/a.md'), content: 'mine');
                $files->copy($this->cache->path('README.md'), $this->cache->path('COPY.md'));
                \array_shift($this->transport->held)(); // the save answered: the copy is sent, its answer on its way
            },
            'the server first reached' => function (): void {
                [$files, $plugin] = $this->beforeAnyPlugin();
                $files->copy($this->cache->path('README.md'), $this->cache->path('COPY.md'));
                $plugin->transport = $this->transport;
                $files->poll();
            },
        ];
        foreach ($killed as $when => $kill) {
            $this->setUp();
            $files = $this->files();
            $files->available($this->cache->path('docs/a.md'), static fn (): null => null);
            $this->transport->hold = true;
            $kill($files);
            $this->assertFileExists($this->cache->path('COPY.md'), "{$when}: its stub, left by the kill");
            $this->transport->hold = false;
            $this->transport->held = [];

            $this->nextSession();

            $this->assertFileDoesNotExist($this->server->path('COPY.md'), $when);
        }
    }

    /**
     * New, left unsent, then moved before there is a server: sent first —
     * the session before saved it first — then moved, not moved where the
     * server has nothing to move.
     */
    public function testANewOneLeftUnsentThenMovedIsSentFirst(): void
    {
        $this->unsent(fn (RemoteFilesystem $files) => $files->dumpFile($this->cache->path('x.md'), content: 'mine'), 'Network is unreachable');
        $this->status->flash('', seconds: 0.0); // what the session before said
        [$files, $plugin] = $this->beforeAnyPlugin();
        $files->rename($this->cache->path('x.md'), $this->cache->path('y.md'));

        $plugin->transport = $this->transport;
        for ($poll = 0; $poll < 4; ++$poll) {
            $files->poll();
        }

        $this->assertSame('mine', \file_get_contents($this->server->path('y.md')));
        $this->assertFileDoesNotExist($this->server->path('x.md'));
        $this->assertSame(0, $files->pending());
        $this->assertSame('', $this->flashText($this->status), 'nothing to say');
    }

    /**
     * Written over one never fetched — listed, no stamp to check it against:
     * not sent over what the server has now, unseen since; said, kept here,
     * and saved again it goes.
     */
    public function testOneNeverFetchedWrittenOverIsNotSentUnchecked(): void
    {
        $this->unsent(fn (RemoteFilesystem $files) => $files->dumpFile($this->cache->path('README.md'), content: 'mine'), 'Network is unreachable');
        \file_put_contents($this->server->path('README.md'), data: 'theirs, since');

        $files = $this->nextSession();

        $this->assertSame('theirs, since', \file_get_contents($this->server->path('README.md')));
        $this->assertSame('mine', \file_get_contents($this->cache->path('README.md')), 'kept here');
        $this->assertStringContainsString('README.md', $this->flashText($this->status), 'said');
        $files->dumpFile($this->cache->path('README.md'), content: 'mine');
        $files->poll();
        $this->assertSame('mine', \file_get_contents($this->server->path('README.md')), 'saved again: it goes');
    }

    /** Moved, removed or made with the link down, then the project closed: sent by the next session. */
    public function testAMoveARemovalOrAMakeLeftUnsentIsSentNextSession(): void
    {
        $this->unsent(function (RemoteFilesystem $files): void {
            $files->rename($this->cache->path('README.md'), $this->cache->path('READ.md'));
            $files->remove($this->cache->path('docs/a.md'));
            $files->mkdir($this->cache->path('new'));
        }, 'Network is unreachable');
        $this->assertFileExists($this->cache->path('.porta/remote-unsent-changes.jsonl'));

        $files = $this->nextSession();

        $this->assertFileDoesNotExist($this->server->path('README.md'));
        $this->assertSame("# hi\n", \file_get_contents($this->server->path('READ.md')));
        $this->assertFileDoesNotExist($this->server->path('docs/a.md'));
        $this->assertDirectoryExists($this->server->path('new'));
        $this->assertSame(0, $files->pending());
        $this->assertFileDoesNotExist($this->cache->path('.porta/remote-unsent-changes.jsonl'), 'nothing left on its way');
        $this->assertFileDoesNotExist($this->cache->path('README.md'), 'not put back here by a listing');
        $this->assertFileDoesNotExist($this->cache->path('docs/a.md'), 'not put back here by a listing');
    }

    /**
     * Saved then moved, or removed then written anew, with the link down:
     * the next session moves or removes first, then sends what was written,
     * by the name it has after.
     */
    public function testWhatWasWrittenAfterIsSentAfterTheMoveOrTheRemoval(): void
    {
        foreach (['saved, then moved' => 'docs/b.md', 'removed, then written anew' => 'docs/a.md'] as $how => $at) {
            $this->setUp();
            $this->unsent(function (RemoteFilesystem $files) use ($how): void {
                'saved, then moved' === $how
                    ? $files->dumpFile($this->cache->path('docs/a.md'), content: 'mine')
                    : $files->remove($this->cache->path('docs/a.md'));
                'saved, then moved' === $how
                    ? $files->rename($this->cache->path('docs/a.md'), $this->cache->path('docs/b.md'))
                    : $files->dumpFile($this->cache->path('docs/a.md'), content: 'mine');
            }, 'Network is unreachable');
            $this->status->flash('', seconds: 0.0); // what the session before said

            $files = $this->nextSession();

            $this->assertSame('mine', \file_get_contents($this->server->path($at)), $how);
            $this->assertSame('saved, then moved' !== $how, \file_exists($this->server->path('docs/a.md')), $how);
            $this->assertSame(0, $files->pending(), $how);
            $this->assertSame('', $this->flashText($this->status), "{$how}: nothing to say");
        }
    }

    /** Moved over the server's file with the link down: the next session moves it over that file, as it was asked. */
    public function testAMoveOverTheServersFileLeftUnsentReplacesItNextSession(): void
    {
        $this->unsent(fn (RemoteFilesystem $files) => $files->rename($this->cache->path('README.md'), $this->cache->path('docs/a.md'), overwrite: true), 'Network is unreachable');
        $this->status->flash('', seconds: 0.0);

        $files = $this->nextSession();

        $this->assertSame("# hi\n", \file_get_contents($this->server->path('docs/a.md')));
        $this->assertFileDoesNotExist($this->server->path('README.md'));
        $this->assertSame(0, $files->pending());
        $this->assertSame('', $this->flashText($this->status));
    }

    /**
     * Sent as new for want of a stamp and refused — what is there someone's,
     * maybe changed since — then removed here: theirs is not removed unseen.
     * The next listing shows it; removed then, it goes.
     */
    public function testOneRefusedAsNewThenRemovedShowsTheirsFirst(): void
    {
        $this->unsent(fn (RemoteFilesystem $files) => $files->dumpFile($this->cache->path('README.md'), content: 'mine'), 'Network is unreachable');
        \file_put_contents($this->server->path('README.md'), data: 'theirs, since');
        $files = $this->nextSession();

        $files->remove($this->cache->path('README.md'));
        $this->assertSame('theirs, since', \file_get_contents($this->server->path('README.md')), 'not removed unseen');
        for ($poll = 0; $poll < 4; ++$poll) {
            $files->poll();
        }
        $this->assertFileExists($this->cache->path('README.md'), 'shown — theirs, fetched once opened');
        $files->remove($this->cache->path('README.md'));

        $this->assertFileDoesNotExist($this->server->path('README.md'), 'seen, and removed');
    }

    /** Made, then moved, with the link down: the next session leaves nothing at the old name, here or in the index. */
    public function testAFolderMadeThenMovedLeavesNothingAtTheOldName(): void
    {
        $this->unsent(function (RemoteFilesystem $files): void {
            $files->mkdir($this->cache->path('new'));
            $files->rename($this->cache->path('new'), $this->cache->path('new2'));
        }, 'Network is unreachable');
        $files = $this->nextSession();
        $this->assertDirectoryExists($this->server->path('new2'));
        $this->assertDirectoryDoesNotExist($this->server->path('new'));

        $this->transport->replacesFolders = false; // a folder of the server's at the name would refuse the move
        $files->rename($this->cache->path('docs'), $this->cache->path('new'));

        $this->assertSame('a', \file_get_contents($this->server->path('new/a.md')), 'nothing the index still held there');
    }

    /**
     * A file made here and never sent, then moved — twice: asked again, the
     * server has nothing by its old name, so nothing is moved, nor refused,
     * and the file is sent where it is. A file of the server's moved, its
     * name then used again for one made here, is moved still.
     */
    public function testAMoveOfAFileNeverSentIsNotSent(): void
    {
        $this->unsent(function (RemoteFilesystem $files): void {
            $files->dumpFile($this->cache->path('docs/new.md'), content: 'mine');
            $files->rename($this->cache->path('docs/new.md'), $this->cache->path('docs/new2.md'));
            $files->rename($this->cache->path('docs/new2.md'), $this->cache->path('docs/new3.md'));
            $files->rename($this->cache->path('README.md'), $this->cache->path('READ.md'));
            $files->dumpFile($this->cache->path('README.md'), content: 'new here');
        }, 'Network is unreachable');
        $this->status->flash('', seconds: 0.0);

        $files = $this->nextSession();

        $this->assertSame(['rename README.md READ.md'], \array_values(\array_filter($this->transport->calls, static fn (string $call): bool => \str_starts_with($call, 'rename'))));
        $this->assertSame('mine', \file_get_contents($this->server->path('docs/new3.md')));
        $this->assertSame("# hi\n", \file_get_contents($this->server->path('READ.md')));
        $this->assertSame('new here', \file_get_contents($this->server->path('README.md')));
        $this->assertSame('', $this->flashText($this->status), 'nothing refused');
        $this->assertSame(0, $files->pending());
    }

    /** A kept move of a file of the server's, refused as it is asked again: that is news, and said. */
    public function testAKeptMoveOfTheServersFileRefusedIsSaid(): void
    {
        $this->unsent(fn (RemoteFilesystem $files) => $files->rename($this->cache->path('README.md'), $this->cache->path('READ.md')), 'Network is unreachable');
        $this->status->flash('', seconds: 0.0);
        $this->transport->fail['*'] = 'Permission denied';

        $files = $this->nextSession();

        $this->assertSame(['rename README.md READ.md'], \array_values(\array_filter($this->transport->calls, static fn (string $call): bool => \str_starts_with($call, 'rename'))));
        $this->assertStringContainsString('Permission denied', $this->flashText($this->status));
        $this->assertGreaterThan(0, $files->pending());
    }

    /**
     * As above, but the upload reached the server and its answer was lost:
     * the move is not asked — whose file stands at the old name cannot be
     * told — and ours goes as new where it is. A copy of ours is left there,
     * the server's to show: nothing lost, nobody else's moved.
     */
    public function testAMoveOfAFileSentItsAnswerLostLeavesACopyOfOurs(): void
    {
        $this->unsent(function (RemoteFilesystem $files): void {
            $files->dumpFile($this->cache->path('docs/new.md'), content: 'mine');
            $files->rename($this->cache->path('docs/new.md'), $this->cache->path('docs/new2.md'));
        }, 'Network is unreachable');
        $this->server->write('docs/new.md', content: 'mine'); // sent, the answer lost with the link
        $this->status->flash('', seconds: 0.0);

        $files = $this->nextSession();

        $this->assertSame('mine', \file_get_contents($this->server->path('docs/new2.md')));
        $this->assertSame('mine', \file_get_contents($this->server->path('docs/new.md')), 'a copy of ours');
        $this->assertSame(0, $files->pending());
    }

    /** A file of the server's moved, kept: asked again even where its new name is marked new since — the index lost. */
    public function testAKeptMoveOfTheServersFileIsAskedThoughMarkedNewSince(): void
    {
        $this->unsent(fn (RemoteFilesystem $files) => $files->rename($this->cache->path('README.md'), $this->cache->path('READ.md')), 'Network is unreachable');
        \file_put_contents($this->cache->path('.porta/remote-unsent.jsonl'), data: '{"path": "READ.md", "new": true}'."\n", flags: \FILE_APPEND);

        $this->nextSession();

        $this->assertContains('rename README.md READ.md', $this->transport->calls);
        $this->assertFileDoesNotExist($this->server->path('README.md'), 'moved, not left beside a copy');
    }

    /**
     * A file of the server's never fetched, saved, kept — sent as new as the
     * next session opens: a save over one never fetched is checked against
     * nothing. Renamed then, kept: the session after asks the move, not
     * skipped as one of a file never sent — refused, as what is at its old
     * name is no longer known as the server's, and said, not left unseen.
     */
    public function testAMoveOfAFileOfTheServersMarkedNewIsAskedNotSkipped(): void
    {
        $this->unsent(fn (RemoteFilesystem $files) => $files->dumpFile($this->cache->path('README.md'), content: 'mine'), 'Network is unreachable');
        $this->unsent(fn (RemoteFilesystem $files) => $files->rename($this->cache->path('README.md'), $this->cache->path('READ.md')), 'Network is unreachable');
        $this->status->flash('', seconds: 0.0);

        $this->nextSession();

        $this->assertSame('Cannot change READ.md on the server: README.md is only here: save it, or what is in it, to send it', $this->flashText($this->status));
        $this->assertSame("# hi\n", \file_get_contents($this->server->path('README.md')), 'theirs, untouched');
    }

    /**
     * The index lost: a file of the server's still here is stale, not in it.
     * Renamed and saved, kept: not tagged new — it was never written new —
     * so the next session, which marks the save new (no stamp), asks the
     * move all the same: the server's file moves, not left beside a copy.
     */
    public function testAMoveOfAStaleFileTheIndexLostIsAsked(): void
    {
        $this->files()->close();
        \unlink($this->cache->path('.porta/remote-index.json'));
        $this->transport->down = 'Network is unreachable'; // down before it opens: nothing listed, the index not rebuilt
        $offline = $this->files();
        $offline->rename($this->cache->path('README.md'), $this->cache->path('READ.md'));
        $offline->dumpFile($this->cache->path('READ.md'), content: 'mine');
        $offline->close();
        \file_put_contents($this->cache->path('.porta/remote-unsent.jsonl'), data: '{"path": "READ.md", "new": true}'."\n", flags: \FILE_APPEND); // as a save with no stamp is marked
        $this->transport->down = null;
        $this->transport->calls = [];

        $this->nextSession();

        $this->assertContains('rename README.md READ.md', $this->transport->calls);
        $this->assertFileDoesNotExist($this->server->path('README.md'), 'moved, not left beside a copy');
    }

    /**
     * A file new here, moved before its upload answered: the move kept
     * tagged. The upload answered, the move not, and the project closed: the
     * next session asks the move — that file is the server's now — and, the
     * server out of reach, keeps it again untagged: a tag kept would drop the
     * move once a save of it is marked new, leaving the old name there.
     */
    public function testAMoveAskedAgainIsKeptAgainUntagged(): void
    {
        $files = $this->files();
        $files->poll();
        $this->transport->hold = true;
        $files->dumpFile($this->cache->path('docs/new.md'), content: 'mine');
        $files->rename($this->cache->path('docs/new.md'), $this->cache->path('docs/new2.md'));
        while ([] !== $this->transport->held && !\str_starts_with((string) \end($this->transport->calls), 'rename')) {
            \array_shift($this->transport->held)(); // the upload answered — not the move
        }
        $files->close();
        $this->transport->hold = false;
        $this->transport->held = [];
        $this->transport->down = 'Network is unreachable'; // down before it opens: what it asks again goes nowhere
        $offline = $this->files();
        $offline->poll();
        $offline->close();
        $this->transport->down = null;

        $this->assertStringContainsString(
            '"path":"docs/new.md","to":"docs/new2.md","dir":false,"over":null,"new":false',
            (string) \file_get_contents($this->cache->path('.porta/remote-unsent-changes.jsonl')),
        );
    }

    /** A file never sent, moved: someone's made since at its old name is theirs, not moved — what is ours goes as new. */
    public function testSomeonesFileAtTheOldNameOfOneNeverSentIsNotMoved(): void
    {
        $this->unsent(function (RemoteFilesystem $files): void {
            $files->dumpFile($this->cache->path('docs/new.md'), content: 'mine');
            $files->rename($this->cache->path('docs/new.md'), $this->cache->path('docs/new2.md'));
        }, 'Network is unreachable');
        $this->server->write('docs/new.md', content: 'theirs, longer');

        $this->nextSession();

        $this->assertSame('theirs, longer', \file_get_contents($this->server->path('docs/new.md')));
        $this->assertSame('mine', \file_get_contents($this->server->path('docs/new2.md')));
    }

    /** A folder someone made at the old name of one never sent is theirs: not moved. */
    public function testSomeonesFolderAtTheOldNameOfOneNeverSentIsNotMoved(): void
    {
        $this->unsent(function (RemoteFilesystem $files): void {
            $files->dumpFile($this->cache->path('docs/new.md'), content: 'mine');
            $files->rename($this->cache->path('docs/new.md'), $this->cache->path('docs/new2.md'));
        }, 'Network is unreachable');
        $this->server->write('docs/new.md/theirs.md', content: 'theirs');

        $this->nextSession();

        $this->assertSame('theirs', \file_get_contents($this->server->path('docs/new.md/theirs.md')));
    }

    /** Made then moved, kept: asked again, the old name is never listed after — it is where the move took it. */
    public function testAFolderMadeThenMovedIsNotListedAtTheOldName(): void
    {
        $this->unsent(function (RemoteFilesystem $files): void {
            $files->mkdir($this->cache->path('new'));
            $files->rename($this->cache->path('new'), $this->cache->path('new2'));
        }, 'Network is unreachable');
        $this->transport->calls = [];
        $this->status->flash('', seconds: 0.0);
        $files = $this->nextSession();
        foreach (\range(1, end: 40) as $_) {
            $files->poll();
        }

        $this->assertNotContains('list new', $this->transport->calls);
        $this->assertContains('list new2', $this->transport->calls, 'as a folder made and moved in one session is');
        $this->assertSame('', $this->flashText($this->status));
    }

    /** Made then moved, kept: as the next session opens, the old name is no folder of the server's to refuse a move onto. */
    public function testAFolderMadeThenMovedIsNoFolderAtTheOldNameAsTheNextSessionOpens(): void
    {
        $this->unsent(function (RemoteFilesystem $files): void {
            $files->mkdir($this->cache->path('new'));
            $files->rename($this->cache->path('new'), $this->cache->path('new2'));
        }, 'Network is unreachable');
        $this->transport->replacesFolders = false; // a folder of the server's at the name would refuse the move

        $files = $this->transport->filesystem($this->cache->dir, $this->status);
        $files->rename($this->cache->path('docs'), $this->cache->path('new'));
        $files->poll();

        $this->assertSame('a', \file_get_contents($this->server->path('new/a.md')));
        $this->assertDirectoryExists($this->server->path('new2'));
    }

    /** Moved, then a folder made at the old name, kept: asked again, what is at the old name since stays, and is made. */
    public function testAFolderMadeWhereOneWasMovedFromIsMadeThere(): void
    {
        $this->unsent(function (RemoteFilesystem $files): void {
            $files->rename($this->cache->path('docs'), $this->cache->path('docs2'));
            $files->mkdir($this->cache->path('docs/sub'));
        }, 'Network is unreachable');
        $this->transport->replacesFolders = false;

        $files = $this->transport->filesystem($this->cache->dir, $this->status);
        $files->mkdir($this->cache->path('x'));
        $files->rename($this->cache->path('x'), $this->cache->path('docs2/sub'));
        $files->poll();

        $this->assertSame('a', \file_get_contents($this->server->path('docs2/a.md')));
        $this->assertDirectoryExists($this->server->path('docs/sub'));
        $this->assertDirectoryExists($this->server->path('docs2/sub'), 'no folder the index made up there to refuse it');
    }

    /** Made in a folder then the folder moved, kept: asked again, the index has it where it went, nothing at the old name. */
    public function testAFolderMadeInOneMovedIsCarriedWithIt(): void
    {
        $this->unsent(function (RemoteFilesystem $files): void {
            $files->mkdir($this->cache->path('docs/sub'));
            $files->rename($this->cache->path('docs'), $this->cache->path('docs2'));
        }, 'Network is unreachable');
        $this->transport->replacesFolders = false;

        $files = $this->transport->filesystem($this->cache->dir, $this->status);
        $files->mkdir($this->cache->path('docs'));
        $files->mkdir($this->cache->path('x'));
        $files->rename($this->cache->path('x'), $this->cache->path('docs/sub'));
        $files->poll();

        $this->assertDirectoryExists($this->server->path('docs2/sub'));
        $this->assertDirectoryExists($this->server->path('docs/sub'), 'no folder the index kept at the old name to refuse it');
    }

    /** Made, then moved twice, kept: asked again, the index follows each move, nothing at the name between. */
    public function testAFolderMadeThenMovedTwiceLeavesNothingBetween(): void
    {
        $this->unsent(function (RemoteFilesystem $files): void {
            $files->mkdir($this->cache->path('new'));
            $files->rename($this->cache->path('new'), $this->cache->path('new2'));
            $files->rename($this->cache->path('new2'), $this->cache->path('new3'));
        }, 'Network is unreachable');
        $this->transport->replacesFolders = false;

        $files = $this->transport->filesystem($this->cache->dir, $this->status);
        $files->mkdir($this->cache->path('x'));
        $files->rename($this->cache->path('x'), $this->cache->path('new2'));
        $files->poll();

        $this->assertDirectoryExists($this->server->path('new3'));
        $this->assertDirectoryExists($this->server->path('new2'), 'no folder the index kept between to refuse it');
    }

    /** Kept, then a session that never reached the server: the one after asks each once — not once for each session. */
    public function testOneKeptThroughASessionThatNeverReachedTheServerIsAskedOnce(): void
    {
        $this->unsent(fn (RemoteFilesystem $files) => $files->rename($this->cache->path('README.md'), $this->cache->path('READ.md')), 'Network is unreachable');
        $this->status->flash('', seconds: 0.0);
        [$between] = $this->beforeAnyPlugin();
        $between->close();

        $this->nextSession();

        $this->assertSame(['rename README.md READ.md'], \array_values(\array_filter($this->transport->calls, static fn (string $call): bool => \str_starts_with($call, 'rename'))));
        $this->assertSame('', $this->flashText($this->status));
    }

    /** As the project opens, the cell counts what is on its way — not the wait before it. */
    public function testTheCellCountsWhatIsKeptNotTheWait(): void
    {
        $this->unsent(function (RemoteFilesystem $files): void {
            $files->rename($this->cache->path('README.md'), $this->cache->path('READ.md'));
            $files->remove($this->cache->path('docs/a.md'));
        }, 'Network is unreachable');

        [$files] = $this->beforeAnyPlugin();

        $this->assertSame(2, $files->pending());
        $this->assertStringContainsString(Glyphs::UPLOADING.'2', $files->statusCells()[0]->text);
    }

    /** Refused — answered, said — a change is not kept: the next session does not ask it again. */
    public function testOneAnsweredIsNotKept(): void
    {
        $files = $this->files();
        $this->transport->fail['*'] = 'Permission denied';
        $files->remove($this->cache->path('docs/a.md'));

        $this->assertStringContainsString('Permission denied', $this->flashText($this->status), 'said');
        $this->assertFileDoesNotExist($this->cache->path('.porta/remote-unsent-changes.jsonl'));
    }

    /** A file new here, never sent, removed with the link down: nothing for the server to remove, nothing kept. */
    public function testARemovalOfOneNeverSentIsNotKept(): void
    {
        $this->unsent(function (RemoteFilesystem $files): void {
            $files->dumpFile($this->cache->path('x.md'), content: 'mine');
            $files->remove($this->cache->path('x.md'));
        }, 'Network is unreachable');
        $this->assertFileDoesNotExist($this->cache->path('.porta/remote-unsent-changes.jsonl'));
        $this->status->flash('', seconds: 0.0);

        $files = $this->nextSession();

        $this->assertSame(0, $files->pending());
        $this->assertSame('', $this->flashText($this->status));
    }

    /** Made with no plugin at all, then closed: the next session, with one, sends it. */
    public function testOneMadeBeforeThereIsAServerIsSentNextSession(): void
    {
        $this->files();
        [$files] = $this->beforeAnyPlugin();
        $files->rename($this->cache->path('README.md'), $this->cache->path('READ.md'));
        $files->close();

        $this->nextSession();

        $this->assertSame("# hi\n", \file_get_contents($this->server->path('READ.md')));
        $this->assertFileDoesNotExist($this->server->path('README.md'));
    }

    /**
     * Nothing is asked of the server while the project opens — a plugin's
     * throw would stop it opening: what the session before left is sent from
     * the loop, by the first poll or listing.
     */
    public function testNothingIsSentWhileTheProjectOpens(): void
    {
        $this->unsent(function (RemoteFilesystem $files): void {
            $files->dumpFile($this->cache->path('docs/a.md'), content: 'mine');
            $files->remove($this->cache->path('README.md'));
        }, 'Network is unreachable');

        $files = $this->transport->filesystem($this->cache->dir, $this->status);

        $this->assertSame([], $this->transport->calls, 'not while it opens');
        $files->poll();
        $this->assertSame('mine', \file_get_contents($this->server->path('docs/a.md')));
        $this->assertFileDoesNotExist($this->server->path('README.md'));
    }

    /**
     * The project opened before any plugin gives the server, and the plugin
     * that gives it once its transport is set.
     *
     * @return array{RemoteFilesystem, object{transport: ?RemoteTransport}}
     */
    private function beforeAnyPlugin(): array
    {
        $plugin = new class implements RemoteTransportSource {
            public ?RemoteTransport $transport = null;

            public function remoteTransport(RemoteSpec $spec): ?RemoteTransport
            {
                return $this->transport;
            }
        };

        return [
            new RemoteFilesystem(
                new ProjectLocation(new RemoteSpec('ssh', 'example.org', '/srv')),
                $this->cache->dir,
                $plugin,
                new Notifier($this->status, TestTui::create()),
                new Translator('en'),
                new BufferManager(),
                new FileIndex($this->cache->dir),
                new EventDispatcher(),
            ),
            $plugin,
        ];
    }

    /** $what done in a session where it does not reach the server — $why — then the project closed. */
    private function unsent(\Closure $what, string $why): void
    {
        $files = $this->files();
        $files->available($this->cache->path('docs/a.md'), static fn (): null => null); // fetched, as a file opened to be edited is
        'Permission denied' === $why ? ($this->transport->fail['*'] = $why) : ($this->transport->down = $why); // refused, or lost with the link
        $what($files);
        $this->assertGreaterThan(0, $files->pending(), 'not sent');
        $files->close();
        $this->transport->down = null;
        $this->transport->fail = [];
        $this->transport->calls = [];
    }

    /** The project opened again, and polled till what it sends has landed. */
    private function nextSession(): RemoteFilesystem
    {
        $files = $this->files();
        for ($poll = 0; $poll < 4; ++$poll) {
            $files->poll();
        }

        return $files;
    }

    /** The root and docs/ listed: what the server has there is known. */
    private function files(): RemoteFilesystem
    {
        $files = $this->transport->filesystem($this->cache->dir, $this->status);
        $files->listed($this->cache->dir);
        $files->listed($this->cache->path('docs'));

        return $files;
    }
}
