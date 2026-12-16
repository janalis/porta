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
    private const string FILE = '.porta/remote-unsent.jsonl';

    private TempProject $cache;

    protected function setUp(): void
    {
        $this->cache = new TempProject();
    }

    /** Read back — a name of digits too, whether each is new kept; what is not a path's flag is no path. */
    public function testWhatIsKeptIsReadBack(): void
    {
        $this->unsent()->save(['0' => true, 'docs/a.md' => false]);
        $this->assertFileExists($this->cache->path(self::FILE));

        $again = $this->unsent();
        $this->assertSame(['0' => true, 'docs/a.md' => false], $again->open());

        $lines = [
            '{"path": "a.md", "new": "yes"}',
            '{"path": "b.md", "new": true}',
            '{"path": "../out.md", "new": false}',
            '{"path": "docs/../../out.md", "new": false}',
            '{"path": ".porta/session.json", "new": false}',
            '{"path": "/etc/hosts", "new": false}',
            '{"path": "c.md", "new": true}',
            'not json',
            '{"path": "c.md"}',
            '{"new": true}',
        ];
        $this->cache->write(self::FILE, content: \implode("\n", $lines)."\n");
        $this->assertSame(['b.md' => true], $this->unsent()->open(), 'by hand: only a flag of a name the server could have is one; gone, none');
        $this->assertSame('{"path":"b.md","new":true}'."\n", \file_get_contents($this->cache->path(self::FILE)), 'written whole as it opens');
        $this->cache->write(self::FILE, content: 'not json');
        $this->assertSame([], $this->unsent()->open());
    }

    /** Kept by a build before, as one object: read once, kept on as lines, and gone. */
    public function testWhatABuildBeforeKeptIsReadOnce(): void
    {
        $this->cache->write('.porta/remote-unsent.json', content: '{"a.md": true, "../out.md": false}');
        $this->cache->write(self::FILE, content: '{"path": "b.md", "new": false}'."\n");

        $this->assertSame(['a.md' => true, 'b.md' => false], $this->unsent()->open());
        $this->assertFileDoesNotExist($this->cache->path('.porta/remote-unsent.json'));
        $this->assertSame(['a.md' => true, 'b.md' => false], $this->unsent()->open());
    }

    /** Kept by the build just before, as lines under the old name — two, or one alone, which decodes as an object too. */
    public function testWhatTheBuildJustBeforeKeptAsLinesIsReadOnce(): void
    {
        $this->cache->write('.porta/remote-unsent.json', content: '{"path": "a.md", "new": true}'."\n".'{"path": "b.md", "new": false}'."\n");
        $this->assertSame(['a.md' => true, 'b.md' => false], $this->unsent()->open());
        $this->assertFileDoesNotExist($this->cache->path('.porta/remote-unsent.json'));

        $this->cache->write('.porta/remote-unsent.json', content: '{"path": "docs/a.md", "new": false}'."\n");
        $this->assertSame(['docs/a.md' => false, 'a.md' => true, 'b.md' => false], $this->unsent()->open());
    }

    /** What changed is a line added — set, or gone — not the file again. */
    public function testWhatChangedIsALineAdded(): void
    {
        $unsent = $this->unsent();
        $unsent->save(['a.md' => true]);
        $unsent->save(['a.md' => true, 'b.md' => false]);
        $unsent->save(['a.md' => false, 'b.md' => false]);
        $unsent->save(['a.md' => false]);

        $this->assertSame(
            ['{"path":"a.md","new":true}', '{"path":"b.md","new":false}', '{"path":"a.md","new":false}', '{"path":"b.md"}'],
            \file($this->cache->path(self::FILE), \FILE_IGNORE_NEW_LINES),
        );
        $this->assertSame(['a.md' => false], $this->unsent()->open());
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

    /** A name JSON cannot hold — not UTF-8 — is not kept; the rest is. */
    public function testANameThatIsNotUtf8LeavesTheRestKept(): void
    {
        $this->unsent()->save(["caf\xe9.txt" => false, 'docs/a.md' => false]);

        $this->assertSame(['docs/a.md' => false], $this->unsent()->open());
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
