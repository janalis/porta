<?php

declare(strict_types=1);

namespace Porta\Tests\Unit\Search;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Porta\Search\TypedLineBreaks;

/** A regex on one line, as grep is handed it, or none when a break in it is text. */
final class TypedLineBreaksTest extends TestCase
{
    /** @return iterable<string, array{string, ?string}> a regex, and it on one line (null: it spans lines) */
    public static function lines(): iterable
    {
        foreach ([
            'a|b' => 'a|b',
            "a\nb" => null,
            "(?x)^use\n  \\s+A" => '(?x)^use   \s+A', // layout: a space
            "(?x)^use # imports\nx" => '(?x)^use  x', // a comment dropped: a space would carry it on
            "(?x)a#c\n\\d" => '(?x)a \d',
            "(?x)a\\\nb" => null, // an escaped break is text
            "(?x)[a\n]" => null, // under (?x), a break in brackets is text
            "(?xx)[a\n]" => '(?xx)[a ]', // under (?xx), layout
            "(?x)\\Qa\nb\\E" => null, // quoted
            "(?x)a(?-x)\nb" => null, // layout turned off
            "a(?#c\nd)b" => 'ab',
            'a(?#c)b' => 'a(?#c)b', // no break: handed as typed
            "a#b(?x)\n" => 'a#b(?x) ', // a `#` before (?x) is text
            "(?x)a(*MARK:x\ny)b" => '(?x)a(*MARK:x y)b', // a verb's name matches nothing
            "(?x)a(?C\"x\ny\")b" => '(?x)a(?C"x y")b',
            "(*CR)(?x)a#c\nd\rb" => "(*CR)(?x)a\rb", // under (*CR) the comment runs past the LF to the CR: dropped whole
        ] as $regex => $line) {
            yield \json_encode($regex, \JSON_THROW_ON_ERROR) => [$regex, $line];
        }
    }

    #[DataProvider('lines')]
    public function testARegexIsOnOneLineUnlessABreakInItIsText(string $regex, ?string $line): void
    {
        $this->assertSame($line, TypedLineBreaks::oneLine($regex));
    }
}
