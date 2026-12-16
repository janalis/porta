<?php

declare(strict_types=1);

namespace Porta\Tests\Unit\Filesystem;

use PHPUnit\Framework\TestCase;
use Porta\Filesystem\ChangeMarks;
use Porta\Tests\Support\TempProject;
use Symfony\Component\Filesystem\Filesystem;

final class ChangeMarksTest extends TestCase
{
    /**
     * Where a path asked at a number is now: each move numbered after it
     * followed, in order — none at or before it, which its own answer is
     * not about — and none at all once removed.
     */
    public function testWhereNowFollowsOnlyTheMovesAfterTheAsk(): void
    {
        $project = new TempProject();
        $marks = new ChangeMarks($project->dir, new Filesystem());
        $marks->moving('a', to: 'b'); // 1
        $marks->moving('b', to: 'c'); // 2
        $marks->moving('x', to: 'y'); // 3
        $marks->moving('c', to: 'd'); // 4
        $marks->moving('r', to: null); // 5

        $this->assertSame('d/f.md', $marks->whereNow('a/f.md', asked: 0), 'each move after it, in order');
        $this->assertSame('d/f.md', $marks->whereNow('b/f.md', asked: 1), 'not the move numbered as it was asked');
        $this->assertSame('b/f.md', $marks->whereNow('b/f.md', asked: 2), 'nor one before');
        $this->assertSame('a', $marks->whereNow('a', asked: 1), 'the first move, numbered as it was asked: not after it');
        $this->assertSame('d', $marks->whereNow('c', asked: 3));
        $this->assertSame('y', $marks->whereNow('x', asked: 2));
        $this->assertSame('x', $marks->whereNow('x', asked: 3), 'the move at the very number asked is not after it');
        $this->assertNull($marks->whereNow('r/f.md', asked: 4), 'removed after');
        $this->assertSame('r/f.md', $marks->whereNow('r/f.md', asked: 5), 'nothing after the last');
        $this->assertSame('r/f.md', $marks->whereNow('r/f.md', asked: 9));
    }
}
