<?php

declare(strict_types=1);

namespace Porta\GitPlugin\Tests\View;

use PHPUnit\Framework\TestCase;
use Porta\GitPlugin\Tests\Support\GitViewRig;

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
        $this->assertSame([$this->project->path('.gitignore'), null], $this->opened[2] ?? null, 'a commit\'s lines are not numbered as the file\'s are now');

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
}
