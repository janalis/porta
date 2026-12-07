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
            '\d+' => '(*UCP)(*NO_AUTO_POSSESS)\p{Nd}+',
            '\D' => '(*UCP)(*NO_AUTO_POSSESS)\P{Nd}',
            '[\d.]' => '(*UCP)(*NO_AUTO_POSSESS)[\p{Nd}.]',
            '[^\D]' => '(*UCP)(*NO_AUTO_POSSESS)[^\P{Nd}]',
            '\\\\d' => '(*UCP)(*NO_AUTO_POSSESS)\\\\d', // an escaped backslash, then a `d`
            '\Q\d\E\d' => '(*UCP)(*NO_AUTO_POSSESS)\Q\d\E\p{Nd}', // quoted text is text
            '\w\b\s' => '(*UCP)(*NO_AUTO_POSSESS)\w\b\s',
            'a$|b\z|c\Z' => '(*UCP)(*NO_AUTO_POSSESS)a(?=\r?\z)|b(?=\r?\z)|c(?=\r?\z)', // a CRLF line's CR is its ending
            '(*LF)a$' => '(*UCP)(*NO_AUTO_POSSESS)(*LF)a(?=\r?\z)', // whatever the newline verb
            '.*\d' => '(*UCP)(*NO_AUTO_POSSESS).*\p{Nd}', // `.` unwrapped: kept off the last CR, `.*` was quadratic on a long line
            'foo(?!.)' => '(*UCP)(*NO_AUTO_POSSESS)foo(?!(?:(?!\r\z).))', // in a lookahead an atom is kept off the last CR: grep finds foo\r as the panel finds foo
            '(?=.\s\W\v\R\H\X\C\D\r\cM\cm)' => '(*UCP)(*NO_AUTO_POSSESS)(?=(?:(?!\r\z).)(?:(?!\r\z)\s)(?:(?!\r\z)\W)(?:(?!\r\z)\v)(?:(?!\r\z)\R)(?:(?!\r\z)\H)(?:(?!\r\z)\X)(?:(?!\r\z)\C)(?:(?!\r\z)\P{Nd})(?:(?!\r\z)\r)(?:(?!\r\z)\cM)(?:(?!\r\z)\cm))',
            'a(?=[^x])b' => '(*UCP)(*NO_AUTO_POSSESS)a(?=(?:(?!\r\z)[^x]))b',
            '(*nla:\r)x' => '(*UCP)(*NO_AUTO_POSSESS)(*nla:(?:(?!\r\z)\r))x',
            '(*positive_lookahead:.)' => '(*UCP)(*NO_AUTO_POSSESS)(*positive_lookahead:(?:(?!\r\z).))',
            '(?=(.))' => '(*UCP)(*NO_AUTO_POSSESS)(?=((?:(?!\r\z).)))', // a group in a lookahead is in it
            '(*pla:.)(*napla:.)(*negative_lookahead:.)(*non_atomic_positive_lookahead:.)' => '(*UCP)(*NO_AUTO_POSSESS)(*pla:(?:(?!\r\z).))(*napla:(?:(?!\r\z).))(*negative_lookahead:(?:(?!\r\z).))(*non_atomic_positive_lookahead:(?:(?!\r\z).))',
            '(x?=.)' => '(*UCP)(*NO_AUTO_POSSESS)(x?=.)', // a `?=` after no `(` opens nothing
            'foo(?!\N)' => '(*UCP)(*NO_AUTO_POSSESS)foo(?!(?:(?!\r\z)\N))',
            'foo(?!\N{1})' => '(*UCP)(*NO_AUTO_POSSESS)foo(?!(?:(?!\r\z)\N){1})', // a quantifier: wrapped
            "foo(?!\r)" => "(*UCP)(*NO_AUTO_POSSESS)foo(?!(?:(?!\\r\\z)\r))", // a CR typed as text
            "(?x)foo(?!\\\r)" => "(*UCP)(*NO_AUTO_POSSESS)(?x)foo(?!(?:(?!\\r\\z)\\\r))", // escaped, a CR is text under (?x) too
            "foo(?!\\Qa\r\\E)" => "(*UCP)(*NO_AUTO_POSSESS)foo(?!\\Qa\\E(?:(?!\\r\\z)\\r)\\Q\\E)", // in a quote, closed out of it
            "(?x)foo(?!\\Qa\r\\E)" => "(*UCP)(*NO_AUTO_POSSESS)(?x)foo(?!\\Qa\\E(?:(?!\\r\\z)\\r)\\Q\\E)", // the escape: under (?x) a CR typed is layout
            "foo\\Q\r\\E" => "(*UCP)(*NO_AUTO_POSSESS)foo\\Q\r\\E", // outside a lookahead, as typed
            "(?x)foo(?!a\r)" => "(*UCP)(*NO_AUTO_POSSESS)(?x)foo(?!a\r)", // under (?x), layout
            '(?=\N{U+41})' => '(*UCP)(*NO_AUTO_POSSESS)(?=(?:(?!\r\z)\N{U+41}))', // read whole: one character, its argument kept
            'foo(?!\x0d)\x41' => '(*UCP)(*NO_AUTO_POSSESS)foo(?!(?:(?!\r\z)\x0d))\x41', // an escape with an argument, wrapped only in a lookahead
            'foo(?!\PL)(?!\P{L})' => '(*UCP)(*NO_AUTO_POSSESS)foo(?!(?:(?!\r\z)\PL))(?!(?:(?!\r\z)\P{L}))', // a property, one letter or braced
            '(a)(?=\1)(?=\k<n>)(?=\g{-1})' => '(*UCP)(*NO_AUTO_POSSESS)(a)(?=\1)(?=\k<n>)(?=\g{-1})', // a backreference may match nothing: as typed
            'a(?!\15)' => '(*UCP)(*NO_AUTO_POSSESS)a(?!(?:(?!\r\z)\15))', // past the groups before it, a number is octal: one character
            'a(?!\158)(?!\1577)(?!\19)' => '(*UCP)(*NO_AUTO_POSSESS)a(?!(?:(?!\r\z)\15)8)(?!(?:(?!\r\z)\157)7)(?!\19)', // three octal digits at most, then text
            \str_repeat('(a)', times: 9).'(?<=a)(?<!b)(?<*c)(?!\10)' => '(*UCP)(*NO_AUTO_POSSESS)'.\str_repeat('(a)', times: 9).'(?<=a)(?<!b)(?<*c)(?!(?:(?!\r\z)\10))', // a lookbehind captures nothing
            '(*LIMIT_MATCH=9)'.\str_repeat('(a)', times: 9).'(?!\10)' => '(*UCP)(*NO_AUTO_POSSESS)(*LIMIT_MATCH=9)'.\str_repeat('(a)', times: 9).'(?!(?:(?!\r\z)\10))', // a verb's `(` opens no group
            '(?!\10)'.\str_repeat('(a)', times: 10) => '(*UCP)(*NO_AUTO_POSSESS)(?!(?:(?!\r\z)\10))'.\str_repeat('(a)', times: 10), // a group after it does not count
            \str_repeat('(a)', times: 10).'(?!\10)(?!\11)' => '(*UCP)(*NO_AUTO_POSSESS)'.\str_repeat('(a)', times: 10).'(?!\10)(?!(?:(?!\r\z)\11))', // one before it does
            \str_repeat('(a)', times: 7)."(?<a>.)(?'b'.)(?P<c>.)(?:.)(?|.)(?=.)(*atomic:.)(?!\\10)(?!\\11)" =>
                '(*UCP)(*NO_AUTO_POSSESS)'.\str_repeat('(a)', times: 7)."(?<a>.)(?'b'.)(?P<c>.)(?:.)(?|.)(?=(?:(?!\\r\\z).))(*atomic:.)(?!\\10)(?!(?:(?!\\r\\z)\\11))", // named groups count, others do not
            'a(?*\W)' => '(*UCP)(*NO_AUTO_POSSESS)a(?*(?:(?!\r\z)\W))',
            '(?!a)(?=.)|.' => '(*UCP)(*NO_AUTO_POSSESS)(?!a)(?=(?:(?!\r\z).))|.', // the lookahead closed, outside it as typed
            '(?:.)(?<=.)(*atomic:.)' => '(*UCP)(*NO_AUTO_POSSESS)(?:.)(?<=.)(*atomic:.)', // no lookahead
            '(?=\w)' => '(*UCP)(*NO_AUTO_POSSESS)(?=\w)', // an atom that takes no CR
            'x(?<=;$)' => '(*UCP)(*NO_AUTO_POSSESS)x(?<=;(?=\r?\z))', // zero-width: the lookbehind keeps one length
            "(?x)a#b\r\\d" => "(*UCP)(*NO_AUTO_POSSESS)(?x)a#b\r\\d", // a CR ends no comment under LF, in grep as in the panel
            '[$]\$' => '(*UCP)(*NO_AUTO_POSSESS)[$]\$',
            '\c\d' => '(*UCP)(*NO_AUTO_POSSESS)\c\d', // a control-backslash, then a `d`
            'x(?#\Q)\d' => '(*UCP)(*NO_AUTO_POSSESS)x(?#\Q)\p{Nd}', // a comment's `\Q` is no quote
            '[(?#]\d(x)' => '(*UCP)(*NO_AUTO_POSSESS)[(?#]\p{Nd}(x)', // an `(?#` in brackets is no comment
            '(*MARK:\Q)\d' => '(*UCP)(*NO_AUTO_POSSESS)(*MARK:\Q)\p{Nd}', // a verb's `\Q` is its name
            "(?x)a # \\Q\n\\d" => "(*UCP)(*NO_AUTO_POSSESS)(?x)a # \\Q\n\\p{Nd}", // nor is an (?x) comment's
            '[[:digit:]\d]' => '(*UCP)(*NO_AUTO_POSSESS)[[:digit:]\p{Nd}]',
            '[\Q\d\E\d]' => '(*UCP)(*NO_AUTO_POSSESS)[\Q\d\E\p{Nd}]',
            '[\c\d]' => '(*UCP)(*NO_AUTO_POSSESS)[\c\d]',
            "(*ANYCRLF)(?x)a#b\r\\d" => "(*UCP)(*NO_AUTO_POSSESS)(*ANYCRLF)(?x)a#b\r\\p{Nd}", // the comment ends at the verb's line break
            '(?C"\Q")\d' => '(*UCP)(*NO_AUTO_POSSESS)(?C"\Q")\p{Nd}', // a callout's string is text
            '(?C"x")#\d' => '(*UCP)(*NO_AUTO_POSSESS)(?C"x")#\p{Nd}', // and turns on no (?x)
            '(?C{a}}b})\d' => '(*UCP)(*NO_AUTO_POSSESS)(?C{a}}b})\p{Nd}', // a doubled `}` is in it
        ] as $regex => $handed) {
            yield $regex => [$regex, $handed];
        }
    }

    #[DataProvider('handed')]
    public function testADigitIsUnicodesWhateverPcreGrepLinked(string $regex, string $handed): void
    {
        $this->assertSame($handed, GrepPcre::of($regex));
    }

    /**
     * What grep is handed, run on a CRLF line as grep reads it — its CR
     * still on — matches as the panel's pattern does on the line without
     * it: a string compare passed a CR that turned into (?x) layout.
     */
    public function testGrepReadsACrlfLineAsThePanelReadsItsText(): void
    {
        $queries = [
            "foo(?=\\Qa\r\\E)",
            "foo(?!\\Q\r\\E)",
            "foo(?=\r)",
            'foo(?!\x0d)',
            'foo(?!\x{d})',
            'foo(?!\015)',
            'foo(?!\o{15})',
            'foo(?!\15)',
            '(o)(?!\15)',
            'foo(?!\p{Cc})',
            'foo(?=\x0d)',
            'foo$',
            'foo(?!.)',
            'foo(?!\s)',
            "foo(?!\r)",
            'foo(?!\N)',
            'foo(?!\N{1})',
            "foo(?!\\\r)",
            "(?x)foo(?!\\\r)",
            "foo(?!\\Qa\r\\E)",
            "(?x)foo(?!\\Qa\r\\E)",
            "(?xx)foo(?!\\Q \r\\E)",
            'foo(?![^x])',
        ];
        foreach ($queries as $query) {
            foreach (['foo', 'fooab', 'foo b', 'foox', 'foo;', "fooa\rX", "foo\rX"] as $line) { // a CR mid-line is still text
                $this->assertSame(
                    \preg_match('/'.$query.'/u', $line),
                    \preg_match('/'.GrepPcre::of($query).'/u', $line."\r"),
                    \json_encode([$query, $line], \JSON_THROW_ON_ERROR),
                );
            }
        }
    }
}
