<?php

declare(strict_types=1);

namespace Porta\Tests\Unit\Search;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Porta\Search\GrepPcre;

/** A regex as grep -P is handed it: `\d` and `\D` spelled as /u reads them, behind `(*UCP)`. */
final class GrepPcreTest extends TestCase
{
    /** @return iterable<string, array{string, string}> a regex, and what grep -P is handed */
    public static function handed(): iterable
    {
        foreach ([
            '\d+' => '(*UCP)(*ANYCRLF)\p{Nd}+',
            '\D' => '(*UCP)(*ANYCRLF)\P{Nd}',
            '[\d.]' => '(*UCP)(*ANYCRLF)[\p{Nd}.]',
            '[^\D]' => '(*UCP)(*ANYCRLF)[^\P{Nd}]',
            '\\\\d' => '(*UCP)(*ANYCRLF)\\\\d', // an escaped backslash, then a `d`
            '\Q\d\E\d' => '(*UCP)(*ANYCRLF)\Q\d\E\p{Nd}', // quoted text is text
            '\w\b\s' => '(*UCP)(*ANYCRLF)\w\b\s',
            'a$|b\z' => '(*UCP)(*ANYCRLF)a\Z|b\Z', // a CRLF line's CR is its ending: \Z stops at it, grep's $ does not
            'x(?<=;$)' => '(*UCP)(*ANYCRLF)x(?<=;\Z)', // zero-width: the lookbehind keeps one length
            "(?x)a#b\r\\d" => "(*UCP)(*ANYCRLF)(?x)a#b\r\\p{Nd}", // under (*ANYCRLF) the CR ends the comment
            '[$]\$' => '(*UCP)(*ANYCRLF)[$]\$',
            '\c\d' => '(*UCP)(*ANYCRLF)\c\d', // a control-backslash, then a `d`
            'x(?#\Q)\d' => '(*UCP)(*ANYCRLF)x(?#\Q)\p{Nd}', // a comment's `\Q` is no quote
            '[(?#]\d(x)' => '(*UCP)(*ANYCRLF)[(?#]\p{Nd}(x)', // an `(?#` in brackets is no comment
            '(*MARK:\Q)\d' => '(*UCP)(*ANYCRLF)(*MARK:\Q)\p{Nd}', // a verb's `\Q` is its name
            "(?x)a # \\Q\n\\d" => "(*UCP)(*ANYCRLF)(?x)a # \\Q\n\\p{Nd}", // nor is an (?x) comment's
            '[[:digit:]\d]' => '(*UCP)(*ANYCRLF)[[:digit:]\p{Nd}]',
            '[\Q\d\E\d]' => '(*UCP)(*ANYCRLF)[\Q\d\E\p{Nd}]',
            '[\c\d]' => '(*UCP)(*ANYCRLF)[\c\d]',
            "(*ANYCRLF)(?x)a#b\r\\d" => "(*UCP)(*ANYCRLF)(*ANYCRLF)(?x)a#b\r\\p{Nd}", // the comment ends at the verb's line break
            '(?C"\Q")\d' => '(*UCP)(*ANYCRLF)(?C"\Q")\p{Nd}', // a callout's string is text
            '(?C"x")#\d' => '(*UCP)(*ANYCRLF)(?C"x")#\p{Nd}', // and turns on no (?x)
            '(?C{a}}b})\d' => '(*UCP)(*ANYCRLF)(?C{a}}b})\p{Nd}', // a doubled `}` is in it
        ] as $regex => $handed) {
            yield $regex => [$regex, $handed];
        }
    }

    #[DataProvider('handed')]
    public function testADigitIsUnicodesWhateverPcreGrepLinked(string $regex, string $handed): void
    {
        $this->assertSame($handed, GrepPcre::of($regex));
    }
}
