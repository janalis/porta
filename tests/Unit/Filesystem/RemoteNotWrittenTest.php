<?php

declare(strict_types=1);

namespace Porta\Tests\Unit\Filesystem;

use PHPUnit\Framework\TestCase;
use Porta\Overlay\State\Toast;
use Porta\Overlay\State\ToastCenter;
use Porta\Tests\Support\FailingDisk;
use Porta\Tests\Support\FakeRemoteTransport;
use Porta\Tests\Support\FakeScheduler;
use Porta\Tests\Support\StatusReads;
use Porta\Tests\Support\TempProject;
use Porta\Tests\Support\TestTui;
use Porta\Widget\StatusBarWidget;
use Porta\Workbench\NotificationLog;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\EventDispatcher\EventDispatcher;

/**
 * What a listing or the walk could not write here: said once, what is new
 * named first, on a card of its own — not by every poll that fails it again.
 */
final class RemoteNotWrittenTest extends TestCase
{
    use StatusReads;

    /** Held for the test's length: dropped, a TempProject deletes its tree. */
    private TempProject $server;
    private TempProject $cache;
    private FakeRemoteTransport $transport;

    protected function setUp(): void
    {
        $this->server = new TempProject(['README.md' => "# hi\n", 'empty.txt' => '', 'other.txt' => 'other', '0' => 'zero', 'docs/a.md' => 'a', 'dst/keep.md' => 'keep', 'dst/sub/s.md' => 'sub']);
        $this->cache = new TempProject();
        $this->transport = new FakeRemoteTransport($this->server->dir);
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

        foreach (\range(1, 4) as $round) {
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

    /** @return list<string> what the log says could not be written, oldest first */
    private static function notWritten(NotificationLog $log): array
    {
        $texts = \array_map(static fn (array $entry): string => $entry['text'], $log->entries());

        return \array_values(\array_map(static fn (string $text): string => (string) \strstr($text, 'Could not write'), \array_filter($texts, static fn (string $text): bool => \str_contains(
            $text,
            'Could not write',
        ))));
    }
}
