<?php

declare(strict_types=1);

namespace Porta\Tests\Unit\Search;

use PHPUnit\Framework\TestCase;
use Porta\Search\PcreReading;

/** A regex read as PCRE reads it, piece by piece. */
final class PcreReadingTest extends TestCase
{
    /** A verb is one piece, its name holding a digit or a count too: split, its `(` was read as a group's. */
    public function testAVerbIsOnePiece(): void
    {
        $this->assertSame(
            ['(*UTF8)', '(*LIMIT_MATCH=10)', '(*UTF16)', '(*:m1)', '(*MARK:a)', 'x'],
            \array_column(\iterator_to_array(PcreReading::pieces('(*UTF8)(*LIMIT_MATCH=10)(*UTF16)(*:m1)(*MARK:a)x'), preserve_keys: false), column_key: 0),
        );
    }

    /** Caseless as PCRE scopes it (an option setting reads as it leaves things): from the start when asked, `(?i)` to its group's end, `(?i:` inside, `(?-i)` and `(?^)` off. */
    public function testCaselessIsScopedAsPcreScopesIt(): void
    {
        // @mago-expect lint:no-boolean-flag-parameter -- whether the pattern starts caseless is what the rows vary
        $caseless = static fn (string $pattern, bool $from = false): string => \implode('', \array_map(
            static fn (array $piece): string => $piece[4] ? \strtoupper($piece[0]) : $piece[0],
            \iterator_to_array(PcreReading::pieces($pattern, $from), preserve_keys: false),
        ));

        $this->assertSame('a(?I)B(C)D', $caseless('a(?i)b(c)d'));
        $this->assertSame('a((?I)B)c', $caseless('a((?i)b)c'));
        $this->assertSame('a(?I:B)c', $caseless('a(?i:b)c'));
        $this->assertSame('A(?-i)b(?I)C', $caseless('a(?-i)b(?i)c', from: true));
        $this->assertSame('A(?^)b(?^I)C', $caseless('a(?^)b(?^i)c', from: true));
        $this->assertSame('a(?x)b(?I)C', $caseless('a(?x)b(?i)c'), 'another option leaves it');
    }
}
