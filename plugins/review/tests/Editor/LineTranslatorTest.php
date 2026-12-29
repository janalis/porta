<?php

declare(strict_types=1);

namespace Porta\ReviewPlugin\Tests\Editor;

use PHPUnit\Framework\TestCase;
use Porta\ReviewPlugin\Editor\LineTranslator;

final class LineTranslatorTest extends TestCase
{
    public function testATextIsFoundNearestItsLineTrimmed(): void
    {
        $lines = ['a', '  target', 'b', 'c', 'target  ', 'd'];

        $this->assertSame(2, LineTranslator::byText($lines, line: 2, text: 'target'), 'still where it was');
        $this->assertSame(2, LineTranslator::byText($lines, line: 3, text: 'target'), 'one up beats three down');
        $this->assertSame(5, LineTranslator::byText($lines, line: 5, text: "\ttarget"), 'a re-indent does not lose it');
        $this->assertSame(5, LineTranslator::byText($lines, line: 99, text: 'target'), 'a line past the end still searches back, nearest first');
        $this->assertNull(LineTranslator::byText($lines, line: 3, text: 'gone'));
        $this->assertNull(LineTranslator::byText(\array_fill(start_index: 0, count: 500, value: 'x'), line: 1, text: 'y'), 'nor searches forever');
    }

    public function testTheTextIsFoundOnTheFilesEdgesAndAtTheEdgeOfReach(): void
    {
        $this->assertSame(2, LineTranslator::byText(['t', 't', 't'], line: 2, text: 't'), 'the line itself before either neighbour');
        $this->assertSame(1, LineTranslator::byText(['t', 'x', 't'], line: 2, text: 't'), 'the earlier of two equally near');
        $this->assertSame(1, LineTranslator::byText(['target', 'x', 'x'], line: 3, text: 'target'), 'the first line');
        $this->assertSame(3, LineTranslator::byText(['x', 'x', 'target'], line: 1, text: 'target'), 'the last line');

        $far = \array_fill(start_index: 0, count: 300, value: 'x');
        $far[200] = 'target';
        $this->assertSame(201, LineTranslator::byText($far, line: 1, text: 'target'), 'two hundred lines away is still in reach');
        $this->assertNull(LineTranslator::byText($far, line: 1, text: 'x-not-there'));
        $this->assertNull(LineTranslator::byText(\array_replace($far, [200 => 'x', 201 => 'target']), line: 1, text: 'target'), 'two hundred and one is not');
    }
}
