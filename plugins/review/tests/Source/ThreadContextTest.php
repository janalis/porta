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
use Porta\ReviewPlugin\Model\Side;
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
        $changeset = new Changeset('local', 'x', [new ChangedFile('changed.php', 'M', DiffDocument::parse(''))], live: true);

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

    public function testABinaryFileHasNoLinesToShow(): void
    {
        $bytes = "PNG\n\0\x01\n";
        $project = new TempProject(['logo.png' => $bytes]);
        $on = [self::thread('logo.png', line: 1)];

        $onDisk = ThreadContext::files($project->dir, new Changeset('local', 'x', [], live: true), $on);
        $reviewed = ThreadContext::files($project->dir, new Changeset('pr', 'x', [], commit: 'c', texts: ['logo.png' => \explode("\n", $bytes)]), $on);

        $this->assertSame([[], []], [$onDisk[0]->diff->hunks, $reviewed[0]->diff->hunks]);
    }

    public function testAThreadStandsOnTheLineItsTextIsOnInTheWholeFile(): void
    {
        $lines = \array_map(static fn (int $n): string => 0 === ($n % 10) ? '}' : 'line '.$n, \range(start: 1, end: 60));
        $project = new TempProject(['a.php' => \implode("\n", $lines)."\n"]);
        $at = static fn (Thread $thread): int => ThreadContext::whereTheyAre($project->dir, [$thread])[0]->anchor->line;

        $this->assertSame(41, $at(self::thread('a.php', line: 39, text: '  line 41')), 'moved');
        $this->assertSame(50, $at(self::thread('a.php', line: 50, text: '}')), 'one of many, and where it was');
        $this->assertSame(7, $at(self::thread('a.php', line: 7, text: 'gone')), 'its text is gone');
        $this->assertSame(7, $at(self::thread('a.php', line: 7)), 'no text to go by');
        $old = new Thread('o', new Anchor('a.php', 39, Side::Old, 'line 41'), [new Comment('a', 'b')], resolved: true, outdated: true);
        $this->assertSame($old, ThreadContext::whereTheyAre($project->dir, [$old])[0], 'the old side is not in the working copy');
        $moved = ThreadContext::whereTheyAre($project->dir, [new Thread('n', new Anchor('a.php', 39, lineText: 'line 41'), [new Comment('a', 'b')], resolved: true, outdated: true)])[0];
        $this->assertEquals(new Thread('n', new Anchor('a.php', 41, lineText: 'line 41'), [new Comment('a', 'b')], resolved: true, outdated: true), $moved, 'the same thread otherwise');
    }
}
