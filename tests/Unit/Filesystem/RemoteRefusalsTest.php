<?php

declare(strict_types=1);

namespace Porta\Tests\Unit\Filesystem;

use PHPUnit\Framework\TestCase;
use Porta\Tests\Support\FakeRemoteTransport;
use Porta\Tests\Support\TempProject;

/**
 * What the server refused of a file — the upload kept unsent, the next save
 * to overwrite — belongs to the file: a rename carries it, and a remove, or a
 * rename over it, takes it away.
 */
final class RemoteRefusalsTest extends TestCase
{
    /** Held for the test's length: dropped, a TempProject deletes its tree. */
    private TempProject $server;
    private TempProject $cache;
    private FakeRemoteTransport $transport;

    protected function setUp(): void
    {
        $this->server = new TempProject(['README.md' => "# hi\n", 'empty.txt' => '']);
        $this->cache = new TempProject();
        $this->transport = new FakeRemoteTransport($this->server->dir);
    }

    public function testWhatWasRefusedFollowsARenameAndGoesWithARemove(): void
    {
        $files = $this->transport->filesystem($this->cache->dir);
        $files->listed($this->cache->dir);
        $files->available($this->cache->path('README.md'), static fn (): null => null);
        $this->server->write('README.md', content: "# someone else, longer\n");
        $files->dumpFile($this->cache->path('README.md'), content: 'mine');

        $files->rename($this->cache->path('README.md'), $this->cache->path('READ.md'));
        $files->dumpFile($this->cache->path('READ.md'), content: 'mine, again');

        $this->assertSame('mine, again', \file_get_contents($this->server->path('READ.md')), 'saved again, under its new name: overwritten');
        $this->assertSame('⇅ example.org', $files->statusCells()[0]->text, 'nothing left unsent');

        $this->server->write('READ.md', content: "# theirs again, longer\n");
        $files->dumpFile($this->cache->path('READ.md'), content: 'refused');
        $this->assertSame('⇅ example.org ⇡1', $files->statusCells()[0]->text);
        $files->remove($this->cache->path('READ.md'));

        $this->assertSame('⇅ example.org', $files->statusCells()[0]->text, 'removed: what was refused of it went too');
        $this->assertFileDoesNotExist($this->server->path('READ.md'));
        // Made again on the server, fetched, then changed there: a save over it is a conflict again.
        $this->server->write('READ.md', content: 'made again there');
        $files->poll();
        $files->available($this->cache->path('READ.md'), static fn (): null => null);
        $this->server->write('READ.md', content: 'and changed there, longer');
        $files->dumpFile($this->cache->path('READ.md'), content: 'mine, new');
        $this->assertSame('and changed there, longer', \file_get_contents($this->server->path('READ.md')), 'not the old file\'s overwrite');
    }

    public function testWhatWasRefusedAtATargetGoesWhenARenameReplacesIt(): void
    {
        $files = $this->transport->filesystem($this->cache->dir);
        $files->listed($this->cache->dir);
        $files->available($this->cache->path('README.md'), static fn (): null => null);
        $this->server->write('README.md', content: "# someone else, longer\n");
        $files->dumpFile($this->cache->path('README.md'), content: 'mine'); // refused: unsent, the next save forced
        $this->assertSame('⇅ example.org ⇡1', $files->statusCells()[0]->text);

        $files->rename($this->cache->path('empty.txt'), $this->cache->path('README.md'), overwrite: true);

        $this->assertSame('⇅ example.org', $files->statusCells()[0]->text, 'what was refused there is not what is there now');
        $this->server->write('README.md', content: 'changed there since, longer');
        $files->dumpFile($this->cache->path('README.md'), content: 'mine, over the empty one');
        $this->assertSame('changed there since, longer', \file_get_contents($this->server->path('README.md')), 'a conflict again, not the old overwrite');
    }

    public function testAConflictFoundAfterItsFileWentIsNotKept(): void
    {
        $files = $this->transport->filesystem($this->cache->dir);
        $files->listed($this->cache->dir);
        $files->available($this->cache->path('README.md'), static fn (): null => null);
        $this->server->write('README.md', content: "# someone else, longer\n");
        $this->transport->hold = true;
        $files->dumpFile($this->cache->path('README.md'), content: 'mine');
        \array_shift($this->transport->held)(); // refused as a conflict: the server's copy is looked at
        $files->remove($this->cache->path('README.md')); // while it is

        $this->transport->release();

        $this->assertSame('⇅ example.org', $files->statusCells()[0]->text, 'nothing kept under a path that is gone');
        $this->assertFileDoesNotExist($this->server->path('README.md'), 'and its remove went');
    }

    public function testARenameRefusedAfterItsTargetWentIsNotKept(): void
    {
        $files = $this->transport->filesystem($this->cache->dir);
        $files->listed($this->cache->dir);
        $this->transport->hold = true;
        $this->transport->fail['empty.txt moved.txt'] = 'permission denied';
        $files->rename($this->cache->path('empty.txt'), $this->cache->path('moved.txt'));
        $files->remove($this->cache->path('moved.txt'));

        $this->transport->release();

        $this->assertSame('⇅ example.org', $files->statusCells()[0]->text, 'said, not kept under a path that is gone');
    }

    public function testASaveAfterAMoveOverItsFileGoesAfterTheMove(): void
    {
        $files = $this->transport->filesystem($this->cache->dir);
        $files->listed($this->cache->dir);
        $files->available($this->cache->path('README.md'), static fn (): null => null);
        $this->transport->hold = true;
        $files->mkdir($this->cache->path('docs')); // something ahead in the queue
        $files->dumpFile($this->cache->path('README.md'), content: 'one');
        $files->rename($this->cache->path('empty.txt'), $this->cache->path('README.md'), overwrite: true);
        $files->dumpFile($this->cache->path('README.md'), content: 'new');

        while ([] !== $this->transport->held) {
            $this->transport->release();
        }

        $this->assertSame('new', \file_get_contents($this->server->path('README.md')), 'the last save is the last word');
    }

    public function testACopyOverAFileTakesWhatWasRefusedThereAway(): void
    {
        $files = $this->transport->filesystem($this->cache->dir);
        $files->listed($this->cache->dir);
        $files->available($this->cache->path('README.md'), static fn (): null => null);
        $this->server->write('README.md', content: "# someone else, longer\n");
        $files->dumpFile($this->cache->path('README.md'), content: 'mine'); // refused: unsent, the next save forced
        $this->server->write('README.md', content: 'changed there again, longer');

        $files->copy($this->cache->path('empty.txt'), $this->cache->path('README.md'));

        $this->assertSame('changed there again, longer', \file_get_contents($this->server->path('README.md')), 'a conflict again, not the old overwrite');
    }
}
