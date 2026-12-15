<?php

declare(strict_types=1);

namespace Porta\Tests\Unit\Filesystem;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Porta\Filesystem\RemoteFilesystem;
use Porta\Tests\Support\FakeRemoteTransport;
use Porta\Tests\Support\TempProject;
use Symfony\Component\Filesystem\Filesystem;

/**
 * What follows a new file the server refused, or never got, because someone
 * has one at its name: that one was never shown here, so nothing done to the
 * file here is done to it.
 */
final class RemoteRefusedNewFilesTest extends TestCase
{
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

    /**
     * A new file refused because someone has one at its name: theirs was
     * never shown here. Removed, renamed or moved over, it is ours alone
     * that is — and renamed, it is sent by its next save.
     */
    public function testWhatFollowsARefusedNewFileIsNotDoneToTheirs(): void
    {
        $files = $this->files();
        $files->dumpFile($this->cache->path('docs/a.md'), content: 'mine');
        $files->remove($this->cache->path('docs/a.md'));
        $this->assertSame('a', \file_get_contents($this->server->path('docs/a.md')), 'removed');
        $this->assertSame(0, $files->pending());

        $files->dumpFile($this->cache->path('docs/a.md'), content: 'mine');
        $files->rename($this->cache->path('docs/a.md'), $this->cache->path('docs/b.md'));
        $this->assertSame('a', \file_get_contents($this->server->path('docs/a.md')), 'renamed');
        $this->assertSame(1, $files->pending(), 'only here, and said so');
        $files->dumpFile($this->cache->path('docs/b.md'), content: 'mine');
        $this->assertSame('mine', \file_get_contents($this->server->path('docs/b.md')));
        $this->assertSame(0, $files->pending());
    }

    /** Removed, or copied there, while what is sent is on its way: refused, theirs stands. */
    public function testANewFileRemovedBeforeItIsRefusedLeavesTheirs(): void
    {
        foreach (['saved', 'copied'] as $how) {
            $this->setUp();
            $files = $this->files();
            $files->mkdir($this->cache->path('docs'));
            $this->transport->hold = true;
            'saved' === $how
                ? $files->dumpFile($this->cache->path('docs/a.md'), content: 'mine')
                : $files->copy($this->cache->path('other.txt'), $this->cache->path('docs/a.md'));
            $files->remove($this->cache->path('docs/a.md'));
            $this->transport->release();

            $this->assertSame('a', \file_get_contents($this->server->path('docs/a.md')), $how);
        }
    }

    /** Never sent — behind another change as it is removed, or moved first: theirs stands, at each name. */
    public function testANewFileRemovedBeforeItIsSentLeavesTheirs(): void
    {
        foreach ([false, true] as $moved) {
            $this->setUp();
            $files = $this->files();
            $this->transport->hold = true;
            $files->mkdir($this->cache->path('docs')); // in front
            $files->dumpFile($this->cache->path('docs/a.md'), content: 'mine');
            $moved ? $files->rename($this->cache->path('docs/a.md'), $this->cache->path('docs/b.md')) : null;
            $files->remove($this->cache->path($moved ? 'docs/b.md' : 'docs/a.md'));
            $this->transport->release();

            $this->assertSame('a', \file_get_contents($this->server->path('docs/a.md')));
            $this->assertFileDoesNotExist($this->server->path('docs/b.md'));
        }
    }

    /** Landed once it was removed, it is ours: its removal is sent. */
    public function testANewFileThatLandsAsItIsRemovedIsRemovedThere(): void
    {
        foreach ([null, 'other.txt'] as $copied) {
            $this->setUp();
            $files = $this->files();
            $this->transport->hold = true;
            null === $copied
                ? $files->dumpFile($this->cache->path('new.md'), content: 'mine')
                : $files->copy($this->cache->path($copied), $this->cache->path('new.md'));
            $files->remove($this->cache->path('new.md'));
            $this->transport->release();

            $this->assertContains('put new.md', $this->transport->calls);
            $this->assertFileDoesNotExist($this->server->path('new.md'));
        }
    }

    /** Ours landed at a name once says nothing of what someone has there since: a new file there, removed unsent, leaves it. */
    public function testOursOnceThereDoesNotMakeTheNextOneOurs(): void
    {
        foreach (['removed there', 'removal on its way', 'removed by someone'] as $how) {
            $this->setUp();
            $files = $this->files();
            $at = $this->cache->path('new.md');
            $this->transport->hold = 'removal on its way' === $how;
            $files->dumpFile($at, content: 'mine');
            'removed by someone' === $how ? $this->goneThere($files, 'new.md') : $files->remove($at);

            $this->transport->hold = true;
            $files->mkdir($this->cache->path('docs')); // in front
            $files->dumpFile($at, content: 'mine again');
            $files->remove($at);
            while ([] !== $this->transport->held && !\in_array('mkdir docs', $this->transport->calls, strict: true)) {
                \array_shift($this->transport->held)(); // up to what is in front
            }
            $this->assertFileDoesNotExist($this->server->path('new.md'), $how);
            $this->server->write('new.md', content: 'theirs');
            $this->transport->release();

            $this->assertSame('theirs', \file_get_contents($this->server->path('new.md')), $how);
        }
    }

    /** A copy refused because someone has one at its name is renamed here alone. */
    public function testARefusedCopyRenamedLeavesTheirs(): void
    {
        $files = $this->files();
        $files->copy($this->cache->path('other.txt'), $this->cache->path('docs/a.md'));
        $files->rename($this->cache->path('docs/a.md'), $this->cache->path('docs/b.md'));

        $this->assertSame('a', \file_get_contents($this->server->path('docs/a.md')));
        $this->assertFileDoesNotExist($this->server->path('docs/b.md'));
    }

    /** The link lost between its upload and its removal: tried again, the removal is of ours still. */
    public function testARemovalTriedAgainIsOfOursStill(): void
    {
        $files = $this->files();
        $this->transport->hold = true;
        $files->dumpFile($this->cache->path('new.md'), content: 'mine');
        $files->remove($this->cache->path('new.md'));
        $this->transport->down = 'connection lost';
        $this->transport->release();
        $this->assertFileExists($this->server->path('new.md'), 'landed, its removal not');

        $this->transport->down = null;
        $files->reconnect();

        $this->assertFileDoesNotExist($this->server->path('new.md'));
        $this->assertSame(0, $files->pending());
    }

    /** Saved twice, renamed and removed while its first upload is on its way: the second is not a conflict with the first. */
    public function testAnUploadBehindOursIsNoConflictWithIt(): void
    {
        $files = $this->files();
        $this->transport->hold = true;
        $files->dumpFile($this->cache->path('new.md'), content: 'one');
        $files->dumpFile($this->cache->path('new.md'), content: 'two!');
        $files->rename($this->cache->path('new.md'), $this->cache->path('next.md'));
        $files->remove($this->cache->path('next.md'));
        $this->transport->release();

        $this->assertFileDoesNotExist($this->server->path('new.md'));
        $this->assertFileDoesNotExist($this->server->path('next.md'));
        $this->assertSame(0, $files->pending());
    }

    /** A file the server has, saved, renamed and removed before any of it was sent: not taken for a new one. */
    public function testAKnownFileGoneBeforeItsSaveIsSentIsNotNew(): void
    {
        $files = $this->files();
        $files->available($this->cache->path('other.txt'), static fn (): null => null);
        $this->transport->hold = true;
        $files->mkdir($this->cache->path('slow'));
        $files->dumpFile($this->cache->path('other.txt'), content: 'edited');
        $files->rename($this->cache->path('other.txt'), $this->cache->path('next.txt'));
        $files->remove($this->cache->path('next.txt'));
        $this->transport->release();

        $this->assertFileDoesNotExist($this->server->path('other.txt'));
        $this->assertFileDoesNotExist($this->server->path('next.txt'));
        $this->assertSame(0, $files->pending());
    }

    /** Removed, made again and removed again, its first removal still waiting: that one is sent. */
    public function testARemovalWaitingIsSentThoughTheFileIsMadeAgain(): void
    {
        $files = $this->files();
        $this->transport->hold = true;
        $files->dumpFile($this->cache->path('new.md'), content: 'one');
        $files->mkdir($this->cache->path('slow'));
        $files->remove($this->cache->path('new.md'));
        (\array_shift($this->transport->held) ?? static fn (): null => null)(); // landed, the folder on its way
        $files->dumpFile($this->cache->path('new.md'), content: 'two!');
        $files->remove($this->cache->path('new.md'));
        $this->transport->release();

        $this->assertFileDoesNotExist($this->server->path('new.md'));
        $this->assertSame(0, $files->pending());
    }

    /** A file made and removed unsent says nothing of its folder: that is removed. */
    public function testAFolderAFileWasRemovedInUnsentIsRemoved(): void
    {
        $files = $this->files();
        $files->mkdir($this->cache->path('mine'));
        $this->transport->hold = true;
        $files->dumpFile($this->cache->path('other.txt'), content: 'in front');
        $files->dumpFile($this->cache->path('mine/new.md'), content: 'one');
        $files->remove($this->cache->path('mine/new.md'));
        $files->remove($this->cache->path('mine'));
        $this->transport->release();

        $this->assertDirectoryDoesNotExist($this->server->path('mine'));
    }

    /** In a folder kept under its new name, ours landed once there says nothing once a listing of that name lacks it. */
    #[DataProvider('unsentAgain')]
    public function testOursOnceInAKeptFolderDoesNotMakeTheNextOneOurs(\Closure $saveAgain): void
    {
        $files = $this->files();
        $this->server->write('lib/a.md', content: 'theirs a');
        $files->rename($this->cache->path('docs'), $this->cache->path('lib')); // refused: lib is theirs
        $files->dumpFile($this->cache->path('lib/new.md'), content: 'mine');
        new Filesystem()->remove($this->server->path('lib/new.md'));
        $files->listed($this->cache->path('lib'));
        $this->server->write('lib/new.md', content: 'theirs, never shown');

        $saveAgain($this, $files);
        $files->remove($this->cache->path('lib/new.md'));
        $this->transport->release();

        $this->assertSame('theirs, never shown', \file_get_contents($this->server->path('lib/new.md')));
    }

    /** @return iterable<string, array{\Closure(self, RemoteFilesystem): void}> */
    public static function unsentAgain(): iterable
    {
        yield 'refused' => [static function (self $test, RemoteFilesystem $files): void {
            $test->transport->fail['lib/new.md'] = 'Permission denied';
            $files->dumpFile($test->cache->path('lib/new.md'), content: 'mine again');
        }];
        yield 'not sent yet' => [static function (self $test, RemoteFilesystem $files): void {
            $test->transport->hold = true;
            $files->dumpFile($test->cache->path('README.md'), content: 'in front');
            $files->dumpFile($test->cache->path('lib/new.md'), content: 'mine again');
        }];
    }

    /** Saved again over theirs, as the warning says, it is the user's: removed there too. */
    public function testARefusedNewFileSavedOverTheirsIsRemovedThere(): void
    {
        $files = $this->files();
        $files->dumpFile($this->cache->path('docs/a.md'), content: 'mine');
        $files->dumpFile($this->cache->path('docs/a.md'), content: 'mine');
        $this->assertSame('mine', \file_get_contents($this->server->path('docs/a.md')));

        $files->remove($this->cache->path('docs/a.md'));

        $this->assertFileDoesNotExist($this->server->path('docs/a.md'));
    }

    /** "Save again to overwrite" was said of one file: refused its move onto another, the next save does not overwrite that one. */
    #[DataProvider('warnedOf')]
    public function testAWarningIsOfTheFileItNamed(string $from, string $to, string $saved): void
    {
        $this->server->write('src/a.md', content: 'ours a');
        $files = $this->files();
        $files->listed($this->cache->path('src'));
        $files->available($this->cache->path('src/a.md'), static fn (): null => null);
        'src' === $from ? null : $files->mkdir($this->cache->path('lib'));
        $this->server->write('lib/a.md', content: 'theirs a');
        $this->server->write('src/a.md', content: 'changed by someone');
        $files->dumpFile($this->cache->path('src/a.md'), content: 'mine'); // refused, and said
        $this->transport->fail['src lib'] = 'Permission denied';
        $files->rename($this->cache->path($from), $this->cache->path($to));

        $files->dumpFile($this->cache->path($saved), content: 'mine');
        $this->assertSame('theirs a', \file_get_contents($this->server->path($saved)), 'said of this one first');
        $files->dumpFile($this->cache->path($saved), content: 'mine');
        $this->assertSame('mine', \file_get_contents($this->server->path($saved)));
    }

    /** @return iterable<string, array{string, string, string}> */
    public static function warnedOf(): iterable
    {
        yield 'the file moved' => ['src/a.md', 'lib/a.md', 'lib/a.md'];
        yield 'its folder moved' => ['src', 'lib', 'lib/a.md'];
    }

    /** A project whose root was listed — nothing under docs/ yet. */
    private function files(): RemoteFilesystem
    {
        $files = $this->transport->filesystem($this->cache->dir);
        $files->listed($this->cache->dir);

        return $files;
    }

    /** Someone removed $name there, and listings showed it. */
    private function goneThere(RemoteFilesystem $files, string $name): void
    {
        new Filesystem()->remove($this->server->path($name));
        for ($poll = 0; $poll < 6; ++$poll) {
            $files->listed($this->cache->dir);
            $files->poll();
        }
        $this->assertFileDoesNotExist($this->cache->path($name));
    }
}
