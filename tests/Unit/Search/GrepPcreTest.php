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
        yield 'caseless' => ['\p{Lu}\p{Ll}\p{Lt}', true, '(*UCP)\p{L&}\p{L&}\p{L&}'];
        yield 'not' => ['\p{Lu}', false, '(*UCP)\p{Lu}'];
        yield 'loosely spelled, negated' => ['\p{l_u}\P{ L-t }\p{^Ll}\P{^lu}', true, '(*UCP)\p{L&}\P{L&}\p{^L&}\P{^L&}'];
        yield 'a caret after layout' => ['\P{ ^Lu}\p{_^ll}', true, '(*UCP)\P{^L&}\p{^L&}'];
        yield '(?i) to the end of its group' => ['(?:(?i)\p{Lu})\p{Lu}', false, '(*UCP)(?:(?i)\p{L&})\p{Lu}'];
        yield '(?i: inside' => ['(?i:\p{Lu})\p{Lu}', false, '(*UCP)(?i:\p{L&})\p{Lu}'];
        yield '(?-i) off' => ['(?-i)\p{Lu}', true, '(*UCP)(?-i)\p{Lu}'];
        yield '(?^) off' => ['(?^)\p{Lu}', true, '(*UCP)(?^)\p{Lu}'];
        yield '(?^i) on' => ['(?^i)\p{Lu}', false, '(*UCP)(?^i)\p{L&}'];
        yield 'in brackets' => ['[\p{Lu}\d]', true, '(*UCP)[\p{L&}\p{Nd}]'];
        yield 'another property' => ['\pL\p{L}\p{Lm}\p{Latin}', true, '(*UCP)\pL\p{L}\p{Lm}\p{Latin}'];
        yield 'quoted' => ['\Q\p{Lu}\E', true, '(*UCP)\Q\p{Lu}\E'];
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
        $this->assertSame($anyCased ? $handed : '(*UCP)'.\str_replace('\d', replace: '\p{Nd}', subject: $regex), GrepPcre::of($regex, $caseless));
    }

    /** @return iterable<string, array{string, bool, bool}> a regex, whether run caseless (-i), and whether a grep reading any cased letter may miss a line */
    public static function mayMiss(): iterable
    {
        yield 'a cased letter' => ['a\p{Lu}', true, false];
        yield 'negated' => ['a\P{Lu}', true, true];
        yield 'negated by a caret' => ['\p{ ^Ll}b', true, true];
        yield 'not caseless' => ['\P{Lu}', false, false];
        yield '(?i) on' => ['(?i)\P{lt}', false, true];
        yield '(?i: before it' => ['(?i:a)\P{Lt}', false, false];
        yield '(?-i) off' => ['(?-i)\P{Lu}', true, false];
        yield 'in brackets' => ['[a\p{Lu}]', true, false];
        yield 'in brackets, negated' => ['[a\P{Lu}]', true, true];
        yield 'in negated brackets' => ['[^\p{ L_t }]', true, true];
        yield 'a caret in brackets without one' => ['[^a]\p{Lu}', true, false];
        yield 'quoted in brackets' => ['[\Q\P{Lu}\E]', true, false];
        yield 'quoted' => ['\Q\P{Lu}\E', true, false];
        yield 'in a comment' => ['(?#\P{Lu})a', true, false];
        yield 'another property' => ['\P{L}[^\p{Lm}]\P{Latin}', true, false];
        yield 'possessive' => ['\p{Lu}*+a', true, true];
        yield 'atomic' => ['(?>\p{Lu}+)a', true, true];
        yield 'a line break, atomic' => ['\p{Lu}\R', true, true];
        yield 'ahead' => ['\p{Lu}(?=a)', true, true];
        yield 'behind' => ['(?<=a)\p{Lu}', true, true];
        yield 'a verb' => ['\p{Lu}(*COMMIT)a', true, true];
        yield 'an option verb' => ['(*UCP)(*CRLF)a\p{Lu}', true, false];
        yield 'a leading verb' => ['(*COMMIT)\p{Lu}a', true, true];
        yield 'a limit' => ['(*UCP)(*LIMIT_MATCH=50)\p{Lu}+\d', true, true];
        yield 'a verb after options' => ['(*UCP)\p{Lu}(*PRUNE)a', true, true];
        yield 'a condition' => ['(a)?(?(1)\p{Lu}|b)', true, true];
        yield 'pruned, no cased letter' => ['\P{L}*+a(?!b)', true, false];
        yield 'before more' => ['\P{Lu}abc', true, true];
        yield 'after more' => ['abc\P{Lu}', true, true];
    }

    /**
     * Where this PHP reads a caseless cased letter as the one case (10.44,
     * the desktop app's), a grep reading any lists more lines, which the
     * find bar's reading filters — but may miss one where wider takes it
     * away: such a regex goes to the built-in engine.
     */
    #[DataProvider('mayMiss')]
    public function testARegexAGrepReadingAnyCasedLetterMayMissLinesWithIsSaid(string $regex, bool $caseless, bool $mayMiss): void
    {
        $this->assertSame($mayMiss, GrepPcre::mayMiss($regex, $caseless));
    }

    /**
     * What grep is asked before it is handed a regex: whether it takes
     * `(*NO_AUTO_POSSESS)` where the regex wants it, and — where this PHP
     * reads a caseless cased letter as the one case — how it reads one, where
     * reading any it may miss lines.
     */
    public function testWhatGrepIsAskedFirstIsWhatTheRegexNeeds(): void
    {
        $oneCase = 1 !== \preg_match('/^\p{Lu}$/iu', subject: 'a');

        $this->assertSame([], \array_keys(GrepPcre::questions('a\p{Lu}', caseless: true)), 'nothing to ask');
        $this->assertSame($oneCase ? ['onecase'] : [], \array_keys(GrepPcre::questions('a\P{Lu}', caseless: true)), 'negated');
        $this->assertSame([], \array_keys(GrepPcre::questions('a\P{Lu}', caseless: false)), 'not caseless');
        $this->assertSame($oneCase ? ['possess', 'onecase'] : ['possess'], \array_keys(GrepPcre::questions('\p{Lu}*+a', caseless: true)), 'possessive');
        $this->assertSame([['-qP', GrepPcre::POSSESS_ASKED, '/dev/null'], [2]], GrepPcre::questions('a*+', caseless: false)['possess'] ?? null, 'refused by a usage error');
        $this->assertSame([], \array_keys(GrepPcre::questions('(*UCP)(*CRLF)a\p{Lu}', caseless: true)), 'an option verb prunes no way');
        $this->assertSame($oneCase ? [[GrepPcre::ONE_CASE_ASKED, [0, 2]]] : [], \array_values(GrepPcre::questions('a\P{Lu}', caseless: true)), 'refused by any cased letter too');
    }

    /** @return iterable<string, array{string, string}> a regex, and the count in it as every PCRE reads it */
    public static function counts(): iterable
    {
        yield '{,2}' => ['a{,2}b', '(*UCP)a{0,2}b'];
        yield 'spaced' => ['a{ 1, 2 }b', '(*UCP)a{1,2}b'];
        yield 'tab, open' => ["a{\t2 ,}b", '(*UCP)a{2,}b'];
        yield 'one' => ['a{ 3}\d', '(*UCP)a{3}\p{Nd}'];
        yield 'ahead' => ['(?=a{ ,2}$)', '(*UCP)(?=a{0,2}(?=\r?\z))'];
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
        $newCounts = 1 === \preg_match('/^a{,1}$/', subject: '');

        $this->assertSame($newCounts ? $respelled : '(*UCP)'.\str_replace(['\d', '$)'], ['\p{Nd}', '(?=\r?\z))'], $regex), GrepPcre::of($regex, caseless: false));
    }

    /** @return iterable<string, array{string, string}> a regex, and what grep -P is handed */
    public static function handed(): iterable
    {
        foreach ([
            '\d+' => '(*UCP)\p{Nd}+',
            'a{,}b{}c{1 2}' => '(*UCP)a{,}b{}c{1 2}', // text, each
            '[{,2}]\Q{ 1}\E' => '(*UCP)[{,2}]\Q{ 1}\E',
            'a{,' => '(*UCP)a{,',
            'a{2b' => '(*UCP)a{2b', // no `}`: text
            'a{ 2' => '(*UCP)a{ 2',
            '\D' => '(*UCP)\P{Nd}',
            '[\d.]' => '(*UCP)[\p{Nd}.]',
            '[^\D]' => '(*UCP)[^\P{Nd}]',
            '\\\\d' => '(*UCP)\\\\d', // an escaped backslash, then a `d`
            '\Q\d\E\d' => '(*UCP)\Q\d\E\p{Nd}', // quoted text is text
            '\w\b\s' => '(*UCP)\w\b\s',
            'a$|b\z|c\Z' => '(*UCP)a(?=\r?\z)|b(?=\r?\z)|c(?=\r?\z)', // a CRLF line's CR is its ending
            '(*LF)a$' => '(*UCP)(*LF)a(?=\r?\z)', // whatever the newline verb
            '.*\d' => '(*UCP).*\p{Nd}', // `.` unwrapped: kept off the last CR, `.*` was quadratic on a long line
            'foo(?!.)' => '(*UCP)foo(?!(?:(?!\r\z).))', // in a lookahead an atom is kept off the last CR: grep finds foo\r as the panel finds foo
            '(?=.\s\W\v\R\H\X\C\D\r\cM\cm)' => '(*UCP)(*NO_AUTO_POSSESS)(?=(?:(?!\r\z).)(?:(?!\r\z)\s)(?:(?!\r\z)\W)(?:(?!\r\z)\v)(?:(?!\r\z)\R)(?:(?!\r\z)\H)(?:(?!\r\z)\X)(?:(?!\r\z)\C)(?:(?!\r\z)\P{Nd})(?:(?!\r\z)\r)(?:(?!\r\z)\cM)(?:(?!\r\z)\cm))',
            'a(?=[^x])b' => '(*UCP)a(?=(?:(?!\r\z)[^x]))b',
            '(*nla:\r)x' => '(*UCP)(*nla:(?:(?!\r\z)\r))x',
            '(*positive_lookahead:.)' => '(*UCP)(*positive_lookahead:(?:(?!\r\z).))',
            '(?=(.))' => '(*UCP)(?=((?:(?!\r\z).)))', // a group in a lookahead is in it
            '(*pla:.)(*napla:.)(*negative_lookahead:.)(*non_atomic_positive_lookahead:.)' => '(*UCP)(*pla:(?:(?!\r\z).))(*napla:(?:(?!\r\z).))(*negative_lookahead:(?:(?!\r\z).))(*non_atomic_positive_lookahead:(?:(?!\r\z).))',
            '(x?=.)' => '(*UCP)(x?=.)', // a `?=` after no `(` opens nothing
            'foo(?!\N)' => '(*UCP)foo(?!(?:(?!\r\z)\N))',
            'foo(?!\N{1})' => '(*UCP)foo(?!(?:(?!\r\z)\N){1})', // a quantifier: wrapped
            "foo(?!\r)" => "(*UCP)foo(?!(?:(?!\\r\\z)\r))", // a CR typed as text
            "(?x)foo(?!\\\r)" => "(*UCP)(?x)foo(?!(?:(?!\\r\\z)\\\r))", // escaped, a CR is text under (?x) too
            "foo(?!\\Qa\r\\E)" => "(*UCP)foo(?!\\Qa\\E(?:(?!\\r\\z)\\r)\\Q\\E)", // in a quote, closed out of it
            "(?x)foo(?!\\Qa\r\\E)" => "(*UCP)(?x)foo(?!\\Qa\\E(?:(?!\\r\\z)\\r)\\Q\\E)", // the escape: under (?x) a CR typed is layout
            "foo\\Q\r\\E" => "(*UCP)foo\\Q\r\\E", // outside a lookahead, as typed
            "(?x)foo(?!a\r)" => "(*UCP)(?x)foo(?!a\r)", // under (?x), layout
            '(?=\N{U+41})' => '(*UCP)(?=(?:(?!\r\z)\N{U+41}))', // read whole: one character, its argument kept
            'foo(?!\x0d)\x41' => '(*UCP)foo(?!(?:(?!\r\z)\x0d))\x41', // an escape with an argument, wrapped only in a lookahead
            'foo(?!\PL)(?!\P{L})' => '(*UCP)foo(?!(?:(?!\r\z)\PL))(?!(?:(?!\r\z)\P{L}))', // a property, one letter or braced
            '(a)(?=\1)(?=\k<n>)(?=\g{-1})' => '(*UCP)(a)(?=\1)(?=\k<n>)(?=\g{-1})', // a backreference may match nothing: as typed
            'a(?!\15)' => '(*UCP)a(?!(?:(?!\r\z)\15))', // past the groups before it, a number is octal: one character
            'a(?!\158)(?!\1577)(?!\19)' => '(*UCP)a(?!(?:(?!\r\z)\15)8)(?!(?:(?!\r\z)\157)7)(?!\19)', // three octal digits at most, then text
            \str_repeat('(a)', times: 9).'(?<=a)(?<!b)(?<*c)(?!\10)' => '(*UCP)'.\str_repeat('(a)', times: 9).'(?<=a)(?<!b)(?<*c)(?!(?:(?!\r\z)\10))', // a lookbehind captures nothing
            '(*LIMIT_MATCH=9)'.\str_repeat('(a)', times: 9).'(?!\10)' => '(*UCP)(*LIMIT_MATCH=9)'.\str_repeat('(a)', times: 9).'(?!(?:(?!\r\z)\10))', // a verb's `(` opens no group
            '(?!\10)'.\str_repeat('(a)', times: 10) => '(*UCP)(?!(?:(?!\r\z)\10))'.\str_repeat('(a)', times: 10), // a group after it does not count
            \str_repeat('(a)', times: 10).'(?!\10)(?!\11)' => '(*UCP)'.\str_repeat('(a)', times: 10).'(?!\10)(?!(?:(?!\r\z)\11))', // one before it does
            \str_repeat('(a)', times: 7)."(?<a>.)(?'b'.)(?P<c>.)(?:.)(?|.)(?=.)(*atomic:.)(?!\\10)(?!\\11)" =>
                '(*UCP)(*NO_AUTO_POSSESS)'.\str_repeat('(a)', times: 7)."(?<a>.)(?'b'.)(?P<c>.)(?:.)(?|.)(?=(?:(?!\\r\\z).))(*atomic:.)(?!\\10)(?!(?:(?!\\r\\z)\\11))", // named groups count, others do not
            'a(?*\W)' => '(*UCP)a(?*(?:(?!\r\z)\W))',
            '(?!a)(?=.)|.' => '(*UCP)(?!a)(?=(?:(?!\r\z).))|.', // the lookahead closed, outside it as typed
            '(?:.)(?<=.)(*atomic:.)' => '(*UCP)(*NO_AUTO_POSSESS)(?:.)(?<=.)(*atomic:.)', // no lookahead
            '(?=\w)' => '(*UCP)(?=\w)', // an atom that takes no CR
            'x(?<=;$)' => '(*UCP)x(?<=;(?=\r?\z))', // zero-width: the lookbehind keeps one length
            'x?(?:y)?+xa' => '(*UCP)(*NO_AUTO_POSSESS)x?(?:y)?+xa', // read as the find bar reads it: PCRE2 #1100
            "(?x)a?\x85+" => "(*UCP)(*NO_AUTO_POSSESS)(?x)a?\x85+", // Latin-1: NEL a byte, layout
            "(?x)a#b\r\\d" => "(*UCP)(?x)a#b\r\\d", // a CR ends no comment under LF, in grep as in the panel
            '[$]\$' => '(*UCP)[$]\$',
            '\c\d' => '(*UCP)\c\d', // a control-backslash, then a `d`
            'x(?#\Q)\d' => '(*UCP)x(?#\Q)\p{Nd}', // a comment's `\Q` is no quote
            '[(?#]\d(x)' => '(*UCP)[(?#]\p{Nd}(x)', // an `(?#` in brackets is no comment
            '(*MARK:\Q)\d' => '(*UCP)(*MARK:\Q)\p{Nd}', // a verb's `\Q` is its name
            "(?x)a # \\Q\n\\d" => "(*UCP)(?x)a # \\Q\n\\p{Nd}", // nor is an (?x) comment's
            '[[:digit:]\d]' => '(*UCP)[[:digit:]\p{Nd}]',
            '[\Q\d\E\d]' => '(*UCP)[\Q\d\E\p{Nd}]',
            '[\c\d]' => '(*UCP)[\c\d]',
            "(*ANYCRLF)(?x)a#b\r\\d" => "(*UCP)(*ANYCRLF)(?x)a#b\r\\p{Nd}", // the comment ends at the verb's line break
            '(?C"\Q")\d' => '(*UCP)(?C"\Q")\p{Nd}', // a callout's string is text
            '(?C"x")#\d' => '(*UCP)(?C"x")#\p{Nd}', // and turns on no (?x)
            '(?C{a}}b})\d' => '(*UCP)(?C{a}}b})\p{Nd}', // a doubled `}` is in it
        ] as $regex => $handed) {
            // A name not UTF-8 breaks the JUnit log paratest reads back (composer mutate's).
            yield \mb_check_encoding($regex, encoding: 'UTF-8') ? $regex : \bin2hex($regex) => [$regex, $handed];
        }
    }

    #[DataProvider('handed')]
    public function testADigitIsUnicodesWhateverPcreGrepLinked(string $regex, string $handed): void
    {
        $this->assertSame($handed, GrepPcre::of($regex, caseless: false));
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
                    \preg_match('/'.GrepPcre::of($query, caseless: false).'/u', $line."\r"),
                    \json_encode([$query, $line], \JSON_THROW_ON_ERROR),
                );
            }
        }
    }
}
