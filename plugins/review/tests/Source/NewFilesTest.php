<?php

declare(strict_types=1);

namespace Porta\ReviewPlugin\Tests\Source;

use PHPUnit\Framework\TestCase;
use Porta\DiffPlugin\DiffLine;
use Porta\ReviewPlugin\Model\ChangedFile;
use Porta\ReviewPlugin\Source\NewFiles;
use Porta\Tests\Support\TempProject;

final class NewFilesTest extends TestCase
{
    public function testAnUntrackedFileIsAllAdditions(): void
    {
        $project = new TempProject(['a.php' => "<?php\n1;\n", 'b.php' => 'x', 'empty' => '', 'bin' => "a\0b", '.porta/session.json' => '{}']);
        \symlink('/etc/hosts', $project->path('link'));

        $files = new NewFiles($project->dir)->read(['a.php', 'b.php', 'empty', 'bin', 'link', '.porta/session.json', 'gone', '']);

        $this->assertSame(['a.php', 'b.php', 'empty', 'bin', 'link', 'gone'], \array_map(static fn (ChangedFile $f): string => $f->path, $files), 'Porta\'s own files are no change');
        $lines = static fn (ChangedFile $file): array => \array_map(static fn (DiffLine $l): string => $l->origin.$l->text.':'.$l->newNo, $file->diff->hunks[0]->lines);
        $this->assertSame(['+<?php:1', '+1;:2'], $lines($files[0]));
        $this->assertSame(['+x:1', '\\ No newline at end of file:'], $lines($files[1]));
        $this->assertSame([], $files[2]->diff->hunks);
        $this->assertTrue($files[3]->diff->isBinary());
        $this->assertSame(['+/etc/hosts:1', '\\ No newline at end of file:'], $lines($files[4]), 'a link is where it points, never what is there');
        $this->assertSame([], $files[5]->diff->hunks, 'gone since git listed it');
        $this->assertSame('A', $files[0]->status);
        $this->assertNotSame($files[0]->fingerprint, $files[1]->fingerprint);
    }

    public function testAFileTooLargeOrPastTheBudgetIsListedWithoutItsContent(): void
    {
        $project = new TempProject(['large' => \str_repeat('x', times: (1024 * 1024) + 1), 'a' => \str_repeat("a\n", times: 30), 'b' => \str_repeat("b\n", times: 30), 'c' => "c\n"]);

        $files = new NewFiles($project->dir, budget: 100)->read(['large', 'a', 'b', 'c']);

        $this->assertSame([true, false, true, false], \array_map(static fn (ChangedFile $f): bool => $f->omitted, $files), 'b does not fit in what a left, c does');
        $this->assertSame([0, 30, 0, 1], \array_map(static fn (ChangedFile $f): int => $f->added, $files));
        $this->assertTrue(new NewFiles($project->dir)->read(['large'])[0]->omitted, 'over what one file may be, whatever the budget');
        $this->assertNotSame('', $files[0]->fingerprint);
    }
}
