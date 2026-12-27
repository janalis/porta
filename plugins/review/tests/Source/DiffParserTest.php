<?php

declare(strict_types=1);

namespace Porta\ReviewPlugin\Tests\Source;

use PHPUnit\Framework\TestCase;
use Porta\DiffPlugin\DiffLine;
use Porta\ReviewPlugin\Model\ChangedFile;
use Porta\ReviewPlugin\Source\DiffParser;
use Porta\Tests\Support\GitBinary;
use Porta\Tests\Support\TempProject;

/** Git's own combined output, on every kind of change it names differently. */
final class DiffParserTest extends TestCase
{
    use GitBinary;

    /** @return array<string, ChangedFile> by path */
    private static function byPath(string $raw): array
    {
        $files = [];
        foreach (DiffParser::parse($raw) as $file) {
            $files[$file->path] = $file;
        }

        return $files;
    }

    public function testEachKindOfChangeIsAFileWithItsOwnPatch(): void
    {
        $this->skipWithoutGit();
        $project = new TempProject(['sp é b/x.txt' => "a\nb\n", 'old.php' => "<?php\n1;\n2;\n3;\n4;\n5;\n", 'mode.sh' => "m\n", 'gone.php' => "<?php\n", 'bin' => "\0\1"]);
        $project->initGit();
        \symlink('mode.sh', $project->path('link'));
        $project->commitAll('one');
        $project->write('sp é b/x.txt', content: "a\nc\nd");
        $project->write('bin', content: "\0\2");
        $project->write('empty', content: '');
        \chmod($project->path('mode.sh'), permissions: 0o755);
        \rename($project->path('old.php'), $project->path('new.php'));
        \unlink($project->path('gone.php'));
        \unlink($project->path('link'));
        $project->write('link', content: "f\n");
        $project->git('add', '-A');

        $files = self::byPath($project->git('diff', ...DiffParser::OPTIONS, ...['HEAD']));

        $this->assertSame(['bin', 'empty', 'gone.php', 'link', 'mode.sh', 'new.php', 'sp é b/x.txt'], \array_keys($files));
        $this->assertSame(['M', 'A', 'D', 'T', 'M', 'R', 'M'], \array_values(\array_map(static fn (ChangedFile $f): string => $f->status, $files)));
        $this->assertSame([2, 1], [$files['sp é b/x.txt']->added, $files['sp é b/x.txt']->deleted], 'the patch after the type change is still the right one');
        $this->assertSame(
            [' a', '-b', '+c', '+d', '\\ No newline at end of file'],
            \array_map(static fn (DiffLine $line): string => $line->origin.$line->text, $files['sp é b/x.txt']->diff->hunks[0]->lines),
            'and nothing trails it',
        );
        $this->assertTrue($files['bin']->diff->isBinary());
        $this->assertSame('old.php', $files['new.php']->oldPath);
        $this->assertNull($files['mode.sh']->oldPath);
        $this->assertSame([], $files['new.php']->diff->hunks);
        $this->assertSame([0, 1], [$files['gone.php']->added, $files['gone.php']->deleted]);
        $this->assertSame([1, 1], [$files['link']->added, $files['link']->deleted], 'a link become a file: both halves, and none of their headers');
        $this->assertCount(2, $files['link']->diff->hunks);
        $this->assertNotSame($files['link']->fingerprint, $files['mode.sh']->fingerprint);
    }

    public function testACommitsHeaderAndAnEmptyAnswerAreNoFiles(): void
    {
        $this->skipWithoutGit();
        $project = new TempProject(['a.php' => "<?php\n"]);
        $project->initGit();
        $project->commitAll('root: :000000 A');

        $shown = $project->git('show', ...DiffParser::OPTIONS, ...['--format=%H%x00%h%x00%s%x00', 'HEAD']);
        $files = DiffParser::parse(\explode("\0", $shown, limit: 4)[3]);

        $this->assertCount(1, $files);
        $this->assertSame(['a.php', 'A', 1], [$files[0]->path, $files[0]->status, $files[0]->added], 'a root commit: all new');
        $this->assertSame([], DiffParser::parse(''));
    }

    public function testAnUnmergedEntryHasNoPatchAndTheNextFileKeepsItsOwn(): void
    {
        $raw = ":100644 000000 abc 0000000 U\0a.php\0:100644 100644 abc def M\0b.php\0\0diff --git a/b.php b/b.php\nindex abc..def 100644\n--- a/b.php\n+++ b/b.php\n@@ -1 +1 @@\n-x\n+y\n";

        $files = self::byPath($raw);

        $this->assertSame([], $files['a.php']->diff->hunks);
        $this->assertSame([1, 1], [$files['b.php']->added, $files['b.php']->deleted]);
    }

    public function testATypeChangeWithAnEmptySideKeepsTheOther(): void
    {
        $raw = ":120000 100644 abc def T\0l\0\0diff --git a/l b/l\ndeleted file mode 120000\n--- a/l\n+++ /dev/null\n@@ -1 +0,0 @@\n-x\ndiff --git a/l b/l\nnew file mode 100644\n";

        $file = DiffParser::parse($raw)[0];

        $this->assertCount(1, $file->diff->hunks);
        $this->assertCount(1, $file->diff->hunks[0]->lines, 'no blank line stands for the empty half');
    }
}
