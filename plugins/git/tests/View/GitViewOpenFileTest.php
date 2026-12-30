<?php

declare(strict_types=1);

namespace Porta\GitPlugin\Tests\View;

use PHPUnit\Framework\TestCase;
use Porta\Event\GitRemoteCompleted;
use Porta\GitPlugin\Event\GitCommitFileSelected;
use Porta\GitPlugin\Event\GitCommitSelected;
use Porta\GitPlugin\LogEntry;
use Porta\GitPlugin\Tests\Support\GitViewRig;
use Porta\GitPlugin\View\GitViewController;
use Porta\Tests\Support\Probe;

/** Leaving the Git view for the file one of its panes is on. */
final class GitViewOpenFileTest extends TestCase
{
    use GitViewRig;

    /** `o` leaves the view for the file, from the list and from its diff — the working copy's, from a commit's too. */
    public function testOOpensTheFileInTheEditor(): void
    {
        $controller = $this->controller();
        $this->project->write('a.txt', content: "one\ntwo CHANGED\n");
        $file = $this->project->path('a.txt');
        $controller->open();
        $this->await(fn (): bool => \str_contains($this->diffText(), 'CHANGED'));

        $this->changes->handleInput('o');
        $this->assertSame([[$file, null]], $this->opened);
        $this->assertFalse($controller->isOpen(), 'the editor is behind the view');

        $controller->open();
        $this->await(fn (): bool => \str_contains($this->diffText(), 'CHANGED'));
        $this->diffView->handleInput('o');
        $this->assertSame([$file, 2], $this->opened[1] ?? null);

        $controller->open();
        $this->changes->handleInput('2');
        $this->await(fn (): bool => \str_contains($this->diffText(), '@@'), what: 'the commit');
        $this->diffView->handleInput('o');
        $this->await(fn (): bool => 3 === \count($this->opened), what: 'the line to be followed');
        $this->assertSame([$this->project->path('.gitignore'), 1], $this->opened[2]);

        $controller->open();
        $this->history->handleInput('1');
        \unlink($file);
        $this->await(fn (): bool => null !== $this->changes->selectedEntry());
        $this->changes->handleInput("\r");
        $this->assertCount(3, $this->opened, 'a deleted file is nowhere to go');
        $this->assertStringContainsString('This file is not in the project', $this->statusRow($this->statusBar));
        $this->assertTrue($controller->isOpen());
        $controller->close();

        $left = $this->project->write('.porta/left.txt', content: "one\n");
        $controller->openComparison($left, $this->project->write('b.txt', content: "compared\n"), static function (): void {});
        $this->await(fn (): bool => \str_contains($this->diffText(), 'compared'), what: 'the comparison');
        $this->diffView->handleInput('o');
        $this->assertCount(3, $this->opened, 'a comparison is git\'s to end, not to leave');
    }

    /** A commit's lines are numbered as they were: `o` goes to where the line is by now. */
    public function testOFollowsACommitsLineToWhereItIsNow(): void
    {
        $controller = $this->controller();
        $file = $this->project->write('b.txt', content: "one\ntwo\n");
        $this->project->commitAll('b');
        $this->project->write('b.txt', content: "new\nnewer\none\nTWO\n");
        $fromCommit = function (int $down) use ($controller): void {
            $opened = \count($this->opened);
            $controller->open();
            $this->changes->handleInput('2');
            $this->await(fn (): bool => \str_contains($this->diffText(), '+two'), what: 'the commit');
            for ($i = 0; $i < $down; ++$i) {
                $this->diffView->handleInput("\x1b[B");
            }
            $this->diffView->handleInput('o');
            $this->await(fn (): bool => \count($this->opened) > $opened, what: 'the file');
            $this->assertFalse($controller->isOpen());
        };

        $fromCommit(1);
        $this->assertSame([$file, 3], $this->opened[0], 'two lines went in above it');
        $fromCommit(2);
        $this->assertSame([$file, 4], $this->opened[1], 'rewritten since: at what replaced it');

        // Closed before git answered: the editor is left where it is.
        $controller->open();
        $this->changes->handleInput('2');
        $this->await(fn (): bool => \str_contains($this->diffText(), '+two'), what: 'the commit');
        $this->diffView->handleInput('o');
        $controller->close();
        $this->awaitLanes([$this->lane()]);
        $this->assertCount(2, $this->opened);
    }

    /** What the user does after `o` outruns its answer: a slow git must not take them away from it. */
    public function testALateAnswerToOIsNotForAReopenedView(): void
    {
        [$controller, $release] = $this->pressedOOnASlowGit();
        $controller->close();
        $controller->open();
        $release();
        $this->awaitLanes([$this->lane()]);

        $this->assertTrue($controller->isOpen());
        $this->assertSame([], $this->opened);
    }

    /** Until git answers, the pane has the commit before's diff, and `o` is about that one. */
    public function testOFollowsTheCommitWhoseDiffIsOnScreen(): void
    {
        $shim = null;
        $live = null;
        $controller = $this->controller(gitPath: static function () use (&$live): ?string {
            return $live;
        });
        $this->project->write('a.txt', content: "new\none\ntwo\n");
        $this->project->commitAll('second');
        $release = $this->gitHoldingItsCall($shim);
        $controller->open();
        $this->changes->handleInput('2');
        $this->await(fn (): bool => \str_contains($this->diffText(), '+new'), what: 'the newest commit');
        $this->history->selectSha(\trim($this->project->git('rev-parse', 'HEAD~1')));
        $first = $this->history->selectedCommit();
        $this->assertInstanceOf(LogEntry::class, $first);

        $live = $shim;
        $controller->onCommitFileSelected(new GitCommitFileSelected($first, 'a.txt'));
        $live = null;
        $this->diffView->handleInput("\x1b[B");
        $this->diffView->handleInput("\x1b[B");
        $this->diffView->handleInput('o');
        $this->await(fn (): bool => [] !== $this->opened, what: 'the file');
        $release();
        $this->awaitLanes([$this->lane()]);

        $this->assertSame([[$this->project->path('a.txt'), 2]], $this->opened, 'line 2 of the second commit is line 2 still');
    }

    /** Not in the index any more, but still the same file: its lines are where they were. */
    public function testOFollowsALineOfAFileNoLongerTracked(): void
    {
        $controller = $this->controller();
        $this->project->git('config', 'diff.interHunkContext', '3');
        $this->project->git('rm', '--cached', 'a.txt');
        $controller->open();
        $this->changes->handleInput('2');
        $this->await(fn (): bool => \str_contains($this->diffText(), '@@'), what: 'the commit');
        $commit = $this->history->selectedCommit();
        $this->assertInstanceOf(LogEntry::class, $commit);
        $controller->onCommitFileSelected(new GitCommitFileSelected($commit, 'a.txt'));
        $this->await(fn (): bool => \str_contains($this->diffText(), '+two'), what: 'its other file');
        $this->diffView->handleInput("\x1b[B");
        $this->diffView->handleInput("\x1b[B");
        $this->diffView->handleInput('o');
        $this->await(fn (): bool => [] !== $this->opened, what: 'the file');

        $this->assertSame([[$this->project->path('a.txt'), 2]], $this->opened);
    }

    /** Another commit chosen, its files not even listed yet, is already something else to look at. */
    public function testALateAnswerToOIsNotForAnotherCommit(): void
    {
        [$controller, $release] = $this->pressedOOnASlowGit();
        $commit = $this->history->selectedCommit();
        $this->assertInstanceOf(LogEntry::class, $commit);
        $controller->onCommitSelected(new GitCommitSelected($commit));
        $release();
        $this->awaitLanes([$this->lane()]);

        $this->assertTrue($controller->isOpen());
        $this->assertSame([], $this->opened);
    }

    /** Reading on, whitespace out of the way, is staying. */
    public function testALateAnswerToOIsNotForAReaderWhoGoesOn(): void
    {
        [$controller, $release] = $this->pressedOOnASlowGit();
        $this->diffView->handleInput('w');
        $release();
        $this->awaitLanes([$this->lane()]);

        $this->assertTrue($controller->isOpen());
        $this->assertSame([], $this->opened);
    }

    /** A fetch that ends meanwhile reads History again by itself: the user is still waiting for the file. */
    public function testAFetchThatEndsMeanwhileDoesNotStopO(): void
    {
        [$controller, $release] = $this->pressedOOnASlowGit();
        $drawn = Probe::get($controller, property: 'diffGeneration');
        $controller->onRemoteCompleted(new GitRemoteCompleted('fetch', ok: true));
        $this->await(static fn (): bool => $drawn !== Probe::get($controller, property: 'diffGeneration'), what: 'the commit read again');
        $release();
        $this->await(fn (): bool => [] !== $this->opened, what: 'the file');
        $this->assertSame([[$this->project->path('.gitignore'), 1]], $this->opened);
    }

    /** @return array{GitViewController, \Closure(): void} */
    private function pressedOOnASlowGit(): array
    {
        $shim = null;
        $live = null;
        $controller = $this->controller(gitPath: static function () use (&$live): ?string {
            return $live;
        });
        $release = $this->gitHoldingItsCall($shim);
        $controller->open();
        $this->changes->handleInput('2');
        $this->await(fn (): bool => \str_contains($this->diffText(), '@@'), what: 'the commit');
        $live = $shim;
        $this->diffView->handleInput('o');
        $live = null;

        return [$controller, $release];
    }
}
