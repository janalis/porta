<?php

declare(strict_types=1);

namespace Porta\Tests\Unit\Filesystem;

use PHPUnit\Framework\TestCase;
use Porta\Filesystem\RemoteFilesystem;
use Porta\Tests\Support\FakeRemoteTransport;
use Porta\Tests\Support\StatusReads;
use Porta\Tests\Support\TempProject;
use Porta\Widget\StatusBarWidget;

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

    /** Gone from here between sessions, or a link there now: nothing of the user's to send — never an empty file, nor what a link points at. */
    public function testOneGoneOrALinkSinceIsNotSent(): void
    {
        foreach (['gone', 'a link'] as $what) {
            $this->setUp();
            $this->unsent(fn (RemoteFilesystem $files) => $files->dumpFile($this->cache->path('docs/a.md'), content: 'mine'), 'Network is unreachable');
            \unlink($this->cache->path('docs/a.md'));
            'a link' === $what ? \symlink($this->cache->path('README.md'), $this->cache->path('docs/a.md')) : null;

            $this->nextSession();

            $this->assertNotContains('put docs/a.md', $this->transport->calls, $what);
            $this->assertSame('a', \file_get_contents($this->server->path('docs/a.md')), $what);
            $this->assertFileDoesNotExist($this->cache->path('.porta/remote-unsent.json'), "{$what}: not kept for the session after");
        }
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
