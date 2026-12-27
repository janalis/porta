<?php

declare(strict_types=1);

namespace Porta\ReviewPlugin\Tests\Source;

use PHPUnit\Framework\TestCase;
use Porta\DiffPlugin\DiffDocument;
use Porta\DiffPlugin\DiffHunk;
use Porta\ReviewPlugin\Model\Anchor;
use Porta\ReviewPlugin\Model\ChangedFile;
use Porta\ReviewPlugin\Model\Changeset;
use Porta\ReviewPlugin\Model\Comment;
use Porta\ReviewPlugin\Model\Thread;
use Porta\ReviewPlugin\Source\ThreadContext;
use Porta\Tests\Support\TempProject;

final class ThreadContextTest extends TestCase
{
    private static function thread(string $path, int $line, ?string $text = null): Thread
    {
        return new Thread($path.$line, new Anchor($path, $line, lineText: $text), [new Comment('a', 'b')]);
    }

    public function testTheLinesAroundEachConversationOfAnUntouchedFile(): void
    {
        $lines = \array_map(static fn (int $n): string => 'line '.$n, \range(start: 1, end: 60));
        $project = new TempProject(['a.php' => \implode("\n", $lines)."\n", '7' => "one\n", 'changed.php' => "x\n"]);
        // Really there, so it is the refusal that hides it and not its absence.
        $elsewhere = new TempProject(['notes' => "s\n"]);
        $outside = '../'.\basename($elsewhere->dir).'/notes';
        $this->assertFileExists($project->dir.'/'.$outside);
        $changeset = new Changeset('local', 'x', [new ChangedFile('changed.php', 'M', DiffDocument::parse(''))]);

        $files = ThreadContext::files($project->dir, $changeset, [
            self::thread('a.php', line: 3),
            self::thread('a.php', line: 14),
            self::thread('a.php', line: 30, text: 'line 40'),
            self::thread('7', line: 1),
            self::thread('changed.php', line: 1),
            self::thread('gone.php', line: 4),
            self::thread($outside, line: 1),
        ]);

        $this->assertSame(['a.php', '7', 'gone.php', $outside], \array_map(static fn (ChangedFile $f): string => $f->path, $files), 'not the one the changeset holds');
        $spans = static fn (ChangedFile $file): array => \array_map(static fn (DiffHunk $h): array => [$h->oldStart, $h->newStart, \count($h->lines)], $file->diff->hunks);
        $this->assertSame([[1, 1, 19], [35, 35, 11]], $spans($files[0]), 'the first two touch and are one; the third is found by its text');
        $this->assertSame('line 1', $files[0]->diff->hunks[0]->lines[0]->text);
        $this->assertSame([[1, 1, 1]], $spans($files[1]));
        $this->assertSame([], $spans($files[2]));
        $this->assertSame([], $spans($files[3]), 'nothing outside the project is read');
        $this->assertSame([ChangedFile::UNCHANGED, 0, 0], [$files[0]->status, $files[0]->added, $files[0]->deleted]);
        $this->assertCount(5, $changeset->with($files)->files);
        $this->assertSame($changeset, $changeset->with([]));
    }
}
