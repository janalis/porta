<?php

declare(strict_types=1);

namespace Porta\Tests\Unit\Filesystem;

use PHPUnit\Framework\TestCase;
use Porta\Filesystem\RemoteFilesystem;
use Porta\Tests\Support\FakeRemoteTransport;
use Porta\Tests\Support\TempProject;
use Porta\Workbench\NotificationLog;
use Porta\Workbench\StatusTone;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\Filesystem\Filesystem;

/**
 * A folder the server refuses to list is asked again half a minute later —
 * twice as long each time it is refused again so, up to some eight
 * minutes — and said the first time only: not a card every half minute for
 * a folder the server will never show.
 */
final class RemoteFolderRefusedTest extends TestCase
{
    private TempProject $server;
    private TempProject $cache;
    private FakeRemoteTransport $transport;
    private NotificationLog $log;

    /** What the server says each time docs is asked, while it refuses it. */
    private ?string $refusal = null;

    protected function setUp(): void
    {
        $this->server = new TempProject(['README.md' => "# hi\n", 'docs/a.md' => 'a']);
        $this->cache = new TempProject();
        $this->transport = new FakeRemoteTransport($this->server->dir);
        $this->log = new NotificationLog(new MockClock(), new EventDispatcher());
    }

    public function testAFolderRefusedAgainAndAgainIsAskedLessAndLessAndSaidOnce(): void
    {
        $files = $this->refusing('Access denied');

        $this->assertSame([10, 20, 40, 80, 160, 160], $this->gaps($files, asks: 6), 'twice as long each time, up to sixteen times');
        $this->assertCount(1, $this->log->entries(), 'said once');
        $this->assertDirectoryExists($this->server->path('docs'), 'there all along');
    }

    public function testARefusalThatSaysSomethingElseIsSaidAndAskedHalfAMinuteLater(): void
    {
        $files = $this->refusing('Access denied');
        $this->gaps($files, asks: 3);
        $this->refusal = 'Permission denied';

        $this->assertSame([80, 10], $this->gaps($files, asks: 2), 'the one asked before it waited as before; the next one is the first so');
        $this->assertCount(2, $this->log->entries(), 'said as soon as it says something else');
    }

    public function testAFolderListedOnceIsAskedHalfAMinuteAfterItsNextRefusalAndSaidAgain(): void
    {
        $files = $this->refusing('Access denied');
        $this->gaps($files, asks: 3);
        $this->refusal = null;
        $this->gaps($files, asks: 1); // listed
        $this->refusal = 'Access denied';

        $this->assertSame([1, 10], $this->gaps($files, asks: 2), 'in the rotation, refused: asked again half a minute later');
        $this->assertCount(2, $this->log->entries(), 'said again');
    }

    public function testAFolderRemovedAndMadeAgainHereIsAFirstRefusalAgain(): void
    {
        $files = $this->refusing('Access denied');
        $this->gaps($files, asks: 3);
        $files->remove($this->cache->path('docs'));
        $files->mkdir($this->cache->path('docs'));
        $files->listed($this->cache->path('docs')); // asked once the make is answered

        $this->assertSame([1, 10], $this->gaps($files, asks: 2), 'refused: asked again half a minute later');
        $this->assertCount(2, $this->log->entries(), 'said again');
    }

    public function testAFolderMadeWhereARefusedOneWasMovedFromIsAFirstRefusalAgain(): void
    {
        $files = $this->refusing('Access denied');
        $this->gaps($files, asks: 3);
        $files->rename($this->cache->path('docs'), $this->cache->path('old'));
        $files->mkdir($this->cache->path('docs'));
        $files->listed($this->cache->path('docs')); // asked once the make is answered

        $this->assertSame([1, 10], $this->gaps($files, asks: 2), 'refused: asked again half a minute later');
        $this->assertCount(2, $this->log->entries(), 'said again');
    }

    public function testEachRefusalIsOnTheCellThoughItsCardIsSaidOnce(): void
    {
        $files = $this->refusing('Access denied');
        $files->poll(); // the root listed: a yes since
        $this->assertSame(StatusTone::Subtle, $files->statusCells()[0]->tone, 'the root listed: a yes');

        $this->transport->hold = true;
        $this->transport->calls = [];
        $tones = [];
        $round = 0;
        while (!\in_array('list docs', $this->transport->calls, strict: true)) {
            $this->transport->calls = [];
            $this->transport->fail = ['docs' => 'Access denied'];
            $files->poll();
            $tones = [];
            while ([] !== $this->transport->held) {
                \array_shift($this->transport->held)(); // the link asked about too, as a refusal is
                $tones[] = $files->statusCells()[0]->tone;
            }
            $this->assertLessThan(500, ++$round, 'docs never asked again');
        }

        $this->assertContains(StatusTone::Accent, $tones, 'refused again: on the cell, till the next yes');
        $this->assertCount(1, $this->log->entries(), 'its card said once');
    }

    public function testAFolderTheServerTookAwayAndMadeAgainIsAFirstRefusalAgain(): void
    {
        $files = $this->refusing('Access denied');
        $this->gaps($files, asks: 3);
        $this->refusal = null;
        new Filesystem()->remove($this->server->path('docs'));
        $files->poll(); // the root's listing: docs taken away here
        $this->assertDirectoryDoesNotExist($this->cache->path('docs'));
        $this->server->write('docs/a.md', content: 'a');
        $this->refusal = 'Access denied';
        $files->poll(); // the root's listing: docs here again
        $this->assertDirectoryExists($this->cache->path('docs'));
        $this->transport->fail['docs'] = 'Access denied';
        $files->listed($this->cache->path('docs'));

        $this->assertCount(2, $this->log->entries(), 'said again');
        $this->assertSame([10], $this->gaps($files, asks: 1), 'asked again half a minute later');
    }

    public function testAFolderRefusedAgainAndAgainMovedIsAskedWhereItIsNowWithinHalfAMinute(): void
    {
        $files = $this->refusing('Access denied');
        $this->gaps($files, asks: 4); // its next ask some four minutes away
        $files->rename($this->cache->path('docs'), $this->cache->path('old'));

        $this->assertSame([10, 10], $this->gaps($files, asks: 2, dir: 'old'), 'asked there within half a minute; refused, its count started again');
        $this->assertCount(2, $this->log->entries(), 'said where it is now');
    }

    public function testAFolderTheServerTookAwayKeptHereForTheUsersFileIsAFirstRefusalOnceBack(): void
    {
        $files = $this->refusing('Access denied');
        $this->gaps($files, asks: 3);
        $this->refusal = null;
        \file_put_contents($this->cache->path('docs/mine.txt'), data: 'the user\'s');
        new Filesystem()->remove($this->server->path('docs'));
        $files->poll(); // the root's listing: docs gone there, kept here for the user's
        $this->server->write('docs/a.md', content: 'a');
        $files->poll(); // the root's listing: docs there again
        $this->transport->fail['docs'] = 'Access denied';
        $files->listed($this->cache->path('docs'));

        $this->assertCount(2, $this->log->entries(), 'said again');
    }

    public function testAFolderRemovedOutsidePortaAndMadeAgainIsAFirstRefusalAgain(): void
    {
        $files = $this->refusing('Access denied');
        $this->gaps($files, asks: 3);
        new Filesystem()->remove($this->cache->path('docs')); // in a shell
        $files->poll();
        new Filesystem()->mkdir($this->cache->path('docs'));
        $this->transport->fail['docs'] = 'Access denied';
        $files->listed($this->cache->path('docs'));

        $this->assertCount(2, $this->log->entries(), 'said again');
        $this->assertSame([10], $this->gaps($files, asks: 1), 'asked again half a minute later');
    }

    /** docs listed and refused with $error, every time it is asked from now. */
    private function refusing(string $error): RemoteFilesystem
    {
        $files = $this->transport->filesystem($this->cache->dir, log: $this->log);
        $files->listed($this->cache->dir);
        $files->poll(); // the root, and docs in it
        $this->refusal = $error;
        $this->transport->fail['docs'] = $error;
        $files->listed($this->cache->path('docs')); // refused the first time

        return $files;
    }

    /**
     * How many polls apart $dir is asked $asks times from now.
     *
     * @return list<int>
     */
    private function gaps(RemoteFilesystem $files, int $asks, string $dir = 'docs'): array
    {
        $gaps = [];
        $since = 0;
        while (\count($gaps) < $asks) {
            $this->transport->calls = [];
            $this->transport->fail = \array_filter([$dir => $this->refusal], \is_string(...)); // its next answer
            $files->poll();
            ++$since;
            if (!\in_array('list '.$dir, $this->transport->calls, strict: true)) {
                $this->assertLessThan(500, $since, 'never asked again');

                continue;
            }
            $gaps[] = $since;
            $since = 0;
        }

        return $gaps;
    }
}
