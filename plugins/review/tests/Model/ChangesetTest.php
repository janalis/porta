<?php

declare(strict_types=1);

namespace Porta\ReviewPlugin\Tests\Model;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Porta\DiffPlugin\DiffDocument;
use Porta\ReviewPlugin\Model\Anchor;
use Porta\ReviewPlugin\Model\ChangedFile;
use Porta\ReviewPlugin\Model\Changeset;
use Porta\ReviewPlugin\Model\Comment;
use Porta\ReviewPlugin\Model\FileGroup;
use Porta\ReviewPlugin\Model\Side;
use Porta\ReviewPlugin\Model\Target;
use Porta\ReviewPlugin\Model\TargetKind;
use Porta\ReviewPlugin\Model\Thread;

final class ChangesetTest extends TestCase
{
    /** @return iterable<string, array{string, FileGroup}> */
    public static function paths(): iterable
    {
        yield 'code' => ['src/Cart.php', FileGroup::Production];
        yield 'an upper-case extension' => ['src/Main.JS', FileGroup::Production];
        yield 'a tests directory' => ['tests/fixtures.php', FileGroup::Tests];
        yield 'a tests directory below' => ['plugins/git/tests/data.json', FileGroup::Tests];
        yield 'a test beside its code' => ['src/CartTest.php', FileGroup::Tests];
        yield 'a javascript test' => ['src/cart.test.ts', FileGroup::Tests];
        yield 'a go test' => ['cart_test.go', FileGroup::Tests];
        yield 'a scenario' => ['doc/cart.feature', FileGroup::Tests];
        yield 'a name that only starts like one' => ['src/Testing/Latest.php', FileGroup::Production];
        yield 'documentation' => ['README.md', FileGroup::Other];
        yield 'no extension' => ['Makefile', FileGroup::Other];
    }

    #[DataProvider('paths')]
    public function testAFilesGroupIsReadOffItsPath(string $path, FileGroup $group): void
    {
        $this->assertSame($group, FileGroup::of($path));
    }

    public function testFilesReadProductionFirstAndAddUpByGroup(): void
    {
        $diff = DiffDocument::parse("@@ -1,2 +1,3 @@\n-a\n+b\n+c\n d\n");
        $changeset = new Changeset('k', 't', \array_map(static fn (string $path): ChangedFile => new ChangedFile($path, 'M', $diff), ['b.md', 'tests/a.php', 'src/z.php', 'src/a.php']));

        $this->assertSame(['src/a.php', 'src/z.php', 'tests/a.php', 'b.md'], \array_map(static fn (ChangedFile $f): string => $f->path, $changeset->files));
        $this->assertSame([8, 4], $changeset->totals());
        $this->assertSame([4, 2], $changeset->totals(FileGroup::Production));
        $this->assertSame([2, 1], $changeset->totals(FileGroup::Tests));
        $this->assertSame('b.md', $changeset->file('b.md')?->path);
        $this->assertNull($changeset->file('none'));
    }

    public function testATargetSurvivesTheTripThroughTheEnvironmentAndNothingElseDoes(): void
    {
        foreach ([
            new Target(),
            new Target(TargetKind::Branch, 'feature/a:b'),
            new Target(TargetKind::Commit, 'abc'),
            new Target(TargetKind::Pull, '42'),
            new Target(TargetKind::Local, 'x'),
        ] as $target) {
            $this->assertEquals($target, Target::parse((string) $target));
        }
        foreach (['', 'nope:x', 'branch:', 'branch:--output=x', 'pull:x', 'pull:'] as $text) {
            $this->assertNull(Target::parse($text), $text);
        }
        $this->assertSame([false, true, true, true, false], \array_map(static fn (TargetKind $kind): bool => new Target($kind, '1')->isRange(), TargetKind::cases()));
    }

    /** GitLab names a removed line of a renamed file by the name the file had. */
    public function testAThreadOnARenamedFilesOldSideIsThatFiles(): void
    {
        $empty = DiffDocument::parse('');
        $changeset = new Changeset('k', 't', [new ChangedFile('new.php', 'R', $empty, oldPath: 'old.php'), new ChangedFile('9', 'M', $empty)]);
        $thread = static fn (string $id, string $path, Side $side): Thread => new Thread($id, new Anchor($path, 1, $side), [new Comment('a', 'b')]);

        $by = $changeset->byFile([
            $thread('was', path: 'old.php', side: Side::Old),
            $thread('is', path: 'new.php', side: Side::New),
            $thread('other', path: 'old.php', side: Side::New),
            $thread('nine', path: '9', side: Side::New),
        ]);

        $this->assertSame(
            ['new.php' => ['was', 'is'], 9 => ['nine']],
            \array_map(static fn (array $on): array => \array_map(static fn (Thread $t): string => $t->id, $on), $by),
            'a new line of old.php is another file\'s',
        );
    }
}
