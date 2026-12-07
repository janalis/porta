<?php

declare(strict_types=1);

namespace Porta\Tests\Unit\Search;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Porta\Search\GrepPcre;

/** A regex as grep -P is handed it: `\d` and `\D` spelled as /u reads them, behind `(*UCP)`. */
final class GrepPcreTest extends TestCase
{
    /** @return iterable<string, array{string, bool, string}> a regex, whether run caseless (-i), and what grep -P is handed */
    public static function casedLetters(): iterable
    {
        yield 'caseless' => ['\p{Lu}\p{Ll}\p{Lt}', true, '(*UCP)(*NO_START_OPT)\p{L&}\p{L&}\p{L&}'];
        yield 'not' => ['\p{Lu}', false, '(*UCP)(*NO_START_OPT)\p{Lu}'];
        yield 'loosely spelled, negated' => ['\p{l_u}\P{ L-t }\p{^Ll}\P{^lu}', true, '(*UCP)(*NO_START_OPT)\p{L&}\P{L&}\p{^L&}\P{^L&}'];
        yield 'a caret after layout' => ['\P{ ^Lu}\p{_^ll}', true, '(*UCP)(*NO_START_OPT)\P{^L&}\p{^L&}'];
        yield '(?i) to the end of its group' => ['(?:(?i)\p{Lu})\p{Lu}', false, '(*UCP)(*NO_START_OPT)(?:(?i)\p{L&})\p{Lu}'];
        yield '(?i: inside' => ['(?i:\p{Lu})\p{Lu}', false, '(*UCP)(*NO_START_OPT)(?i:\p{L&})\p{Lu}'];
        yield '(?-i) off' => ['(?-i)\p{Lu}', true, '(*UCP)(*NO_START_OPT)(?-i)\p{Lu}'];
        yield '(?^) off' => ['(?^)\p{Lu}', true, '(*UCP)(*NO_START_OPT)(?^)\p{Lu}'];
        yield '(?^i) on' => ['(?^i)\p{Lu}', false, '(*UCP)(*NO_START_OPT)(?^i)\p{L&}'];
        yield 'in brackets' => ['[\p{Lu}\d]', true, '(*UCP)(*NO_START_OPT)[\p{L&}\p{Nd}]'];
        yield 'another property' => ['\pL\p{L}\p{Lm}\p{Latin}', true, '(*UCP)(*NO_START_OPT)\pL\p{L}\p{Lm}\p{Latin}'];
        yield 'quoted' => ['\Q\p{Lu}\E', true, '(*UCP)(*NO_START_OPT)\Q\p{Lu}\E'];
    }

    /**
     * Run caseless, PCRE2 10.45+ reads `\p{Lu}`, `\p{Ll}` and `\p{Lt}` as any
     * cased letter; 10.42, Ubuntu 24.04's grep, as the one each names — so
     * each is handed as `\p{L&}` (code point by code point the same, 10.49).
     */
    #[DataProvider('casedLetters')]
    public function testACaselessCasedLetterIsAnyCasedLetter(string $regex, bool $caseless, string $handed): void
    {
        // This PHP's reading: one linked to PCRE2 10.42 reads each as the one case, as that grep does.
        $anyCased = 1 === \preg_match('/^\p{Lu}$/iu', subject: 'a');
        $this->assertSame($anyCased ? $handed : '(*UCP)(*NO_START_OPT)'.\str_replace('\d', replace: '\p{Nd}', subject: $regex), GrepPcre::of($regex, $caseless));
    }

    /** @return iterable<string, array{string, string}> a regex, and the count in it as every PCRE reads it */
    public static function counts(): iterable
    {
        yield '{,2}' => ['a{,2}b', '(*UCP)(*NO_START_OPT)a{0,2}b'];
        yield 'spaced' => ['a{ 1, 2 }b', '(*UCP)(*NO_START_OPT)a{1,2}b'];
        yield 'tab, open' => ["a{\t2 ,}b", '(*UCP)(*NO_START_OPT)a{2,}b'];
        yield 'one' => ['a{ 3}\d', '(*UCP)(*NO_START_OPT)a{3}\p{Nd}'];
        yield 'ahead' => ['(?=a{ ,2}$)', '(*UCP)(*NO_START_OPT)(?=a{0,2}(?=\r?\z))'];
    }

    /**
     * A count PCRE2 10.43 took (`{,2}`, spaces in it) is handed as every PCRE
     * reads it — 10.42, Ubuntu 24.04's grep, read it as text — where this PHP
     * reads it as a count, as the find bar does; one linked to 10.42 reads it
     * as text, as that grep does: handed as typed (run there, porta-ubuntu).
     */
    #[DataProvider('counts')]
    public function testACountIsHandedAsThisPhpReadsIt(string $regex, string $respelled): void
    {
        $newCounts = 1 === \preg_match('/^a{,1}$/', '');

        $this->assertSame($newCounts ? $respelled : '(*UCP)(*NO_START_OPT)'.\str_replace(['\d', '$)'], ['\p{Nd}', '(?=\r?\z))'], $regex), GrepPcre::of($regex));
    }

    /** @return iterable<string, array{string, string}> a regex, and what grep -P is handed */
    public static function handed(): iterable
    {
        foreach ([
            '\d+' => '(*UCP)(*NO_START_OPT)\p{Nd}+',
            'a{,}b{}c{1 2}' => '(*UCP)(*NO_START_OPT)a{,}b{}c{1 2}', // text, each
            '[{,2}]\Q{ 1}\E' => '(*UCP)(*NO_START_OPT)[{,2}]\Q{ 1}\E',
            'a{,' => '(*UCP)(*NO_START_OPT)a{,',
            'a{2b' => '(*UCP)(*NO_START_OPT)a{2b', // no `}`: text
            'a{ 2' => '(*UCP)(*NO_START_OPT)a{ 2',
            '\D' => '(*UCP)(*NO_START_OPT)\P{Nd}',
            '[\d.]' => '(*UCP)(*NO_START_OPT)[\p{Nd}.]',
            '[^\D]' => '(*UCP)(*NO_START_OPT)[^\P{Nd}]',
            '\\\\d' => '(*UCP)(*NO_START_OPT)\\\\d', // an escaped backslash, then a `d`
            '\Q\d\E\d' => '(*UCP)(*NO_START_OPT)\Q\d\E\p{Nd}', // quoted text is text
            '\w\b\s' => '(*UCP)(*NO_START_OPT)\w\b\s',
            'a$|b\z|c\Z' => '(*UCP)(*NO_START_OPT)a(?=\r?\z)|b(?=\r?\z)|c(?=\r?\z)', // a CRLF line's CR is its ending
            '(*LF)a$' => '(*UCP)(*NO_START_OPT)(*LF)a(?=\r?\z)', // whatever the newline verb
            '.*\d' => '(*UCP)(*NO_START_OPT).*\p{Nd}', // `.` unwrapped: kept off the last CR, `.*` was quadratic on a long line
            'foo(?!.)' => '(*UCP)(*NO_START_OPT)foo(?!(?:(?!\r\z).))', // in a lookahead an atom is kept off the last CR: grep finds foo\r as the panel finds foo
            '(?=.\s\W\v\R\H\X\C\D\r\cM\cm)' => '(*UCP)(*NO_AUTO_POSSESS)(*NO_START_OPT)(?=(?:(?!\r\z).)(?:(?!\r\z)\s)(?:(?!\r\z)\W)(?:(?!\r\z)\v)(?:(?!\r\z)\R)(?:(?!\r\z)\H)(?:(?!\r\z)\X)(?:(?!\r\z)\C)(?:(?!\r\z)\P{Nd})(?:(?!\r\z)\r)(?:(?!\r\z)\cM)(?:(?!\r\z)\cm))',
            'a(?=[^x])b' => '(*UCP)(*NO_START_OPT)a(?=(?:(?!\r\z)[^x]))b',
            '(*nla:\r)x' => '(*UCP)(*NO_START_OPT)(*nla:(?:(?!\r\z)\r))x',
            '(*positive_lookahead:.)' => '(*UCP)(*NO_START_OPT)(*positive_lookahead:(?:(?!\r\z).))',
            '(?=(.))' => '(*UCP)(*NO_START_OPT)(?=((?:(?!\r\z).)))', // a group in a lookahead is in it
            '(*pla:.)(*napla:.)(*negative_lookahead:.)(*non_atomic_positive_lookahead:.)' => '(*UCP)(*NO_START_OPT)(*pla:(?:(?!\r\z).))(*napla:(?:(?!\r\z).))(*negative_lookahead:(?:(?!\r\z).))(*non_atomic_positive_lookahead:(?:(?!\r\z).))',
            '(x?=.)' => '(*UCP)(*NO_START_OPT)(x?=.)', // a `?=` after no `(` opens nothing
            'foo(?!\N)' => '(*UCP)(*NO_START_OPT)foo(?!(?:(?!\r\z)\N))',
            'foo(?!\N{1})' => '(*UCP)(*NO_START_OPT)foo(?!(?:(?!\r\z)\N){1})', // a quantifier: wrapped
            "foo(?!\r)" => "(*UCP)(*NO_START_OPT)foo(?!(?:(?!\\r\\z)\r))", // a CR typed as text
            "(?x)foo(?!\\\r)" => "(*UCP)(*NO_START_OPT)(?x)foo(?!(?:(?!\\r\\z)\\\r))", // escaped, a CR is text under (?x) too
            "foo(?!\\Qa\r\\E)" => "(*UCP)(*NO_START_OPT)foo(?!\\Qa\\E(?:(?!\\r\\z)\\r)\\Q\\E)", // in a quote, closed out of it
            "(?x)foo(?!\\Qa\r\\E)" => "(*UCP)(*NO_START_OPT)(?x)foo(?!\\Qa\\E(?:(?!\\r\\z)\\r)\\Q\\E)", // the escape: under (?x) a CR typed is layout
            "foo\\Q\r\\E" => "(*UCP)(*NO_START_OPT)foo\\Q\r\\E", // outside a lookahead, as typed
            "(?x)foo(?!a\r)" => "(*UCP)(*NO_START_OPT)(?x)foo(?!a\r)", // under (?x), layout
            '(?=\N{U+41})' => '(*UCP)(*NO_START_OPT)(?=(?:(?!\r\z)\N{U+41}))', // read whole: one character, its argument kept
            'foo(?!\x0d)\x41' => '(*UCP)(*NO_START_OPT)foo(?!(?:(?!\r\z)\x0d))\x41', // an escape with an argument, wrapped only in a lookahead
            'foo(?!\PL)(?!\P{L})' => '(*UCP)(*NO_START_OPT)foo(?!(?:(?!\r\z)\PL))(?!(?:(?!\r\z)\P{L}))', // a property, one letter or braced
            '(a)(?=\1)(?=\k<n>)(?=\g{-1})' => '(*UCP)(*NO_START_OPT)(a)(?=\1)(?=\k<n>)(?=\g{-1})', // a backreference may match nothing: as typed
            'a(?!\15)' => '(*UCP)(*NO_START_OPT)a(?!(?:(?!\r\z)\15))', // past the groups before it, a number is octal: one character
            'a(?!\158)(?!\1577)(?!\19)' => '(*UCP)(*NO_START_OPT)a(?!(?:(?!\r\z)\15)8)(?!(?:(?!\r\z)\157)7)(?!\19)', // three octal digits at most, then text
            \str_repeat('(a)', times: 9).'(?<=a)(?<!b)(?<*c)(?!\10)' => '(*UCP)(*NO_START_OPT)'.\str_repeat('(a)', times: 9).'(?<=a)(?<!b)(?<*c)(?!(?:(?!\r\z)\10))', // a lookbehind captures nothing
            '(*LIMIT_MATCH=9)'.\str_repeat('(a)', times: 9).'(?!\10)' => '(*UCP)(*NO_START_OPT)(*LIMIT_MATCH=9)'.\str_repeat('(a)', times: 9).'(?!(?:(?!\r\z)\10))', // a verb's `(` opens no group
            '(?!\10)'.\str_repeat('(a)', times: 10) => '(*UCP)(*NO_START_OPT)(?!(?:(?!\r\z)\10))'.\str_repeat('(a)', times: 10), // a group after it does not count
            \str_repeat('(a)', times: 10).'(?!\10)(?!\11)' => '(*UCP)(*NO_START_OPT)'.\str_repeat('(a)', times: 10).'(?!\10)(?!(?:(?!\r\z)\11))', // one before it does
            \str_repeat('(a)', times: 7)."(?<a>.)(?'b'.)(?P<c>.)(?:.)(?|.)(?=.)(*atomic:.)(?!\\10)(?!\\11)" =>
                '(*UCP)(*NO_AUTO_POSSESS)(*NO_START_OPT)'.\str_repeat('(a)', times: 7)."(?<a>.)(?'b'.)(?P<c>.)(?:.)(?|.)(?=(?:(?!\\r\\z).))(*atomic:.)(?!\\10)(?!(?:(?!\\r\\z)\\11))", // named groups count, others do not
            'a(?*\W)' => '(*UCP)(*NO_START_OPT)a(?*(?:(?!\r\z)\W))',
            '(?!a)(?=.)|.' => '(*UCP)(*NO_START_OPT)(?!a)(?=(?:(?!\r\z).))|.', // the lookahead closed, outside it as typed
            '(?:.)(?<=.)(*atomic:.)' => '(*UCP)(*NO_AUTO_POSSESS)(*NO_START_OPT)(?:.)(?<=.)(*atomic:.)', // no lookahead
            '(?=\w)' => '(*UCP)(*NO_START_OPT)(?=\w)', // an atom that takes no CR
            'x(?<=;$)' => '(*UCP)(*NO_START_OPT)x(?<=;(?=\r?\z))', // zero-width: the lookbehind keeps one length
            'x?(?:y)?+xa' => '(*UCP)(*NO_AUTO_POSSESS)(*NO_START_OPT)x?(?:y)?+xa', // read as the find bar reads it: PCRE2 #1100
            "(?x)a?\x85+" => "(*UCP)(*NO_AUTO_POSSESS)(*NO_START_OPT)(?x)a?\x85+", // Latin-1: NEL a byte, layout
            "(?x)a#b\r\\d" => "(*UCP)(*NO_START_OPT)(?x)a#b\r\\d", // a CR ends no comment under LF, in grep as in the panel
            '[$]\$' => '(*UCP)(*NO_START_OPT)[$]\$',
            '\c\d' => '(*UCP)(*NO_START_OPT)\c\d', // a control-backslash, then a `d`
            'x(?#\Q)\d' => '(*UCP)(*NO_START_OPT)x(?#\Q)\p{Nd}', // a comment's `\Q` is no quote
            '[(?#]\d(x)' => '(*UCP)(*NO_START_OPT)[(?#]\p{Nd}(x)', // an `(?#` in brackets is no comment
            '(*MARK:\Q)\d' => '(*UCP)(*NO_START_OPT)(*MARK:\Q)\p{Nd}', // a verb's `\Q` is its name
            "(?x)a # \\Q\n\\d" => "(*UCP)(*NO_START_OPT)(?x)a # \\Q\n\\p{Nd}", // nor is an (?x) comment's
            '[[:digit:]\d]' => '(*UCP)(*NO_START_OPT)[[:digit:]\p{Nd}]',
            '[\Q\d\E\d]' => '(*UCP)(*NO_START_OPT)[\Q\d\E\p{Nd}]',
            '[\c\d]' => '(*UCP)(*NO_START_OPT)[\c\d]',
            "(*ANYCRLF)(?x)a#b\r\\d" => "(*UCP)(*NO_START_OPT)(*ANYCRLF)(?x)a#b\r\\p{Nd}", // the comment ends at the verb's line break
            '(?C"\Q")\d' => '(*UCP)(*NO_START_OPT)(?C"\Q")\p{Nd}', // a callout's string is text
            '(?C"x")#\d' => '(*UCP)(*NO_START_OPT)(?C"x")#\p{Nd}', // and turns on no (?x)
            '(?C{a}}b})\d' => '(*UCP)(*NO_START_OPT)(?C{a}}b})\p{Nd}', // a doubled `}` is in it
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
