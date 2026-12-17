<?php

declare(strict_types=1);

namespace Porta\Tests\Unit\Workbench;

use PHPUnit\Framework\TestCase;
use Porta\Editor\BufferManager;
use Porta\Event\StatusCellsChanged;
use Porta\Filesystem\RemoteFilesystem;
use Porta\I18n\Translator;
use Porta\Tests\Support\FakeRemoteTransport;
use Porta\Tests\Support\RecordingEvents;
use Porta\Tests\Support\StatusReads;
use Porta\Tests\Support\TempProject;
use Porta\Tests\Support\TestTui;
use Porta\Widget\StatusBarWidget;
use Porta\Workbench\Notifier;
use Porta\Workbench\ServerCopyTaker;
use Symfony\Component\Clock\MockClock;

/**
 * Take the Server's Copy: a save the server refused, its own copy changed
 * since, dropped for the server's — asked twice, on the same file, within the
 * window, and only where there is such a save.
 */
final class ServerCopyTakerTest extends TestCase
{
    use StatusReads;

    /** Held for the test's length: dropped, a TempProject deletes its tree. */
    private TempProject $server;
    private TempProject $cache;
    private FakeRemoteTransport $transport;
    private StatusBarWidget $status;
    private BufferManager $buffers;
    private MockClock $clock;
    private RemoteFilesystem $files;
    private ServerCopyTaker $taker;
    private RecordingEvents $events;

    protected function setUp(): void
    {
        $this->server = new TempProject(['README.md' => "# hi\n", 'other.md' => "other\n"]);
        $this->cache = new TempProject();
        $this->transport = new FakeRemoteTransport($this->server->dir);
        $this->status = new StatusBarWidget();
        $this->buffers = new BufferManager();
        $this->clock = new MockClock();
        $this->events = new RecordingEvents();
        $this->files = $this->transport->filesystem($this->cache->dir, $this->status, $this->events);
        $this->files->listed($this->cache->dir);
        $this->taker = new ServerCopyTaker($this->buffers, $this->files, new Notifier($this->status, TestTui::create()), new Translator('en'), $this->clock);
    }

    /** README.md saved over a change of the server's: refused, and open. */
    private function conflict(string $name = 'README.md'): void
    {
        $this->files->available($this->cache->path($name), static fn (): null => null);
        $this->server->write($name, content: "theirs, changed since\n");
        $this->files->dumpFile($this->cache->path($name), content: 'mine');
        $this->buffers->open($this->cache->path($name), content: 'mine');
    }

    public function testASecondPressTakesTheServersCopyOverTheRefusedSave(): void
    {
        $this->conflict();

        $this->taker->take();

        $this->assertSame("Your copy of README.md is dropped for the server's — Take the Server's Copy again to confirm", $this->flashText($this->status));
        $this->assertSame('mine', \file_get_contents($this->cache->path('README.md')), 'asked, not taken yet');
        $this->assertSame(1, $this->files->pending());
        $this->events->take(StatusCellsChanged::class);

        $this->taker->take();

        $this->assertSame("theirs, changed since\n", \file_get_contents($this->cache->path('README.md')), 'the server\'s, here');
        $this->assertSame(0, $this->files->pending(), 'ours forgotten');
        $this->assertSame('⇅ example.org', $this->files->statusCells()[0]->text, 'the cell no longer counts it');
        $this->assertNotSame([], $this->events->take(StatusCellsChanged::class), 'and is redrawn');
        $this->assertSame("theirs, changed since\n", \file_get_contents($this->server->path('README.md')), 'theirs untouched');
        $this->files->dumpFile($this->cache->path('README.md'), content: 'mine, on theirs');
        $this->assertSame('mine, on theirs', \file_get_contents($this->server->path('README.md')), 'a save now is against theirs: it lands');
    }

    /** Taken, the conflict is over: a save over a change of theirs since is refused again, not overwritten — nor taken at one press. */
    public function testAfterATakeTheNextConflictIsANewOne(): void
    {
        $this->conflict();
        $this->taker->take();
        $this->taker->take();

        $this->server->write('README.md', content: "theirs, changed again, longer\n");
        $this->files->dumpFile($this->cache->path('README.md'), content: 'mine again');
        $this->taker->take();

        $this->assertSame("theirs, changed again, longer\n", \file_get_contents($this->server->path('README.md')), 'refused: the overwrite was not left armed');
        $this->assertSame('mine again', \file_get_contents($this->cache->path('README.md')), 'asked again, not taken at one press');
    }

    public function testWhatWasTakenStaysTakenInTheNextSession(): void
    {
        $this->conflict();
        $this->transport->down = 'Network is unreachable';
        $this->taker->take();
        $this->taker->take();
        $this->files->close();
        $this->transport->down = null;

        $next = $this->transport->filesystem($this->cache->dir);
        $next->listed($this->cache->dir);
        for ($poll = 0; $poll < 4; ++$poll) {
            $next->poll();
        }

        $this->assertSame(0, $next->pending(), 'not sent again as the next session opens');
        $this->assertSame("theirs, changed since\n", \file_get_contents($this->server->path('README.md')));
        $this->assertSame("theirs, changed since\n", \file_get_contents($this->cache->path('README.md')), 'the server\'s, newer than what is here, fetched once it is in reach');
    }

    /**
     * A file new here, made on the server meanwhile: the index has no stamp
     * of theirs to find newer. Taken offline, what is here is emptied — a
     * placeholder of theirs — so the next session fetches theirs, never
     * keeps ours as though it were the server's.
     */
    public function testANewFileTheServerMadeMeanwhileIsFetchedInTheNextSession(): void
    {
        $this->server->write('NOTES.md', content: "theirs, made meanwhile\n");
        $this->files->dumpFile($this->cache->path('NOTES.md'), content: 'mine, new');
        $this->assertSame('NOTES.md changed on the server — save again to overwrite, or Take the Server\'s Copy', $this->flashText($this->status), 'a conflict');
        $this->buffers->open($this->cache->path('NOTES.md'), content: 'mine, new');
        $this->transport->down = 'Network is unreachable';
        $this->taker->take();
        $this->taker->take();
        $this->files->close();
        $this->transport->down = null;

        $next = $this->transport->filesystem($this->cache->dir);
        $next->listed($this->cache->dir);
        for ($poll = 0; $poll < 4; ++$poll) {
            $next->poll();
        }
        $next->available($this->cache->path('NOTES.md'), static fn (): null => null);

        $this->assertSame("theirs, made meanwhile\n", \file_get_contents($this->cache->path('NOTES.md')), 'theirs, fetched: not ours left as though it were theirs');
        $this->assertSame(0, $next->pending());
    }

    /** Taken, theirs refused as it is fetched: nothing here was emptied before theirs came — what is here stays. */
    public function testWhatIsHereStaysWhenTheirsIsRefused(): void
    {
        $this->server->write('NOTES.md', content: "theirs, made meanwhile\n");
        $this->files->dumpFile($this->cache->path('NOTES.md'), content: 'mine, new');
        $this->buffers->open($this->cache->path('NOTES.md'), content: 'mine, new');
        $this->transport->fail['NOTES.md'] = 'Permission denied';
        $this->taker->take();
        $this->taker->take();

        $this->assertSame('mine, new', \file_get_contents($this->cache->path('NOTES.md')));
    }

    public function testAPressAfterTheWindowAsksAgain(): void
    {
        $this->conflict();
        $this->taker->take();
        $this->clock->sleep(3.5);

        $this->taker->take();

        $this->assertSame('mine', \file_get_contents($this->cache->path('README.md')));
        $this->assertStringStartsWith('Your copy of README.md', $this->flashText($this->status));
    }

    public function testAPressOnAnotherFileAsksForThatOne(): void
    {
        $this->conflict();
        $this->conflict('other.md');
        $this->buffers->setActive($this->cache->path('README.md'));
        $this->taker->take();
        $this->buffers->setActive($this->cache->path('other.md'));

        $this->taker->take();

        $this->assertSame('mine', \file_get_contents($this->cache->path('other.md')), 'warned of README.md, not of this');
        $this->assertStringStartsWith('Your copy of other.md', $this->flashText($this->status));
    }

    public function testAFileTheServerRefusedNothingOfIsLeftAlone(): void
    {
        $this->files->available($this->cache->path('README.md'), static fn (): null => null);
        $this->files->dumpFile($this->cache->path('README.md'), content: 'mine, sent');
        $this->buffers->open($this->cache->path('README.md'), content: 'mine, sent');

        $this->taker->take();
        $this->taker->take();

        $this->assertSame('README.md has nothing the server refused', $this->flashText($this->status));
        $this->assertSame('mine, sent', \file_get_contents($this->cache->path('README.md')));
    }

    public function testASaveOverTheConflictOnItsWayIsNotDropped(): void
    {
        $this->conflict();
        $this->transport->hold = true;
        $this->files->dumpFile($this->cache->path('README.md'), content: 'mine, to overwrite');

        $this->taker->take();
        $this->taker->take();

        $this->assertSame('README.md has nothing the server refused', $this->flashText($this->status));
        $this->transport->release();
        $this->assertSame('mine, to overwrite', \file_get_contents($this->server->path('README.md')), 'the overwrite asked for went');
    }

    /** Offered — its menu item not greyed — only where there is a server to take a copy from. */
    public function testOfferedOnlyOnARemoteProject(): void
    {
        $local = new ServerCopyTaker(
            $this->buffers,
            FakeRemoteTransport::over($this->transport, spec: null, cacheDir: $this->cache->dir),
            new Notifier($this->status, TestTui::create()),
            new Translator('en'),
            $this->clock,
        );

        $this->assertTrue($this->taker->offered());
        $this->assertFalse($local->offered());
    }

    public function testNoFileOpenIsSaid(): void
    {
        $this->taker->take();

        $this->assertSame('No file is open', $this->flashText($this->status));
    }
}
