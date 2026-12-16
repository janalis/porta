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
 * A file removed here is removed there only as it was last fetched or
 * saved: a save someone made since the last listing is not deleted unseen.
 */
final class RemoteRemovalsTest extends TestCase
{
    use StatusReads;

    /** Held for the test's length: dropped, a TempProject deletes its tree. */
    private TempProject $server;
    private TempProject $cache;
    private FakeRemoteTransport $transport;

    protected function setUp(): void
    {
        $this->server = new TempProject(['README.md' => "# hi\n", 'other.txt' => 'other', 'docs/a.md' => 'a']);
        $this->cache = new TempProject();
        $this->transport = new FakeRemoteTransport($this->server->dir);
    }

    /** A file someone saved over on the server since it was fetched here is not removed with theirs in it: said, and back with the next listing. */
    public function testAFileChangedOnTheServerSinceItWasFetchedIsNotRemoved(): void
    {
        $status = new StatusBarWidget();
        $files = $this->transport->filesystem($this->cache->dir, $status);
        $files->listed($this->cache->dir);
        $files->available($this->cache->path('README.md'), static fn (): null => null);
        $files->available($this->cache->path('other.txt'), static fn (): null => null);
        $this->server->write('README.md', content: "# someone else's, longer\n");

        $files->remove($this->cache->path('README.md'));
        $files->remove($this->cache->path('other.txt'));

        $this->assertSame("# someone else's, longer\n", \file_get_contents($this->server->path('README.md')), 'theirs kept');
        $this->assertFileDoesNotExist($this->server->path('other.txt'), 'one as it was fetched: removed');
        $this->assertSame(['remove README.md', 'remove other.txt'], \array_values(\array_filter($this->transport->calls, static fn (string $call): bool => \str_starts_with($call, 'remove '))));
        $files->poll();
        $this->assertSame("# someone else's, longer\n", $this->fetched($files, 'README.md'), 'theirs back with the next listing');
    }

    /** Said as the server's refusal is. */
    public function testARemovalRefusedOverTheServersChangeIsSaid(): void
    {
        $status = new StatusBarWidget();
        $files = $this->transport->filesystem($this->cache->dir, $status);
        $files->listed($this->cache->dir);
        $files->available($this->cache->path('README.md'), static fn (): null => null);
        $this->server->write('README.md', content: "# someone else's, longer\n");

        $files->remove($this->cache->path('README.md'));

        $this->assertSame('Cannot change README.md on the server: README.md changed on the server: not removed', $this->flashText($status));
    }

    /** Removed with a save of it on its way: that save is what is there when the removal goes, not someone's — removed. */
    public function testAFileRemovedWithASaveOfItOnItsWayIsRemoved(): void
    {
        $files = $this->transport->filesystem($this->cache->dir);
        $files->listed($this->cache->dir);
        $files->available($this->cache->path('README.md'), static fn (): null => null);
        $this->transport->hold = true;
        $files->dumpFile($this->cache->path('README.md'), content: 'mine, longer than it was');
        $files->remove($this->cache->path('README.md'));

        $this->transport->release();

        $this->assertFileDoesNotExist($this->server->path('README.md'));
    }

    /** A save of it still waiting, dropped by the removal, is no change of ours on its way: someone's since is refused. */
    public function testAFileRemovedWithASaveOfItStillWaitingIsCheckedAllTheSame(): void
    {
        $files = $this->transport->filesystem($this->cache->dir);
        $files->listed($this->cache->dir);
        $files->available($this->cache->path('README.md'), static fn (): null => null);
        $this->transport->hold = true;
        $files->dumpFile($this->cache->path('other.txt'), content: 'ahead of it'); // on its way, held
        $files->dumpFile($this->cache->path('README.md'), content: 'mine, longer than it was'); // waiting behind it
        $this->server->write('README.md', content: "# someone else's, longer\n");
        $files->remove($this->cache->path('README.md'));

        $this->transport->release();

        $this->assertSame("# someone else's, longer\n", \file_get_contents($this->server->path('README.md')));
    }

    /** A save made before its folder was moved lands under the new name: removed there, not taken for someone's. */
    public function testAFileRemovedAfterItsFolderMovedWithASaveOnItsWayIsRemoved(): void
    {
        $files = $this->transport->filesystem($this->cache->dir);
        $files->listed($this->cache->dir);
        $files->listed($this->cache->path('docs'));
        $files->available($this->cache->path('docs/a.md'), static fn (): null => null);
        $this->transport->hold = true;
        $files->dumpFile($this->cache->path('other.txt'), content: 'ahead of it');
        $files->dumpFile($this->cache->path('docs/a.md'), content: 'mine, longer than it was');
        $files->rename($this->cache->path('docs'), $this->cache->path('notes'));
        $files->remove($this->cache->path('notes/a.md'));

        $this->transport->release();

        $this->assertFileDoesNotExist($this->server->path('notes/a.md'));
        $this->assertDirectoryExists($this->server->path('notes'), 'moved');
    }

    private function fetched(RemoteFilesystem $files, string $relative): string
    {
        $files->available($this->cache->path($relative), static fn (): null => null);

        return (string) \file_get_contents($this->cache->path($relative));
    }
}
