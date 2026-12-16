<?php

declare(strict_types=1);

namespace Porta\Tests\Unit\Filesystem;

use PHPUnit\Framework\TestCase;
use Porta\Filesystem\UnsentWrites;
use Porta\Tests\Support\TempProject;
use Symfony\Component\Filesystem\Exception\IOException;
use Symfony\Component\Filesystem\Filesystem;

/** What was written here and not sent, kept for the next session — and no file once nothing is. */
final class UnsentWritesTest extends TestCase
{
    private const string FILE = '.porta/remote-unsent.json';

    private TempProject $cache;

    protected function setUp(): void
    {
        $this->cache = new TempProject();
    }

    /** Read back once — a name of digits too, whether each is new kept; what is not a path's flag is no path. */
    public function testWhatIsKeptIsReadBackOnce(): void
    {
        $this->unsent()->save(['0' => true, 'docs/a.md' => false]);
        $this->assertFileExists($this->cache->path(self::FILE));

        $again = $this->unsent();
        $this->assertSame(['0' => true, 'docs/a.md' => false], $again->open());
        $this->assertSame(['0', 'docs/a.md'], $again->take());
        $this->assertSame([], $again->take(), 'taken once');

        $this->cache->write(self::FILE, content: '{"a.md": "yes", "b.md": true}');
        $this->assertSame(['b.md' => true], $this->unsent()->open(), 'by hand: only a flag is one');
        $this->cache->write(self::FILE, content: 'not json');
        $this->assertSame([], $this->unsent()->open());
    }

    /** Nothing changed, nothing written; nothing left, no file. */
    public function testOnlyAChangeIsWrittenAndNothingLeftIsNoFile(): void
    {
        $unsent = $this->unsent();
        $unsent->save([]);
        $this->assertFileDoesNotExist($this->cache->path(self::FILE), 'nothing unsent: no file');
        $unsent->save(['a.md' => false]);
        $this->cache->write(self::FILE, content: 'untouched');
        $unsent->save(['a.md' => false]);
        $this->assertSame('untouched', \file_get_contents($this->cache->path(self::FILE)));
        $unsent->save([]);
        $this->assertFileDoesNotExist($this->cache->path(self::FILE));
    }

    /** One that fails is tried again by the next: a save never throws into the loop. */
    public function testAFailedSaveIsTriedAgainByTheNext(): void
    {
        $this->cache->write('.porta', content: 'in the way');
        $unsent = $this->unsent();
        $unsent->save(['a.md' => false]);
        \unlink($this->cache->path('.porta'));
        $unsent->save(['a.md' => false]);
        $this->assertSame(['a.md' => false], $this->unsent()->open());

        $stuck = new class extends Filesystem {
            public bool $stuck = true;

            #[\Override]
            public function remove(string|iterable $files): void
            {
                $this->stuck ? throw new IOException('busy') : parent::remove($files);
            }
        };
        $again = new UnsentWrites($this->cache->dir, $stuck);
        $again->open();
        $again->save([]);
        $this->assertFileExists($this->cache->path(self::FILE));
        $stuck->stuck = false;
        $again->save([]);
        $this->assertFileDoesNotExist($this->cache->path(self::FILE));
    }

    private function unsent(): UnsentWrites
    {
        return new UnsentWrites($this->cache->dir, new Filesystem());
    }
}
