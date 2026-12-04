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
            '\d+' => '(*UCP)\p{Nd}+',
            '\D' => '(*UCP)(?:(?!\r\z)\P{Nd})',
            '[\d.]' => '(*UCP)(?:(?!\r\z)[\p{Nd}.])',
            '[^\D]' => '(*UCP)(?:(?!\r\z)[^\P{Nd}])',
            '\\\\d' => '(*UCP)\\\\d', // an escaped backslash, then a `d`
            '\Q\d\E\d' => '(*UCP)\Q\d\E\p{Nd}', // quoted text is text
            '\w\b\s' => '(*UCP)\w\b(?:(?!\r\z)\s)', // an atom that can take a CR is kept off the last one
            '\N\W\v\R\H\X\C' => '(*UCP)(?:(?!\r\z)\N)(?:(?!\r\z)\W)(?:(?!\r\z)\v)(?:(?!\r\z)\R)(?:(?!\r\z)\H)(?:(?!\r\z)\X)(?:(?!\r\z)\C)',
            'foo(?!.)' => '(*UCP)foo(?!(?:(?!\r\z).))',
            'a$|b\z|c\Z' => '(*UCP)a(?=\r?\z)|b(?=\r?\z)|c(?=\r?\z)', // a CRLF line's CR is its ending
            '(*LF)a$' => '(*UCP)(*LF)a(?=\r?\z)', // whatever the newline verb
            'x(?<=;$)' => '(*UCP)x(?<=;(?=\r?\z))', // zero-width: the lookbehind keeps one length
            "(?x)a#b\r\\d" => "(*UCP)(?x)a#b\r\\d", // a CR ends no comment under LF, in grep as in the panel
            '[$]\$' => '(*UCP)(?:(?!\r\z)[$])\$',
            '\c\d' => '(*UCP)\c\d', // a control-backslash, then a `d`
            'x(?#\Q)\d' => '(*UCP)x(?#\Q)\p{Nd}', // a comment's `\Q` is no quote
            '[(?#]\d(x)' => '(*UCP)(?:(?!\r\z)[(?#])\p{Nd}(x)', // an `(?#` in brackets is no comment
            '(*MARK:\Q)\d' => '(*UCP)(*MARK:\Q)\p{Nd}', // a verb's `\Q` is its name
            "(?x)a # \\Q\n\\d" => "(*UCP)(?x)a # \\Q\n\\p{Nd}", // nor is an (?x) comment's
            '[[:digit:]\d]' => '(*UCP)(?:(?!\r\z)[[:digit:]\p{Nd}])',
            '[\Q\d\E\d]' => '(*UCP)(?:(?!\r\z)[\Q\d\E\p{Nd}])',
            '[\c\d]' => '(*UCP)(?:(?!\r\z)[\c\d])',
            "(*ANYCRLF)(?x)a#b\r\\d" => "(*UCP)(*ANYCRLF)(?x)a#b\r\\p{Nd}", // the comment ends at the verb's line break
            '(?C"\Q")\d' => '(*UCP)(?C"\Q")\p{Nd}', // a callout's string is text
            '(?C"x")#\d' => '(*UCP)(?C"x")#\p{Nd}', // and turns on no (?x)
            '(?C{a}}b})\d' => '(*UCP)(?C{a}}b})\p{Nd}', // a doubled `}` is in it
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
