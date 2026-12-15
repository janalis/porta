<?php

declare(strict_types=1);

namespace Porta\Tests\Unit\Filesystem;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Porta\Filesystem\RemoteFilesystem;
use Porta\Tests\Support\FakeRemoteTransport;
use Porta\Tests\Support\TempProject;

/**
 * A folder made here at a name someone took on the server since it was last
 * listed: a make says yes to a folder that is there, and is refused over a
 * file. What they have there was never shown, so removing the folder here
 * does not remove it — and what is in it is shown once the make lands.
 */
final class RemoteMadeFoldersTest extends TestCase
{
    /** Held for the test's length: dropped, a TempProject deletes its tree. */
    private TempProject $server;
    private TempProject $cache;
    private FakeRemoteTransport $transport;

    protected function setUp(): void
    {
        $this->server = new TempProject(['README.md' => "# hi\n", 'docs/a.md' => 'a']);
        $this->cache = new TempProject();
        $this->transport = new FakeRemoteTransport($this->server->dir);
    }

    /**
     * Their folder there, unseen — a file in it, or only a folder — made
     * here, then removed, at once or each answered as it goes: theirs stands.
     */
    #[DataProvider('heldWithWhatIsTheirs')]
    public function testAFolderMadeOverTheirsUnseenIsNotRemovedWithIt(bool $held, string $theirs): void
    {
        $files = $this->files();
        $this->server->write($theirs, content: 'theirs');
        $this->transport->hold = $held;

        $files->mkdir($this->cache->path('docs/new'));
        $files->remove($this->cache->path('docs/new'));
        $this->transport->hold = false;
        $this->transport->release();
        $this->settle($files);

        $this->assertFileExists($this->server->path($theirs));
    }

    /** @return iterable<string, array{bool, string}> */
    public static function heldWithWhatIsTheirs(): iterable
    {
        foreach (self::answered() as $when => [$held]) {
            yield "a file, {$when}" => [$held, 'docs/new/theirs.md'];
            yield "a folder, {$when}" => [$held, 'docs/new/sub/deep.md'];
        }
    }

    /** Moved before it is listed, the folder made over theirs is theirs still under its new name. */
    public function testAFolderMadeOverTheirsAndMovedIsNotRemovedWithIt(): void
    {
        $files = $this->files();
        $this->server->write('docs/new/theirs.md', content: 'theirs');
        $this->transport->hold = true;

        $files->mkdir($this->cache->path('docs/new'));
        $files->rename($this->cache->path('docs/new'), $this->cache->path('docs/moved'));
        $files->remove($this->cache->path('docs/moved'));
        $this->transport->hold = false;
        $this->transport->release();
        $this->settle($files);

        $this->assertFileExists($this->server->path('docs/moved/theirs.md'));
    }

    /** A listing that could not write one name here did not show it: the folder is not removed with it. */
    public function testAFolderMadeOverTheirsListedInPartIsNotRemovedWithIt(): void
    {
        $files = $this->files();
        $this->server->write('docs/new/x/y.md', content: 'theirs');
        $files->mkdir($this->cache->path('docs/new'));
        \symlink('/nowhere', $this->cache->path('docs/new/x'));
        $this->settle($files);

        $files->remove($this->cache->path('docs/new'));
        $this->settle($files);

        $this->assertFileExists($this->server->path('docs/new/x/y.md'));
    }

    /** Their file at its name, unseen: the make is refused, and the folder never made there is not removed there. */
    #[DataProvider('answered')]
    public function testAFolderWhoseMakeWasRefusedIsNotRemovedThere(bool $held): void
    {
        $files = $this->files();
        $this->server->write('docs/new', content: 'their file');
        $this->transport->fail['docs/new'] = 'File exists';
        $this->transport->hold = $held;

        $files->mkdir($this->cache->path('docs/new'));
        $files->remove($this->cache->path('docs/new'));
        $this->transport->hold = false;
        $this->transport->release();
        $this->settle($files);

        $this->assertSame('their file', \file_get_contents($this->server->path('docs/new')));
    }

    /** @return iterable<string, array{bool}> */
    public static function answered(): iterable
    {
        yield 'each answered as it goes' => [false];
        yield 'both asked before any answer' => [true];
    }

    /** Made over their folder, what is in it is shown once the make lands — then it is theirs to remove, shown. */
    public function testWhatIsInAFolderMadeOverTheirsIsShown(): void
    {
        $files = $this->files();
        $this->server->write('docs/new/theirs.md', content: 'theirs');

        $files->mkdir($this->cache->path('docs/new'));
        $this->settle($files);

        $this->assertFileExists($this->cache->path('docs/new/theirs.md'));
        $files->remove($this->cache->path('docs/new'));
        $this->assertDirectoryDoesNotExist($this->server->path('docs/new'), 'shown: removed as the user asked');
    }

    /** Ours only — empty, or holding what we saved in it — a folder made and removed goes from the server, however quickly. */
    #[DataProvider('answered')]
    public function testAFolderOfOursMadeAndRemovedGoes(bool $held): void
    {
        foreach (['empty', 'with a file of ours'] as $what) {
            $this->setUp();
            $files = $this->files();
            $this->transport->hold = $held;

            $files->mkdir($this->cache->path('docs/new'));
            'empty' === $what ? null : $files->dumpFile($this->cache->path('docs/new/in.md'), content: 'mine');
            $files->remove($this->cache->path('docs/new'));
            $this->transport->hold = false;
            $this->transport->release();
            $this->settle($files);

            $this->assertDirectoryDoesNotExist($this->server->path('docs/new'), $what);
            $this->assertSame(0, $files->pending(), $what);
        }
    }

    /** The root and docs/ listed: what the server has there is known. */
    private function files(): RemoteFilesystem
    {
        $files = $this->transport->filesystem($this->cache->dir);
        $files->listed($this->cache->dir);
        $files->listed($this->cache->path('docs'));

        return $files;
    }

    /** Every answer in, and what polling asks for since. */
    private function settle(RemoteFilesystem $files): void
    {
        for ($poll = 0; $poll < 6; ++$poll) {
            $files->poll();
            $this->transport->release();
        }
    }
}
