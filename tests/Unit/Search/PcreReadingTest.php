<?php

declare(strict_types=1);

namespace Porta\Tests\Unit\Search;

use PHPUnit\Framework\TestCase;
use Porta\Search\PcreReading;

/** A regex read as PCRE reads it, piece by piece. */
final class PcreReadingTest extends TestCase
{
    /** A verb is one piece, its name holding a digit too: `(*UTF8)` split, `(` read as a group's. */
    public function testAVerbIsOnePiece(): void
    {
        $this->assertSame(
            ['(*UTF8)', '(*UTF16)', '(*:m1)', '(*MARK:a)', 'x'],
            \array_column(\iterator_to_array(PcreReading::pieces('(*UTF8)(*UTF16)(*:m1)(*MARK:a)x'), preserve_keys: false), column_key: 0),
        );
    }
}
