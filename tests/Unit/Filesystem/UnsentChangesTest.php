<?php

declare(strict_types=1);

namespace Porta\Tests\Unit\Filesystem;

use PHPUnit\Framework\TestCase;
use Porta\Filesystem\UnsentChanges;
use Porta\Tests\Support\TempProject;
use Symfony\Component\Filesystem\Filesystem;

/** The moves, removals and makes not answered, kept for the next session in order — and no file once none is. */
final class UnsentChangesTest extends TestCase
{
    private const string FILE = '.porta/remote-unsent-changes.jsonl';

    private const array MOVE = ['kind' => 'move', 'path' => '0', 'to' => 'docs/b.md', 'dir' => false, 'over' => ['dir' => false, 'size' => 3, 'mtime' => 7, 'fetched' => true]];
    private const array REMOVE = ['kind' => 'remove', 'path' => 'docs', 'to' => '', 'dir' => true, 'over' => null];
    private const array MAKE = ['kind' => 'make', 'path' => 'new', 'to' => '', 'dir' => true, 'over' => null];

    private TempProject $cache;

    protected function setUp(): void
    {
        $this->cache = new TempProject();
    }

    /** Read back in the order queued — a name of digits too; one answered is not, and none left is no file. */
    public function testWhatIsOnItsWayIsReadBackInOrder(): void
    {
        $changes = $this->changes();
        $changes->queued(5, self::REMOVE);
        $changes->queued(2, self::MOVE);
        $changes->queued(9, self::MAKE);
        $changes->answered(5);
        $changes->answered(4); // none kept at 4: nothing changes

        $this->assertSame([['move', '0', 'docs/b.md', self::MOVE['over'], null], ['make', 'new']], $this->asked());
        $changes->answered(2);
        $changes->answered(9);
        $this->assertFileDoesNotExist($this->cache->path(self::FILE));
    }

    /** Kept by a build before, as one list in order: asked first, once, and gone. */
    public function testWhatABuildBeforeKeptIsAskedFirstOnce(): void
    {
        $this->cache->write('.porta/remote-unsent-changes.json', content: \json_encode([self::REMOVE, ['kind' => 'make', 'path' => '..']], flags: \JSON_THROW_ON_ERROR));
        $this->changes()->queued(1, self::MAKE);

        $this->assertSame([['remove', 'docs', true], ['make', 'new']], $this->asked());
        $this->assertFileDoesNotExist($this->cache->path('.porta/remote-unsent-changes.json'));
        $this->assertSame([], $this->asked());
    }

    /**
     * Asked again, a move of what is still to be sent as new — by the name it
     * has after the moves that follow — is asked as one the server may never
     * have had: with the size of the file here by that name, which its upload
     * had (none here: one no file has). A name used again after its file
     * moved away, or was removed, is another file: what moved there before
     * is the server's.
     */
    public function testAMoveOfWhatTheServerMayNeverHaveHadIsAskedAsSuch(): void
    {
        $changes = $this->changes();
        $this->cache->write('new3.md', content: 'mine!');
        $move = static fn (string $from, string $to): array => ['path' => $from, 'to' => $to] + self::MOVE;
        foreach ([
            $move('new.md', to: 'new2.md'),
            $move('new2.md', to: 'new3.md'),
            $move('a.md', to: 'b.md'),
            $move('b.md', to: 'c.md'),
            ['path' => 'd.md', 'dir' => false] + self::REMOVE,
            $move('x.md', to: 'd.md'),
        ] as $number => $change) {
            $changes->queued($number + 1, $change);
        }

        $this->assertSame(
            [
                ['move',   'new.md',  'new2.md', 5],
                ['move',   'new2.md', 'new3.md', 5],
                ['move',   'a.md',    'b.md',    null],
                ['move',   'b.md',    'c.md',    null],
                ['remove', 'd.md',    false],
                ['move',   'x.md',    'd.md',    null],
            ],
            \array_map(static fn (array $asked): array => [...\array_slice($asked, offset: 0, length: 3), ...\array_slice($asked, offset: 4)], $this->asked('new3.md', 'b.md', 'x.md')),
        );
    }

    /** Kept by the build just before, as lines under the old name: asked first, once. */
    public function testWhatTheBuildJustBeforeKeptAsLinesIsAskedFirstOnce(): void
    {
        $this->cache->write('.porta/remote-unsent-changes.json', content: \implode("\n", [
            \json_encode(['queued' => 1] + self::REMOVE, flags: \JSON_THROW_ON_ERROR),
            \json_encode(['queued' => 2] + self::MAKE, flags: \JSON_THROW_ON_ERROR),
            \json_encode(['answered' => 1], flags: \JSON_THROW_ON_ERROR),
        ]));

        $this->assertSame([['make', 'new']], $this->asked());
        $this->assertFileDoesNotExist($this->cache->path('.porta/remote-unsent-changes.json'));

        $this->cache->write('.porta/remote-unsent-changes.json', content: \json_encode(['queued' => 1] + self::REMOVE, flags: \JSON_THROW_ON_ERROR));
        $this->assertSame([['remove', 'docs', true]], $this->asked(), 'one line alone decodes as an object, not a list');
    }

    /** As the project opens with `.porta/` not writable: what is kept is asked still, and nothing throws. */
    public function testWhatCannotBeRemovedAsItOpensIsAskedStill(): void
    {
        $this->changes()->queued(1, self::MAKE);
        \chmod($this->cache->path('.porta'), permissions: 0o500);

        try {
            $this->assertSame([['make', 'new']], $this->asked());
        } finally {
            \chmod($this->cache->path('.porta'), permissions: 0o755);
        }
    }

    /** Each change a line as it is queued, one more as it is answered: what is added, not the file again. */
    public function testEachChangeIsALineAdded(): void
    {
        $changes = $this->changes();
        foreach (\range(1, end: 3) as $number) {
            $changes->queued($number, self::MAKE);
        }
        $changes->answered(2);

        $this->assertCount(4, (array) \file($this->cache->path(self::FILE)));
    }

    /** Edited by hand: only a change Porta could have written is one — never `..`, nor Porta's own, nor a broken one. */
    public function testOnlyAChangePortaCouldHaveWrittenIsReadBack(): void
    {
        $broken = [
            ['kind' => 'move', 'path' => 'a.md', 'to' => '../out.md', 'dir' => false, 'over' => null],
            ['kind' => 'remove', 'path' => '.porta/session.json', 'to' => '', 'dir' => false, 'over' => null],
            ['kind' => 'remove', 'path' => '../..', 'to' => '', 'dir' => true, 'over' => null],
            ['kind' => 'chmod', 'path' => 'a.md', 'to' => '', 'dir' => false, 'over' => null],
            ['kind' => 'make', 'path' => 7, 'to' => '', 'dir' => true, 'over' => null],
            ['kind' => 'make', 'path' => 'x', 'to' => 7, 'dir' => true, 'over' => null],
            ['kind' => 'make', 'path' => 'x', 'to' => '', 'dir' => 'yes', 'over' => null],
            'not a change',
        ];
        $partial = ['kind' => 'move', 'path' => 'a.md', 'to' => 'b.md', 'over' => ['dir' => false, 'size' => '3', 'mtime' => 7, 'fetched' => true]];
        $lines = \array_map(
            static fn (mixed $line, int $number): string => \json_encode(\is_array($line) ? ['queued' => $number + 1] + $line : $line, flags: \JSON_THROW_ON_ERROR),
            [...$broken, $partial, ['path' => 'x']],
            \range(0, end: 9),
        );
        $this->cache->write(self::FILE, content: \implode("\n", [...$lines, '{"answered": 99}', 'cut sho'])."\n");

        $this->assertSame([['move', 'a.md', 'b.md', null, null]], $this->asked(), 'what it lacks is the default; an over that is not one, none');
        $this->cache->write(self::FILE, content: 'not json');
        $this->assertSame([], $this->asked());
    }

    /** A name JSON cannot hold — not UTF-8 — is not kept; the rest is. Nothing changed, nothing written. */
    public function testANameThatIsNotUtf8LeavesTheRestKept(): void
    {
        $changes = $this->changes();
        $changes->queued(1, ['path' => "caf\xe9"] + self::MAKE);
        $changes->queued(2, ['to' => "caf\xe9"] + self::MOVE);
        $changes->queued(3, self::MAKE);
        $this->assertSame([['make', 'new']], $this->asked());

        $this->cache->write(self::FILE, content: 'untouched');
        $changes->answered(4);
        $this->assertSame('untouched', \file_get_contents($this->cache->path(self::FILE)), 'none kept at 4: not written');
    }

    /** One that fails is tried again by the next: a save never throws into the loop. */
    public function testAFailedSaveIsTriedAgainByTheNext(): void
    {
        $this->cache->write('.porta', content: 'in the way');
        $changes = $this->changes();
        $changes->queued(1, self::MAKE);
        \unlink($this->cache->path('.porta'));
        $changes->queued(2, self::REMOVE);

        $this->assertSame([['make', 'new'], ['remove', 'docs', true]], $this->asked());
    }

    /** Nor does one that cannot remove the file: what is answered is let go at the next save. */
    public function testAFileThatCannotBeRemovedIsRemovedByTheNextSave(): void
    {
        $changes = $this->changes();
        $changes->queued(1, self::MAKE);
        \chmod($this->cache->path('.porta'), permissions: 0o500);

        try {
            $changes->answered(1);
            $this->assertFileExists($this->cache->path(self::FILE), 'not removed: said nowhere, tried again');
        } finally {
            \chmod($this->cache->path('.porta'), permissions: 0o755);
        }
        $changes->queued(2, self::MAKE);
        $this->assertSame([['make', 'new']], $this->asked(), 'written whole: not the one answered');
        $changes->answered(2);

        $this->assertFileDoesNotExist($this->cache->path(self::FILE));
    }

    /**
     * What a session opening now is asked to do again, in order.
     *
     * @return list<list<mixed>>
     */
    private function asked(string ...$new): array
    {
        $asked = [];
        $this->changes()->open(
            static function (string $from, string $to, ?array $over, ?int $size) use (&$asked): void {
                $asked[] = ['move', $from, $to, $over, $size];
            },
            static function (string $path, bool $dir) use (&$asked): void {
                $asked[] = ['remove', $path, $dir];
            },
            static function (string $path) use (&$asked): void {
                $asked[] = ['make', $path];
            },
            \array_values($new),
        );

        return $asked;
    }

    private function changes(): UnsentChanges
    {
        return new UnsentChanges($this->cache->dir, new Filesystem());
    }
}
