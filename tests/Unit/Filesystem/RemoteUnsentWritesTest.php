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
            $this->assertFileExists($this->cache->path('.porta/remote-unsent.json'), $how);

            $files = $this->nextSession();

            $this->assertSame('mine', \file_get_contents($this->server->path('docs/a.md')), $how);
            $this->assertSame(0, $files->pending(), $how);
            $this->assertFileDoesNotExist($this->cache->path('.porta/remote-unsent.json'), "{$how}: nothing left unsent");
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
        $this->assertFileDoesNotExist($this->cache->path('.porta/remote-unsent.json'));
    }

    /** Sent in the session it was saved in: nothing kept for the next. */
    public function testASaveThatLandedLeavesNothingForTheNextSession(): void
    {
        $files = $this->files();
        $files->dumpFile($this->cache->path('docs/a.md'), content: 'mine');
        $files->poll();

        $this->assertSame('mine', \file_get_contents($this->server->path('docs/a.md')));
        $this->assertFileDoesNotExist($this->cache->path('.porta/remote-unsent.json'));
    }

    /** Answered after it was saved — the server slow — it is no longer kept once it landed. */
    public function testASaveAnsweredLateLeavesNothingForTheNextSession(): void
    {
        $files = $this->files();
        $this->transport->hold = true;
        $files->dumpFile($this->cache->path('docs/a.md'), content: 'mine');
        $this->assertFileExists($this->cache->path('.porta/remote-unsent.json'), 'on its way');
        $this->transport->hold = false;
        $this->transport->release();

        $this->assertSame('mine', \file_get_contents($this->server->path('docs/a.md')));
        $this->assertFileDoesNotExist($this->cache->path('.porta/remote-unsent.json'), 'landed');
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
            $this->assertFileDoesNotExist($this->cache->path('.porta/remote-unsent.json'), "{$what}: not kept for the session after");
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
        $this->assertSame(3, $files->pending(), 'waiting for a plugin, not let go');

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
        $this->assertFileExists($this->cache->path('.porta/remote-unsent.json'), 'still to send');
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

    /** Written over one never fetched — in the index, with no stamp: sent as a save of it is, not refused as new. */
    public function testOneNeverFetchedWrittenOverIsSentAsASaveIs(): void
    {
        $this->unsent(fn (RemoteFilesystem $files) => $files->dumpFile($this->cache->path('README.md'), content: 'mine'), 'Network is unreachable');

        $files = $this->nextSession();

        $this->assertSame('mine', \file_get_contents($this->server->path('README.md')));
        $this->assertSame(0, $files->pending());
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
