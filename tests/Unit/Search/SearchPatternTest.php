<?php

declare(strict_types=1);

namespace Porta\Tests\Unit\Search;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Porta\Search\CaseMode;
use Porta\Search\MatchMode;
use Porta\Search\SearchPattern;
use Porta\Search\WordMode;

final class SearchPatternTest extends TestCase
{
    public function testBuildsTheFourOptionCombinations(): void
    {
        $this->assertSame('/a\+b/iu', self::build('a+b', MatchMode::Literal, WordMode::Anywhere, CaseMode::Insensitive), 'literal queries are quoted');
        $this->assertSame('/a+b/u', self::build('a+b', MatchMode::Regex, WordMode::Anywhere, CaseMode::Sensitive), 'regex queries pass through');
        $this->assertSame('/(?:(?<!\w)|(?!\w))(?:foo)(?:(?<!\w)|(?!\w))/iu', self::build('foo', MatchMode::Literal, WordMode::WholeWord, CaseMode::Insensitive));
        $this->assertSame('/(?:(?<!\w)|(?!\w))(?:fo+\E)(?:(?<!\w)|(?!\w))/u', self::build('fo+', MatchMode::Regex, WordMode::WholeWord, CaseMode::Sensitive));
    }

    /** A regex is wrapped as a whole word only if it compiles alone, and an unclosed `\Q` does not quote the edge. */
    public function testWholeWordWrapsOnlyARegexThatCompilesAndClosesItsQuote(): void
    {
        $quoted = self::build('\Qa.b', MatchMode::Regex, WordMode::WholeWord, CaseMode::Sensitive);
        $this->assertTrue(SearchPattern::compiles($quoted));
        $this->assertMatchesRegularExpression($quoted, 'x a.b y');
        $this->assertDoesNotMatchRegularExpression($quoted, 'xa.b');

        $this->assertFalse(SearchPattern::compiles(self::build('foo)|(bar', MatchMode::Regex, WordMode::WholeWord, CaseMode::Sensitive)), 'still a bad regex');
        $wide = self::build('\x{100}', MatchMode::Regex, WordMode::WholeWord, CaseMode::Sensitive);
        $this->assertDoesNotMatchRegularExpression($wide, 'xĀ', 'a regex only /u compiles is wrapped: checked with /u');
        $latin1 = self::build("caf\xe9", MatchMode::Regex, WordMode::WholeWord, CaseMode::Sensitive);
        $this->assertDoesNotMatchRegularExpression($latin1, "xcaf\xe9", 'a regex not UTF-8 is wrapped too, checked as it is built: byte for byte');
    }

    /**
     * A regex valid alone stays valid as a whole word: a leading verb goes
     * before the edge, an `(?x)` comment running to the end is closed by a
     * line break.
     */
    public function testWholeWordKeepsAValidRegexValid(): void
    {
        foreach ([
            '(*UCP)foo',
            '(*CRLF)(*UTF)foo',
            '(*LIMIT_MATCH=1000)foo',
            '(?x)foo # c',
            '(*CR)(?x)foo # c',
            '(*CRLF)(?x)foo # c',
            '(*NUL)(?x)foo # c',
            '(*UTF8)(*CR)(?x)foo # c',
            "(?x)fo # c\no",
        ] as $regex) {
            $word = self::build($regex, MatchMode::Regex, WordMode::WholeWord, CaseMode::Sensitive);
            $this->assertTrue(SearchPattern::compiles($word), $regex);
            $this->assertMatchesRegularExpression($word, 'a foo b', $regex);
            $this->assertDoesNotMatchRegularExpression($word, 'a foobar b', $regex);
        }
        $this->assertStringNotContainsString("\n", self::build('foo # c', MatchMode::Regex, WordMode::WholeWord, CaseMode::Sensitive), 'a `#` is text outside (?x): no break added');
    }

    /**
     * A line break typed into a query searching files is the file's, CRLF or
     * not — wherever it was typed: outside a quote, inside one, in brackets.
     * A regex's own `\n` is its own, and under `(?x)` a typed break is layout.
     */
    public function testATypedLineBreakIsTheFilesWhereverItIsTyped(): void
    {
        $files = static fn (string $query, MatchMode $match = MatchMode::Regex, WordMode $word = WordMode::Anywhere): string => self::rewritten($query, $match, $word, CaseMode::Sensitive);

        $this->assertMatchesRegularExpression($files("a\nb"), "a\r\nb");
        $this->assertMatchesRegularExpression($files("a\nb"), "a\nb");
        $this->assertMatchesRegularExpression($files("a.\nb", MatchMode::Literal), "a.\r\nb");
        $quoted = $files("\\Qa.\nb");
        $this->assertMatchesRegularExpression($quoted, "a.\r\nb");
        $this->assertMatchesRegularExpression($quoted, "a.\nb");
        $this->assertDoesNotMatchRegularExpression($quoted, "a.\\r?\nb", 'in a quote, no text added');
        $bracket = $files("a[\n]b");
        $this->assertMatchesRegularExpression($bracket, "a\rb");
        $this->assertMatchesRegularExpression($bracket, "a\nb");
        $this->assertDoesNotMatchRegularExpression($bracket, 'a?b', 'in brackets, no `?` joins');
        $this->assertMatchesRegularExpression($files("[[:alpha:]\n]+"), "a\r\n");
        $this->assertDoesNotMatchRegularExpression($files("[[:alpha:]\n]"), '?', 'a POSIX class does not close the brackets');
        $this->assertSame('/a\nb/u', $files('a\nb'), "a regex's own \\n");

        $layout = $files("(?x)a\n{2}");
        $this->assertTrue(SearchPattern::compiles($layout), 'under (?x) a typed break is layout');
        $this->assertMatchesRegularExpression($layout, 'aa');
        $this->assertMatchesRegularExpression($files("(?x)foo # c\nbar", word: WordMode::WholeWord), 'a foobar b', 'a break ends the comment');
        $this->assertMatchesRegularExpression($files("\\(?x\nb"), "x\r\nb", 'an escaped `(?x` is text, no mode');
        $this->assertSame("/(*ANY)(?x)^a#Å(?-x)\nb/u", $files("(*ANY)(?x)^a#Å(?-x)\nb"), "under /u, Å's \\x85 byte ends no (*ANY) comment");
        $this->assertSame("/(*CRLF)(?x)a#b\n(?-x)\r\n\nc/u", $files("(*CRLF)(?x)a#b\n(?-x)\r\n\nc"), 'under (*CRLF) a lone LF ends no comment');
        $this->assertSame('/(*pla:(?:a)(?:\r?\n))b/u', $files("(*pla:(?:a)\n)b"), 'a lookahead is no lookbehind');
    }

    /** A typed break in a lookbehind: `\n` in one branch, `(?:\r\n)` in another. */
    public function testATypedLineBreakInALookbehindIsBranched(): void
    {
        $files = static fn (string $query): string => self::rewritten($query, MatchMode::Regex, WordMode::Anywhere, CaseMode::Sensitive);

        // In a lookbehind each break is `\n` in one branch and `(?:\r\n)` in another: branches of
        // fixed lengths, which every PCRE takes (10.42 refuses `(?:\r?\n)` there), past 255
        // characters too, byte for byte too.
        $crlf = '(?:\r\n)';
        $twoLengths = SearchPattern::compiles('/(?<=a(?:\r?\n))b/u');
        $anywhere = '(?:\r?\n)';
        $this->assertSame("/(?<=a\n|a{$crlf})b/u", $files("(?<=a\n)b"));
        $this->assertMatchesRegularExpression($files("(?<=a\n)b"), "a\r\nb");
        $this->assertMatchesRegularExpression($files("(?<=a\n)b"), "a\nb");
        $this->assertSame("/(?<!x(?:a\n)|x(?:a{$crlf}))b/u", $files("(?<!x(?:a\n))b"));
        $this->assertSame("/(?<=a{300}\n|a{300}{$crlf})".'(?:\r?\n)b/u', $files("(?<=a{300}\n)\nb"), 'past 255 characters, and the break after it as anywhere');
        $this->assertSame('/(?<=a)(?:\r?\n)b/u', $files("(?<=a)\nb"));
        $this->assertSame('/(?<n>a(?:\r?\n))b/u', $files("(?<n>a\n)b"), 'a named group is no lookbehind');
        $this->assertSame("/(*plb:(?:a)\n|(?:a){$crlf})b/u", $files("(*plb:(?:a)\n)b"), 'nor is one spelled out');
        $this->assertSame("/(*negative_lookbehind:a\n|a{$crlf})b/u", $files("(*negative_lookbehind:a\n)b"));
        $this->assertSame("/(?<*a\n|a{$crlf})b/u", $files("(?<*a\n)b"), 'a non-atomic lookbehind is one');
        $this->assertSame("/(?<=a\n|c\n|a\n|c{$crlf}|a{$crlf}|c\n|a{$crlf}|c{$crlf})b/u", $files("(?<=a\n|c\n)b"), 'every way the breaks fall');
        $this->assertSame("/(?<=(?:a)\n|(?:a){$crlf})b(?<=c\n|c{$crlf})/u", $files("(?<=(?:a)\n)b(?<=c\n)"), 'each lookbehind its own');
        $this->assertSame("/(?x)(?<=a\\\n|a{$crlf})b/u", $files("(?x)(?<=a\\\n)b"), 'escaped, under (?x) too: the CRLF as escapes, not layout');
        $this->assertSame("/(?x)(?<=a\n b)c/u", $files("(?x)(?<=a\n b)c"), 'under (?x) a break is layout');
        $this->assertSame(
            $twoLengths ? "/(?<=(a){$anywhere})b/u" : "/(?<=(a)\n)b/u",
            $files("(?<=(a)\n)b"),
            'a copy of a capture would renumber the groups: as anywhere where this PCRE takes it, else as typed',
        );
        $this->assertSame($twoLengths ? "/(?<=(?<n>a){$anywhere})b/u" : "/(?<=(?<n>a)\n)b/u", $files("(?<=(?<n>a)\n)b"));
        $this->assertSame($twoLengths ? "/(?<=(?'n'a){$anywhere})b/u" : "/(?<=(?'n'a)\n)b/u", $files("(?<=(?'n'a)\n)b"));
        $this->assertSame($twoLengths ? "/(?<=(?P<n>a){$anywhere})b/u" : "/(?<=(?P<n>a)\n)b/u", $files("(?<=(?P<n>a)\n)b"));
        $this->assertSame($twoLengths ? "/(?<=(a?){$anywhere})b/u" : "/(?<=(a?)\n)b/u", $files("(?<=(a?)\n)b"), 'a `?` inside the group is no `(?`');
        $this->assertSame('/(?<=a/u', $files('(?<=a'), 'a lookbehind left open: kept, a bad regex as typed');
        $this->assertSame(
            $twoLengths ? '/(?<=a'.\str_repeat($anywhere, times: 5).')b/u' : "/(?<=a\n\n\n\n\n)b/u",
            $files("(?<=a\n\n\n\n\n)b"),
            'thirty-two branches: as anywhere where this PCRE takes it',
        );
        $this->assertSame(15, \substr_count($files("(?<=a\n\n\n\nb)c"), '|'), 'sixteen are not');
        $this->assertSame("/(?<=\\Qa\n\\E|\\Qa\\E{$crlf}\\Q\\E)b/u", $files("(?<=\\Qa\n\\E)b"), 'a quoted break: the quote closed around it');
        $this->assertSame("/(?<=a\n{2}|a{$crlf}{2})b/u", $files("(?<=a\n{2})b"), 'a quantifier repeats the whole break');
        $this->assertMatchesRegularExpression($files("(?<=a\n{2})b"), "a\r\n\r\nb");
    }

    /** A lookbehind not branched is read as anywhere, else as typed, where the pattern compiles. */
    public function testALookbehindKeepsItsBestFormThatCompiles(): void
    {
        $files = static fn (string $query): string => self::rewritten($query, MatchMode::Regex, WordMode::Anywhere, CaseMode::Sensitive);
        $crlf = '(?:\r\n)';
        $twoLengths = SearchPattern::compiles('/(?<=a(?:\r?\n))b/u');
        $anywhere = '(?:\r?\n)';

        $this->assertDoesNotMatchRegularExpression($files("(?<=a\n{2})b"), "a\r\n\nb");
        $this->assertSame('/(?<=(?:(?!\r)[^'."\n]))".$anywhere.'z/u', $files("(?<=[^\n])\nz"), 'a class wrapped as anywhere');
        $this->assertSame($twoLengths ? "/(?<=x(?i)y{$anywhere})b/u" : "/(?<=x(?i)y\n)b/u", $files("(?<=x(?i)y\n)b"), 'an option for the rest would carry into the next branch');
        $this->assertSame($twoLengths ? "/(?<=#{$anywhere}(?x))b/u" : "/(?<=#\n(?x))b/u", $files("(?<=#\n(?x))b"));
        $this->assertSame("/(?<=(?i:y)\n|(?i:y){$crlf})b/u", $files("(?<=(?i:y)\n)b"), 'one for a group ends with it');
        $this->assertSame($twoLengths ? "/(?<=(?^i)y{$anywhere})b/u" : "/(?<=(?^i)y\n)b/u", $files("(?<=(?^i)y\n)b"));
        $this->assertSame($twoLengths ? "/(?<=(?-i)y{$anywhere})b/u" : "/(?<=(?-i)y\n)b/u", $files("(?<=(?-i)y\n)b"));
        $this->assertSame("/(?<=[(?i)]\n|[(?i)]{$crlf})b/u", $files("(?<=[(?i)]\n)b"), 'in a class it is no option');
        $this->assertSame("/(?<=(a)a{254}\n)b/u", $files("(?<=(a)a{254}\n)b"), 'past 255 characters on any PCRE: as typed');
        $this->assertSame("/(?<=a\n|a{$crlf})b(?<=(a)a{254}\n)/u", $files("(?<=a\n)b(?<=(a)a{254}\n)"), 'and only it');
        $this->assertSame($twoLengths ? "/(?<=(a){$anywhere})b(?<=(c)c{254}\n)/u" : "/(?<=(a)\n)b(?<=(c)c{254}\n)/u", $files("(?<=(a)\n)b(?<=(c)c{254}\n)"), 'each lookbehind decided in turn');
        $accents = '(?<!(a)'.\str_repeat('é', times: 130)."\n)b";
        $this->assertSame('/'.$accents.'/u', $files($accents), 'read as anywhere, a Latin-1 line refuses it byte for byte where as typed it compiles: as typed');
        $this->assertMatchesRegularExpression(SearchPattern::fit($files($accents), "caf\xe9\nabc"), "caf\xe9\nabc");
        $branched = "/(?<=(?:a\n|bc)|(?:a{$crlf}|bc))d/u";
        $this->assertSame(
            SearchPattern::compiles($branched) ? $branched : "/(?<=(?:a\n|bc))d/u",
            $files("(?<=(?:a\n|bc))d"),
            'branched only where this PCRE takes the copy: 10.42 refuses its inner lengths',
        );
        $this->assertSame("/(?<=(?:(?i)a)\n|(?:(?i)a){$crlf})b/u", $files("(?<=(?:(?i)a)\n)b"), 'an option in a group ends with it');
        $this->assertSame($twoLengths ? "/(?<=(?:a)(?i)b{$anywhere})c/u" : "/(?<=(?:a)(?i)b\n)c/u", $files("(?<=(?:a)(?i)b\n)c"), 'one after a group is at the top again');
        $this->assertSame("/(?<=(a)a{254}\n)b\\x{263A}/u", $files("(?<=(a)a{254}\n)b\\x{263A}"), 'refused under /u where as typed compiles: as typed, though byte for byte neither does');
        $this->assertMatchesRegularExpression($files("(?<=\\Qa\n\n\\E)b"), "a\r\n\nb", 'each break in a quote a branch point');
        $this->assertSame(3, \substr_count($files("(?<=\\Qa\n\n\\E)b"), '|'));
        $this->assertSame(
            1,
            \substr_count($files('(?<=\\Qa'.\str_repeat("\n", times: 70).'\\E)b'), '|'),
            'a quote of seventy breaks is not split at each (2^70 branches, past an int): all one way or the other',
        );
        $lines = \str_repeat(\str_repeat('x', times: 60)."\n", times: 5);
        $this->assertMatchesRegularExpression($files('(?<=\\Q'.$lines.'\\E)b'), \str_replace("\n", "\r\n", $lines).'b', 'past 255 characters, five breaks branched all one way');
        $this->assertSame(15, \substr_count($files("(?<=\\Qa\n\n\\E\n\n)b"), '|'), 'its breaks and the others, sixteen');
        $this->assertSame(15, \substr_count($files("(?<=\\Qa\n\n\n\n\\E)b"), '|'), 'four in a quote, sixteen: each its own');
        $this->assertSame(7, \substr_count($files("(?<=a\n\n\\Qb\n\n\n\\E)c"), '|'), 'a quote past what is left: all one way or the other, eight');
        $this->assertSame(0, \substr_count($files("(?<=\\Qa\n\n\\E\n\n\n)b"), '|'));
        $many = '(?<!'.\str_repeat('é', times: 130)."\n)b";
        $this->assertMatchesRegularExpression(SearchPattern::fit($files($many), "caf\xe9\nabc"), "caf\xe9\nabc", 'byte for byte, as a Latin-1 file is matched, it compiles');
        $this->assertDoesNotMatchRegularExpression($files($many), \str_repeat('é', times: 130)."\r\nb");
        $this->assertMatchesRegularExpression($files("(?<=a\n)b\x{263A}"), "a\r\nb☺");
        $this->assertSame("/(?<=a(*COMMIT)x\n)y|c/u", $files("(?<=a(*COMMIT)x\n)y|c"), 'a backtracking verb: as typed, a second way would abort the match');
        $this->assertMatchesRegularExpression($files("(?<=a(*COMMIT)x\n)y|c"), 'aqqqc');
        $this->assertMatchesRegularExpression($files("(?<=(?=a(*COMMIT)b)a.\n)c|z"), "aqx\ncz", 'one in a nested lookahead too: the CRLF branch, a character earlier, would abort the match');
        foreach (['(*PRUNE)', '(*SKIP)', '(*PRUNE:n)'] as $verb) {
            $this->assertSame("/(?<=a{$verb}\n)b/u", $files("(?<=a{$verb}\n)b"));
        }
        $this->assertSame("/(?<=a(*MARK:n)\n|a(*MARK:n){$crlf})b/u", $files("(?<=a(*MARK:n)\n)b"), 'a mark backtracks into nothing');
        $this->assertSame("/(?<=a(*THEN)\n|a(*THEN){$crlf})b/u", $files("(?<=a(*THEN)\n)b"), '(*THEN) moves on to the next branch: the CRLF one');
        // A guard only where the anywhere form compiles (10.43+; mutation-checked on 10.49).
        $this->assertSame("/(?<=(a)(*THEN)\n)b/u", $files("(?<=(a)(*THEN)\n)b"), 'read as anywhere it would fail the lookbehind before its other length: as typed');
        $this->assertSame("/(?<=a(*THEN:SKIP)\n|a(*THEN:SKIP){$crlf})b/u", $files("(?<=a(*THEN:SKIP)\n)b"), 'a mark named SKIP is no (*SKIP)');
        $this->assertSame($twoLengths ? "/(?<=(a)(*MARK:THEN){$anywhere})b/u" : "/(?<=(a)(*MARK:THEN)\n)b/u", $files("(?<=(a)(*MARK:THEN)\n)b"), 'nor one named THEN a (*THEN)');
        $this->assertSame($twoLengths ? "/(?<=(a)(*MARK:(*THEN){$anywhere})b/u" : "/(?<=(a)(*MARK:(*THEN)\n)b/u", $files("(?<=(a)(*MARK:(*THEN)\n)b"));
        $this->assertSame("/(?<=(a)(*THEN:n)\n)b/u", $files("(?<=(a)(*THEN:n)\n)b"), 'a named (*THEN) is one');
        foreach (['(?:x(*THEN)y|z)', '(?:x(*THEN)a?|z)', '(?|x(*THEN)|y)', '(?>x(*THEN)|y)', '(?:x(?:y(*THEN)|z))'] as $held) { // a group of its own branches holds it: the other length is still tried
            $this->assertSame($twoLengths ? "/(?<=(a){$held}{$anywhere})b/u" : "/(?<=(a){$held}\n)b/u", $files("(?<=(a){$held}\n)b"), $held);
        }
        $this->assertSame($twoLengths ? "/(?<=(a)x(*THEN){$anywhere}|y)b/u" : "/(?<=(a)x(*THEN)\n|y)b/u", $files("(?<=(a)x(*THEN)\n|y)b"), "held by the lookbehind's own branches");
        foreach (['(?(1)x(*THEN)|z)', '(?|x(*THEN))', '(?:x|y)(*THEN)', '(?:x(*THEN)(?:y|z))'] as $loose) { // a condition's `|` is no branch, nor the `|` of `(?|`
            $this->assertSame("/(?<=(a){$loose}\n)b/u", $files("(?<=(a){$loose}\n)b"), $loose);
        }
        $this->assertMatchesRegularExpression($files("(?<=(a)(*THEN)\n)b"), "aa\nb");
        $this->assertDoesNotMatchRegularExpression($files("(?<!(a)(*THEN)\n)b"), "aa\nb");
        $this->assertSame("/(?<=\\Q(*SKIP)\\E\n|\\Q(*SKIP)\\E{$crlf})b/u", $files("(?<=\\Q(*SKIP)\\E\n)b"), 'quoted, a verb is text');
        $this->assertSame("/(?<=[(*SKIP)]\n|[(*SKIP)]{$crlf})b/u", $files("(?<=[(*SKIP)]\n)b"), 'as in a class');
        $this->assertSame("/(?<=(*MARK:(*SKIP)a\n|(*MARK:(*SKIP)a{$crlf})b/u", $files("(?<=(*MARK:(*SKIP)a\n)b"), 'or a name');
        $this->assertSame("/(?<=(?<*a)\n|(?<*a){$crlf})b/u", $files("(?<=(?<*a)\n)b"), 'a lookbehind in it captures nothing');
        $this->assertSame($twoLengths ? "/(?J)(?<=(?<é>a){$anywhere})b(c)/u" : "/(?J)(?<=(?<é>a)\n)b(c)/u", $files("(?J)(?<=(?<é>a)\n)b(c)"), 'a name /u takes is a capture too');
        $this->assertSame("/(x)?(?<=(?(1)a|b)\n|(?(1)a|b){$crlf})c/u", $files("(x)?(?<=(?(1)a|b)\n)c"), "a condition's `(?(` captures nothing");
        $this->assertSame("/(?<=(?C1)a\n|(?C1)a{$crlf})c/u", $files("(?<=(?C1)a\n)c"), 'a callout sets no option');
        $this->assertSame("/(?<=(?C)a\n|(?C)a{$crlf})c/u", $files("(?<=(?C)a\n)c"));
        $this->assertSame($twoLengths ? "/(?<=a{2}?(b){$anywhere})c/u" : "/(?<=a{2}?(b)\n)c/u", $files("(?<=a{2}?(b)\n)c"), 'after a lazy `?` it is a capture');
    }

    /**
     * A lookbehind is not branched where, in its CRLF copy, a way failing at
     * a break lets an atomic group or a possessive take another, or a
     * `(*ACCEPT)` ends it before its break, of another length.
     */
    public function testAnAtomicGroupThatWouldTakeAnotherWayKeepsALookbehindUnbranched(): void
    {
        $files = static fn (string $query): string => self::rewritten($query, MatchMode::Regex, WordMode::Anywhere, CaseMode::Sensitive);
        $crlf = '(?:\r\n)';
        $anywhere = '(?:\r?\n)';

        foreach ([
            "(?<=(?>\n|\nx)y)z",
            "(?<=(*atomic:a\n|a\nb)c)z",
            "(?<=(?:\n|\nx)?+y)z",
            "(?<=(?:\n|\nx){1}+y)z",
            "(?<=(?>(?>a)\n?)y)z",
            "(?<=(?<=(*asr:\n|\nx)y)z)a",
            "(?<=(*atomic_script_run:\n|\nx)y)z",
            "(?<=(?>a(?:\n|b))y)z",
            "(?<=(?>a\n{1,2})y)z",
            "(?<=(?=(?<=(?>\n|\nx)y)z)z)a",
            "(?<=(?=(?<=(?:\n|\nx)?+y)z)z)a",
            "(?<=(?=(?>(?<=\n)y|yz)a)y)z",
            "(?<=(?>a\n{1,3})y)z",
            "(?<=(?>(?<*a|bc)\n)y)z", // a non-atomic assertion is backtracked into: its choices are the group's
            "(?<=(?>(*naplb:a|bc)\n)y)z",
            "(?<=(?>\\Q\n\\E|\\Q\nx\\E)y)z",
        ] as $atomic) { // a branch failing in the CRLF copy, an atomic group takes another
            $this->assertStringNotContainsString($crlf, $files($atomic), $atomic);
        }
        $this->assertSame("/(?<=(?=(?<=b\n)x)x|(?=(?<=b{$crlf})x)x)y/u", $files("(?<=(?=(?<=b\n)x)x)y"), 'a nested lookbehind failing in one copy only: fewer matches, none new');
        $this->assertSame("/(?<=(?>a)\n|(?>a){$crlf})b/u", $files("(?<=(?>a)\n)b"), 'a break outside an atomic group');
        foreach ([
            "(?<=a(?=(?>\n|x))\n)b" => "/(?<=a(?=(?>{$anywhere}|x))\n|a(?=(?>{$anywhere}|x)){$crlf})b/u", // in a lookahead, alike in every copy
            "(?<=a(?=\n?+)\n)b" => "/(?<=a(?={$anywhere}?+)\n|a(?={$anywhere}?+){$crlf})b/u",
            "(?<=x{2}+\n)y" => "/(?<=x{2}+\n|x{2}+{$crlf})y/u", // what it repeats holds no break
            "(?<=(?>a\n{2})y)z" => "/(?<=(?>a\n{2})y|(?>a{$crlf}{2})y)z/u", // `{2}` is no choice
            "(?<=(?>(?|a)\n)y)z" => "/(?<=(?>(?|a)\n)y|(?>(?|a){$crlf})y)z/u", // nor the `|` of `(?|`
            "(?<=(?>(?(R)\n|x)y)z)q" => "/(?<=(?>(?(R)\n|x)y)z|(?>(?(R){$crlf}|x)y)z)q/u", // nor a condition's `|`
            "(?<=(?>a\n{100})y)z" => "/(?<=(?>a\n{100})y|(?>a{$crlf}{100})y)z/u",
            "(?<=(?>a\n{2,2})y)z" => "/(?<=(?>a\n{2,2})y|(?>a{$crlf}{2,2})y)z/u",
            "(?<=\n1?+)b" => "/(?<=\n1?+|{$crlf}1?+)b/u", // a `1?+` repeats the `1` only
            "(?<=\n,?+)b" => "/(?<=\n,?+|{$crlf},?+)b/u",
            "(?<=\nx?+)b" => "/(?<=\nx?+|{$crlf}x?+)b/u",
            "(?<=a\n{100}(?=b))b" => "/(?<=a\n{100}(?=b)|a{$crlf}{100}(?=b))b/u", // a `{100}` is fixed: it does not vary as typed
            "(?<=(?>a\n{1000,1000})(?=b))b" => "/(?<=(?>a\n{1000,1000})(?=b)|(?>a{$crlf}{1000,1000})(?=b))b/u",
            "(?<=(?>a\n{02,2})y)z" => "/(?<=(?>a\n{02,2})y|(?>a{$crlf}{02,2})y)z/u",
            "(?<=\n{2}1?+)b" => "/(?<=\n{2}1?+|{$crlf}{2}1?+)b/u", // the `}` of `{2}` is not this one's
            "(?<=(?>(?=a|b)a\n)y)z" => "/(?<=(?>(?=a|b)a\n)y|(?>(?=a|b)a{$crlf})y)z/u", // an assertion is atomic: its choices stay in it
            "(?<=(?>\n(?=x?))y)z" => "/(?<=(?>\n(?=x?))y|(?>{$crlf}(?=x?))y)z/u",
            "(?<=(?>(?<=a|bc)\n)y)z" => "/(?<=(?>(?<=a|bc)\n)y|(?>(?<=a|bc){$crlf})y)z/u",
            "(?<=(?>(?>a|b)\n)y)z" => "/(?<=(?>(?>a|b)\n)y|(?>(?>a|b){$crlf})y)z/u", // nor in an atomic group
            "(?<=a(?=\n(*ACCEPT))\n)b" => "/(?<=a(?={$anywhere}(*ACCEPT))\n|a(?={$anywhere}(*ACCEPT)){$crlf})b/u", // in a lookahead it ends the lookahead only
            "(?<=(?>a\n)(?=b))b" => "/(?<=(?>a\n)(?=b)|(?>a{$crlf})(?=b))b/u", // no choice in it
            "(?<=(?=(?<=c\n)x)(?=a?(?:b))x)z" => "/(?<=(?=(?<=c\n)x)(?=a?(?:b))x|(?=(?<=c{$crlf})x)(?=a?(?:b))x)z/u", // a group after a `?` is no condition
        ] as $typed => $made) {
            $this->assertSame($made, $files($typed), $typed);
        }
        foreach (["(?<=(?:x(*ACCEPT))\n)b", "(?<=(?:x(*ACCEPT:n))\n)b"] as $accept) { // a copy accepted before its break is of another length
            $this->assertSame('/'.$accept.'/u', $files($accept), $accept);
        }
    }

    /**
     * A rewritten pattern that PCRE2's auto-possessification would read
     * wrong runs under `(*NO_AUTO_POSSESS)`, a break wrapped however it is
     * spelled; one the query asks for among its leading verbs is kept.
     */
    public function testAPossessiveHoweverSpelledKeepsALookbehindUnbranched(): void
    {
        foreach ([
            "(?<=a\n?(?#c)+\n)b",
            "(?<=a\n(?#c)?+\n)b",
            "(?<=a\n?\\Q\\E+\n)b",
            "(?<=a\n{ 0,1 }+\n)b",
            "(?<=a\n{\t0,1}+\n)b",
            "(?x)(?<=a\\\n?\x85+\\\n)b",
            "(?x)(?<=a\\\n?\u{85}+\\\n)b",
            "(?x)(?<=a\\\n?\u{200E}+\\\n)b",
            "(?x)(?<=a\\\n?\u{200F}+\\\n)b",
            "(?x)(?<=a\\\n?\u{2029}+\\\n)b",
            "(?<=a\n?\\E+\n)b",
            "(?x)(?<=a\\\n?#c\n+\\\n)b",
            "(?x)(?<=a\\\n\x85?+\\\n)b",
            "(?x)(?<=a\\\n ?+\\\n)b",
            "(?x)(?<=a\\\n?\u{2028}+\\\n)b",
        ] as $possessive) {
            $files = self::rewritten($possessive, MatchMode::Regex, WordMode::Anywhere, CaseMode::Sensitive);
            $typed = self::build($possessive, MatchMode::Regex, WordMode::Anywhere, CaseMode::Sensitive);
            $this->assertSame(\preg_match($typed, "a\nb"), \preg_match($files, "a\nb"), $possessive);
        }
    }

    /**
     * A regex holding a possessive or an atomic group runs under
     * `(*NO_AUTO_POSSESS)`, as typed and rewritten: PCRE2's
     * auto-possessification makes an `x?` possessive before a group repeated
     * possessively or in an atomic group (PCRE2Project/pcre2#1100), and the
     * rewrite wraps a break in such a group.
     */
    public function testARegexRunsUnderNoAutoPossess(): void
    {
        foreach ([
            "x{1,2}\n?+x{1,2}a" => 'xxa',
            "(?<=x{1,2}\n?+x{1,2})a" => 'axxa',
            "x?\n{0,1}+xa" => 'xa',
            "x?[\nz]?+xa" => 'xa',
            "x?(?>\n?)xa" => 'xa',
            "x?(?:\n*)?+xa" => 'xa',
            'x?(?:y)?+xa' => 'xa',
            'x?(?>(?:y)?)xa' => 'xa',
            'x?(?>|y)xa' => 'xa',
            'x?(?>y?|y)xa' => 'xa',
        ] as $query => $line) {
            $bar = self::build($query, MatchMode::Regex, WordMode::Anywhere, CaseMode::Sensitive);
            $this->assertStringStartsWith('/(*NO_AUTO_POSSESS)', $bar, $query);
            $this->assertMatchesRegularExpression($bar, $line, $query);
            $this->assertMatchesRegularExpression(self::forFiles($query, MatchMode::Regex, WordMode::Anywhere, CaseMode::Sensitive), $line, $query);
        }
        $this->assertSame(
            '/(*NO_AUTO_POSSESS)(?:(?<!\w)|(?!\w))(?:a?+\E)(?:(?<!\w)|(?!\w))/u',
            self::build('a?+', MatchMode::Regex, WordMode::WholeWord, CaseMode::Sensitive),
            'first, before a whole word\'s edges',
        );
        foreach (['a+b', 'a*b', '(?:a)+b', '\\?+', '[?+]', 'a{2}b', 'a\\}+'] as $plain) { // nothing possessive, nothing atomic: no cost without JIT
            $this->assertStringNotContainsString('NO_AUTO_POSSESS', self::build($plain, MatchMode::Regex, WordMode::Anywhere, CaseMode::Sensitive), $plain);
        }
        foreach (['a?+', 'a{0,1}+', 'a*+', 'a++', 'a?(?#c)+', '(?x)a? +', '(?>a)', '(*atomic:a)', '(*asr:a)'] as $flagged) {
            $this->assertStringStartsWith('/(*NO_AUTO_POSSESS)', self::build($flagged, MatchMode::Regex, WordMode::Anywhere, CaseMode::Sensitive), $flagged);
        }
        $this->assertMatchesRegularExpression(
            self::build('(*F)|foo', MatchMode::Regex, WordMode::WholeWord, CaseMode::Sensitive),
            'a foo b',
            'a control verb is a branch\'s, not hoisted before the edge',
        );
        $this->assertMatchesRegularExpression(
            self::build('(*NO_START_OPT)foo', MatchMode::Regex, WordMode::WholeWord, CaseMode::Sensitive),
            'a foo b',
            'an option verb is hoisted before the edge',
        );
        $this->assertMatchesRegularExpression(self::build('(*CASELESS_RESTRICT)foo', MatchMode::Regex, WordMode::WholeWord, CaseMode::Sensitive), 'a foo b', 'a newer one too (10.43+)');
        $this->assertMatchesRegularExpression(self::build('(*UTF8)foo', MatchMode::Regex, WordMode::WholeWord, CaseMode::Sensitive), 'a foo b', 'one whose name holds a digit');
        // A control verb stays in its branch (only what fails to compile unhoisted is hoisted): before the edge, `(*COMMIT)` gave up at `xfoo`, `(*ACCEPT)` took inside a word.
        $this->assertMatchesRegularExpression(self::build('(*COMMIT)foo', MatchMode::Regex, WordMode::WholeWord, CaseMode::Sensitive), 'xfoo foo', 'a control verb stays');
        $this->assertSame(6, \preg_match_all(self::build('(*ACCEPT)foo', MatchMode::Regex, WordMode::WholeWord, CaseMode::Sensitive), 'a foo b'), 'accepted only at an edge');
        $this->assertMatchesRegularExpression(self::build('.+\R', MatchMode::Regex, WordMode::Anywhere, CaseMode::Sensitive), "xa\f", '`\R` is an atomic group');
        $this->assertStringStartsWith('/(*NO_AUTO_POSSESS)', self::build('a\X', MatchMode::Regex, WordMode::Anywhere, CaseMode::Sensitive), '`\X` is one too');
        $this->assertSame(
            1,
            \substr_count(self::build('(*UTF)(*NO_AUTO_POSSESS)x?\n?+xa', MatchMode::Regex, WordMode::Anywhere, CaseMode::Sensitive), 'NO_AUTO_POSSESS'),
            'asked for already, among the leading verbs',
        );
        $this->assertStringStartsWith(
            '/(*NO_AUTO_POSSESS)',
            self::build("(?x)a?\x85+", MatchMode::Regex, WordMode::Anywhere, CaseMode::Sensitive),
            'Latin-1: NEL a byte, layout, the `?+` possessive',
        );
        $this->assertSame('/x\(\?\:y\)\?\+xa/u', self::build('x(?:y)?+xa', MatchMode::Literal, WordMode::Anywhere, CaseMode::Sensitive), 'a literal holds no group');
    }

    /**
     * A lookbehind holding what reads past its end is never read as
     * anywhere: of more than one length, it ends the subject where it ends.
     */
    public function testWhatReadsPastALookbehindsEndKeepsItAsTyped(): void
    {
        $files = static fn (string $query): string => self::rewritten($query, MatchMode::Regex, WordMode::Anywhere, CaseMode::Sensitive);
        $twoLengths = SearchPattern::compiles('/(?<=a(?:\r?\n))b/u');
        $anywhere = '(?:\r?\n)';

        foreach ([
            "(?<=(a)\n(?=b))b",
            "(?<=(a)\n(?=x(*THEN)|b))b",
            "(?<=(a)(*pla:\n)\n)b",
            "(?<=(a)\n(?!c))b",
            "(?<=(a)\n\\b)b",
            "(?<=(a)\n\\B)b",
            "(?<=(a)\n$)b",
            "(?<=(a)\n\\z)b",
            "(?<=(a)\n\\Z)b",
            "(?<=(a)\n(?1))b",
            "(?<=(a)\n(?-1))b",
            "(?<=(?<n>a)\n(?&n))b",
            "(?<=(?P<n>a)\n(?P>n))b",
            "(?<=(a)\n\\g<1>)b",
            "(?<=(a)\n\\g'1')b",
            "(?m)(?<=(a)\n^)b",
            "(?<=(?:x\n|yz)(?=b))b",
            "(?<=(?:x\\Q\n\\E|yz)$)b",
            "(?<=(?:(?:x\n)|yz)(?=b))b",
        ] as $ahead) { // what reads past a lookbehind of two lengths sees its end as the subject's
            $this->assertSame('/'.$ahead.'/u', $files($ahead), $ahead);
        }
        $this->assertMatchesRegularExpression($files("(?<=(a)\n(?=b))b"), "a\nb");
        $this->assertMatchesRegularExpression($files("(?<=(a)\n\\b)b"), "a\nb");
        $this->assertMatchesRegularExpression($files("(?m)(?<=(a)\n^)b"), "a\nb");
        $this->assertMatchesRegularExpression($files("(?<=(?:x\n|yz)(?=b))b"), "x\nb");
        $crlf = '(?:\r\n)';
        foreach (['(?=b)', '$', '(?:a|b)'] as $after) { // where a break in branches has one length, as typed, or nothing reads past it
            foreach (["(?<=a\n{$after})b" => "(?<=a\n{$after}|a{$crlf}{$after})b", "(?<=(?:a\n){2}{$after})b" => "(?<=(?:a\n){2}{$after}|(?:a{$crlf}){2}{$after})b"] as $query => $branched) {
                $this->assertSame('/'.$branched.'/u', $files($query), $query);
            }
        }
        $this->assertSame("/(?<=(?:x\n|yz)c|(?:x{$crlf}|yz)c)b/u", $files("(?<=(?:x\n|yz)c)b"), 'nothing reads past it: branched');
        $this->assertSame("/(?<=(?:x|yz)\n(?=b))b/u", $files("(?<=(?:x|yz)\n(?=b))b"), 'branches of their own lengths: it may vary as typed');
        $this->assertSame("/(?<=(?:a\n){2}(?=b)|(?:a{$crlf}){2}(?=b))b/u", $files("(?<=(?:a\n){2}(?=b))b"), 'a `{2}` repeats a fixed count');
        $this->assertSame("/(?<=(?|x\n)\\b|(?|x{$crlf})\\b)b/u", $files("(?<=(?|x\n)\\b)b"), 'the `|` of `(?|` opens a group: no branch');
        $this->assertSame(
            "/(?<=a\n(?=b{$anywhere}|c)|a{$crlf}(?=b{$anywhere}|c))b/u",
            $files("(?<=a\n(?=b\n|c))b"),
            "an assertion's branches are of no length; in a lookahead a break is read as anywhere",
        );
        $this->assertDoesNotMatchRegularExpression($files("(?<=x(?!\nz)\n)z"), "x\nz", 'no copy mixes a `(?!` break with another: as typed on an LF line');
        $this->assertMatchesRegularExpression($files("(?<=x(?!\nq)\n)z"), "x\r\nz");
        $this->assertDoesNotMatchRegularExpression($files("(?<=x(?!\nq)\n)."), "x\r\nq");
        foreach ([
            "(?<=(?!(?<=b\n))x\n)z",
            "(?<=(?(?<=b\n)x|y)\n)z",
            "(?<=(*nlb:b\n)x)y",
            "(?<=(?>(?<=b\n)x|xy))z",
            "(?<=(?:(?<=b\n)xy|x)(*THEN)y|q)z",
            "(?<=a(?:.){2}(?<=(?:\n\b|x\b$)))ba",
            "(?<=x(?<=(?:b\n|c)(?=x))x)z",
        ] as $nested) { // a break in a nested lookbehind where a copy failing there would take another way, or of two lengths reads past its end
            $this->assertStringNotContainsString($crlf, $files($nested), $nested);
        }
        $this->assertMatchesRegularExpression($files("(?<=\n?\n(?:(?<=(*THEN)\n?)(*THEN)|xx))a"), "a\na", 'a (*THEN) in a nested lookbehind: of two lengths, as anywhere, it would fail it');
        foreach (["(?<!(?<=ba?(*THEN))\n)a", "(?<!(?=(?<=b?a?(*THEN)))\n)a"] as $then) { // copied, the copies' `|` would hold it
            $this->assertStringNotContainsString($crlf, $files($then), $then);
        }
        foreach (["(?<=(a)\n[[:<:]])b", "(?<=(a)\n[[:>:]])b"] as $perl) { // Perl's word boundaries read past the end
            $this->assertSame('/'.$perl.'/u', $files($perl), $perl);
        }
        $this->assertSame("/(?<=^(?:a\n|bc)|^(?:a{$crlf}|bc))x/u", $files("(?<=^(?:a\n|bc))x"), 'with no (?m), `^` reads no character after it');
        $this->assertSame($twoLengths ? "/(?<=^(a){$anywhere})x/u" : "/(?<=^(a)\n)x/u", $files("(?<=^(a)\n)x"));
        $this->assertSame("/(?<=^(?:a\n|bc))x(?m)/u", $files("(?<=^(?:a\n|bc))x(?m)"), 'with one anywhere, it may');
        foreach (["(*CRLF)(?<=(a)\n.)c", "(*CRLF)(?<=(a)\n\\N)c", "(*CRLF)(?<=(?:x\n|yz).)c"] as $crlfDot) { // under (*CRLF) a `.` at a CR reads on
            $this->assertSame('/'.$crlfDot.'/u', $files($crlfDot), $crlfDot);
        }
        $this->assertSame(
            $twoLengths ? "/(*ANYCRLF)(?<=(a){$anywhere}.)c/u" : "/(*ANYCRLF)(?<=(a)\n.)c/u",
            $files("(*ANYCRLF)(?<=(a)\n.)c"),
            'under (*ANYCRLF) it takes no CR, reading nothing past it',
        );
        foreach ([
            "(?<!(*THEN)\na?)b",
            "(?<=(*THEN)a{1,2}\n)b",
            "(?<=a(*THEN)(?:x\n|y))b",
            "(?<!(*THEN)\n\\R)b",
            "(?P<n>a?)(?<!(*THEN)\n(?P=n))b",
            "(?<!(*THEN)\n\\(?)b",
            "(?<!(*THEN)\n\\X)b",
            "(a?)(?<!(*THEN)\n\\1)b",
            "(?<n>a?)(?<!(*THEN)\n\\k<n>)b",
            "(a?)(?<!(*THEN)\n\\g{1})b",
            "(?<=(*THEN)\n(?1))b(a|bc)",
            "(?<=(*THEN)\n(?&n))b(?<n>a|bc)",
            "(?<=(*THEN)\n(?P>n))b(?P<n>a|bc)",
            "(?<=(*THEN)\n(?+1))b(a|bc)",
            "(?<=(*THEN)\n\\g<1>)b(a|bc)",
            "(a)?(?<!(*THEN)\n(?(1)a))b",
        ] as $varies) { // a loose (*THEN) the copies' `|` would hold, the lookbehind of more than one length as typed
            $this->assertSame('/'.$varies.'/u', $files($varies), $varies);
        }
        $this->assertSame("/(?<=(*THEN)(?>a)\n|(*THEN)(?>a){$crlf})b/u", $files("(?<=(*THEN)(?>a)\n)b"), 'the `?` of `(?>` is no quantifier');
        $this->assertSame("/(?<=(*THEN)\\x41\\d\n|(*THEN)\\x41\\d{$crlf})b/u", $files("(?<=(*THEN)\\x41\\d\n)b"), 'an escape of one character is of one length');
        foreach (["(*CRLF)(?s)(?<=(x)\n.)c", "(*CRLF)(?is)(?<=(x)\n.)c", "(*CRLF)(*UTF8)(?s)(?<=(x)\n.)c"] as $dotAll) { // a `(?s)` on throughout: a `.` takes a CR, reading nothing past it
            $this->assertSame($twoLengths ? '/'.\str_replace("\n", $anywhere, $dotAll).'/u' : '/'.$dotAll.'/u', $files($dotAll), $dotAll);
        }
        foreach ([
            "(*CRLF)(?-s)(?<=(x)\n.)c",
            "(*CRLF)(?s:z)(?<=(x)\n.)c",
            "(*CRLF)\\Q(?s)\\E(?<=(x)\n.)c",
            "(*CRLF)(?s)(?<=(x)\n.)c(?-s)",
            "(*CRLF)(?s)(?<=(x)\n.)c(?^)",
            "(*CRLF)a(?s)(?<=(x)\n.)c",
            "(*CRLF)(?s)(?<=(x)\n\\N)c",
        ] as $dotReads) { // elsewhere, not followed: a `.` reads on
            $this->assertSame('/'.$dotReads.'/u', $files($dotReads), $dotReads);
        }
        $this->assertSame("/(?<=(*THEN)\n(?|a)|(*THEN){$crlf}(?|a))b/u", $files("(?<=(*THEN)\n(?|a))b"), 'the `|` of `(?|` opens a group: of one length');
        $this->assertSame("/(?<=(?:x(?=y{$anywhere}))c)b/u", $files("(?<=(?:x(?=y\n))c)b"), 'a break in an assertion is of no length either: one form, in every PCRE');
        $this->assertSame("/(?<=(?:x(?=y\n)|z)c)b/u", $files("(?<=(?:x(?=y\n)|z)c)b"), 'a `|` counts as varying, its branches of one length or not: not measured');
        $this->assertSame("/(?<=(?<=b\n|c)x(?=y)|(?<=b{$crlf}|c)x(?=y))y/u", $files("(?<=(?<=b\n|c)x(?=y))y"), 'nor in a lookbehind');
        $this->assertMatchesRegularExpression($files("(?<=(?=(?:x\n|yz))x\n)b"), "x\r\nb", "nor a group's in an assertion");
        foreach (["(?<=(?:\n|a)(*THEN)c|z)b", "(?<=a|(?:x\n|yz)(*THEN)c)b"] as $then) { // a break in branches before a held (*THEN): in the CRLF copy its branch fails early, and another is tried
            $this->assertStringNotContainsString($crlf, $files($then), $then);
        }
        $this->assertSame("/(?<=(*THEN)\n(?(*pla:a)bc))x/u", $files("(?<=(*THEN)\n(?(*pla:a)bc))x"), 'a condition spelled alpha varies too');
        foreach (["(?<=(?(?=a)a\n)(?=b))z", "(?<=ca?(?!\\b\n)\n|(?=b))z", "(?<=(?(?=a)a\n)(?=(?:b\n|a)))z"] as $varies) { // what reads past the end of one that may vary as typed: its copies would read it otherwise
            $this->assertSame('/'.$varies.'/u', $files($varies), $varies);
        }
        $this->assertDoesNotMatchRegularExpression($files("(?<=(?(?=a)a\n)(?=(?:b\n|a)))z"), "\ncb\nbzzz");
        $this->assertSame("/(?<=a\n|yz(?:c)(?=b)|a{$crlf}|yz(?:c)(?=b))b/u", $files("(?<=a\n|yz(?:c)(?=b))b"), "the lookbehind's own branches");
        foreach (["(?=(?<=(a)\n)b)", "(?<=(a)\n\\G)b", "(?<=(a)\n[$])b", "(?<=(a)\n\\\\b)b", "(?<=(a)\n\\g{1})b", "(?<=(a)\n\\Q$\\E)b", "(?<=(a)\nx?-)b"] as $inside) { // in a lookahead, or reading nothing past it
            $this->assertSame($twoLengths ? '/'.\str_replace("\n", $anywhere, $inside).'/u' : '/'.$inside.'/u', $files($inside), $inside);
        }
        $this->assertSame($twoLengths ? "/(?<=(a){$anywhere}x?+)b/u" : "/(?<=(a)\nx?+)b/u", $files("(?<=(a)\nx?+)b"), 'a possessive on an atom of its own: no (*NO_AUTO_POSSESS)');
        $this->assertSame($twoLengths ? "/(?<=(a)\n(?=b))b(?<=(b){$anywhere})c/u" : "/(?<=(a)\n(?=b))b(?<=(b)\n)c/u", $files("(?<=(a)\n(?=b))b(?<=(b)\n)c"), 'each lookbehind its own');
    }

    /**
     * `(?x)` is in effect where PCRE scopes it — to its group's end, inside
     * `(?x:…)`, off after `(?-x)` or `(?^)` — and is text in brackets; a
     * break typed under it is layout, anywhere else the file's. A break is
     * one atom, so a quantifier repeats it whole; in brackets its `\r` ends
     * no range.
     *
     * @return iterable<string, array{string, string, bool}>
     */
    public static function typedBreaks(): iterable
    {
        foreach ([
            ["(?x:a)\nb",                     "a\r\nb",     true],
            ["((?x)a)\nb",                    "a\r\nb",     true],
            ["(?x)(?-x)a\nb",                 "a\r\nb",     true],
            ["(?x)(?^)a\nb",                  "a\r\nb",     true],
            ["(?x)(?^x)a\nb",                 'ab',         true],
            ["(?x-i)a\nb",                    'ab',         true],
            ["(?i)(?x)a\nb",                  'AB',         true],
            ["(?i)a\nb",                      "A\r\nB",     true],
            ["[(?x)]a\nb",                    "xa\r\nb",    true],
            ["\\\\(?x)a\n{2}",                '\aa',        true],
            ["(?x)a # (\nb",                  'ab',         true],
            ["(?#c)a\nb",                     "a\r\nb",     true],
            ["(?#x)a\nb",                     "a\r\nb",     true],
            ["(?x)((?-x)a#)\nb",              'a#b',        true],
            ['[ab]x',                         "\rx",        false],
            ["(*ANY)(?x)^a#c\x85(?-x)\nb",    "a\r\nb",     true], // not UTF-8: NEL is the byte, and ends the comment
            ["(*ANY)(?x)^a#Å(?-x)\nb",        'ab',         true], // UTF-8: Å's \x85 is no NEL
            ["^(?C\"x\")a\nb",                "a\r\nb",     true],
            ["^(?C{x})a\nb",                  "a\r\nb",     true],
            ["^(?x)(?C\"-x\")a\nb",           'ab',         true],
            ["^(?x)(?C\"\n#\")(?-x)a\nb",     "a\r\nb",     true],
            ["^(?C{a}}b})c\nd",               "c\r\nd",     true],
            ["^(?x)(?C{}}#})(?-x)a\nb",       "a\r\nb",     true],
            ["(*CRLF)(?x)a#b\n(?-x)\r\n\nc",  'ac',         true],
            ["(*CR)(?x)a#b\r(?-x)\nc",        "a\r\nc",     true],
            ["(*ANYCRLF)(?x)a#b\r(?-x)\nc",   "a\r\nc",     true],
            ["(*CRLF)(?x)a#b\nc\r\n(?-x)\nd", "a\r\nd",     true],
            ["(*CRLF)(*LF)(?x)a#b\n(?-x)\nc", "a\r\nc",     true],
            ["(*ANY)(?x)a#b\x0b(?-x)\nc",     "a\r\nc",     true],
            ["(*NUL)(?x)a#b\x00(?-x)\nc",     "a\r\nc",     true],
            ["^(?x:(?C\"#\"))\nb",            "\r\nb",      true],
            ["^(?x:(?C{#}))\nb",              "\r\nb",      true],
            ["^(?x:(?C\"\"\"#\"))\nb",        "\r\nb",      true],
            ["(*atomic:a\nb)",                "a\r\nb",     true],
            ["(?x:(*atomic:(a))\nb)",         'ab',         true],
            ["(*MARK:a\nb)x",                 'x',          true],
            ["[\\Q]\\E\n]",                   '?',          false],
            ["[\\Q]\\E\n]",                   ']',          true],
            ["[\n-]x",                        '-x',         true],
            ["[\n-]x",                        "\x0bx",      false],
            ["[\na-]x",                       '-x',         true],
            ["^[^\n]+$",                      "ab\r",       false],
            ["^[^\n]+$",                      'ab',         true],
            ["a\\\nb",                        "a\r\nb",     true],
            ["(?x)a\\\nb",                    "a\r\nb",     true],
            ["(?x:\\c()\nb",                  "h\r\nb",     true],
            ["^[[:]a\nb[:]c]$",               "[a\r\nb:c]", true],
            ["(?xx)[a\n]b",                   "\rb",        true], // (?xx) lays out space and tab in brackets, never a break
            ["(?xx)[a\n]b",                   'ab',         true],
            ["(?xx)(?x)[a\n]b",               "\rb",        true],
            ["(?xx)(?i)[a\n]b",               "\rb",        true],
            ["(?xx)(?-x)[a\n]b",              "\rb",        true],
            ["(?x:(?#()a)\nb",                "a\r\nb",     true],
            ["(?x:a # )\nb)",                 'ab',         true],
            ["a\n+b",                         "a\r\n\r\nb", true],
            ["[\t-\n]x",                      "\x0bx",      false],
            ["[\t-\n]x",                      "\rx",        true],
            ["[\t-\n]x",                      "\tx",        true],
        ] as [$query, $line, $matches]) {
            yield \json_encode([$query, $line], \JSON_THROW_ON_ERROR | \JSON_INVALID_UTF8_SUBSTITUTE) => [$query, $line, $matches];
        }
    }

    #[DataProvider('typedBreaks')]
    public function testATypedLineBreakIsReadWhereItStands(string $query, string $line, bool $matches): void
    {
        $pattern = self::rewritten($query, MatchMode::Regex, WordMode::Anywhere, CaseMode::Sensitive);

        $this->assertTrue(SearchPattern::compiles($pattern), $pattern);
        $this->assertSame($matches, 1 === \preg_match($pattern, $line), $pattern);
    }

    /** A whole word splits no word at either edge: a non-word edge of the query is an edge already. */
    public function testAWholeWordSplitsNoWord(): void
    {
        $word = static fn (string $query): string => self::build($query, MatchMode::Literal, WordMode::WholeWord, CaseMode::Sensitive);

        $this->assertMatchesRegularExpression($word('$foo'), '    $foo = 1;');
        $this->assertMatchesRegularExpression($word('$foo'), 'a$foo');
        $this->assertMatchesRegularExpression($word('->save'), '$this->save();');
        $this->assertMatchesRegularExpression($word('foo('), 'foo(1)');
        $this->assertMatchesRegularExpression($word('::create'), 'Foo::create()');
        $this->assertDoesNotMatchRegularExpression($word('$foo'), '$foobar');
        $this->assertDoesNotMatchRegularExpression($word('foo'), 'foobar');
        $this->assertDoesNotMatchRegularExpression($word('foo'), 'afoo');
        $this->assertMatchesRegularExpression($word('foo'), 'a foo.');
    }

    /** `/` delimits the built pattern, so a regex of a path is a path — not a bad regex. */
    public function testARegexSlashIsTheUsersNotTheDelimiter(): void
    {
        $build = static fn (string $query): string => self::bare(self::build($query, MatchMode::Regex, WordMode::Anywhere, CaseMode::Sensitive));

        $this->assertSame('/src\/Fo+/u', $build('src/Fo+'));
        $this->assertMatchesRegularExpression($build('src/Fo+'), 'src/Foo');
        $this->assertSame('/a\/b/u', $build('a\/b'), 'already escaped: kept as typed');
        $this->assertSame('/a\\\\\/b/u', $build('a\\\\/b'), 'an escaped backslash, then a bare slash');
        $this->assertMatchesRegularExpression($build('a\\\\/b'), 'a\/b');
        $this->assertSame('/a\.b\/\//u', $build("a\\.b//"), 'other escapes untouched, every bare slash escaped');
    }

    /** Inside `\Q…\E` every character is literal, so a slash there is closed out of the quote, not given a backslash. */
    public function testASlashInsideAQuoteIsStillASlash(): void
    {
        $build = static fn (string $query): string => self::bare(self::build($query, MatchMode::Regex, WordMode::Anywhere, CaseMode::Sensitive));

        $this->assertSame('/\Qa\E\/\Qb\E/u', $build('\Qa/b\E'));
        $this->assertMatchesRegularExpression($build('\Qa/b\E'), 'a/b');
        $this->assertDoesNotMatchRegularExpression($build('\Qa/b\E'), 'a\/b');
        $this->assertMatchesRegularExpression($build('\Q/\E+'), '//', 'the quote closed only around the slash: what follows it is still regex');
        $this->assertSame('/\\\\Q\//u', $build('\\\\Q/'), 'an escaped backslash before a Q opens no quote');
    }

    /** Ignoring case folds É to é as it folds E to e; a line that is not UTF-8 is still searched, byte for byte. */
    public function testIgnoringCaseFoldsEveryLetterAndALatin1LineIsStillSearched(): void
    {
        $pattern = self::build('CAFÉ', MatchMode::Literal, WordMode::Anywhere, CaseMode::Insensitive);

        $this->assertMatchesRegularExpression($pattern, 'un café noir');
        $this->assertMatchesRegularExpression(self::build('café', MatchMode::Literal, WordMode::WholeWord, CaseMode::Sensitive), 'un café noir', 'é is a letter to \\b');
        $latin1 = "un caf\xe9 noir, CAFE";
        $this->assertMatchesRegularExpression(
            SearchPattern::fit(self::build('cafe', MatchMode::Literal, WordMode::Anywhere, CaseMode::Insensitive), $latin1),
            $latin1,
            'a Latin-1 line is matched byte for byte',
        );
        $this->assertSame($pattern, SearchPattern::fit($pattern, subject: 'café'), 'a UTF-8 line keeps the Unicode pattern');
    }

    /** Find in Files' pattern for $query, without the `(*NO_AUTO_POSSESS)` a possessive regex leads with: what the rewrite made. */
    private static function rewritten(string $query, MatchMode $match, WordMode $word, CaseMode $case): string
    {
        return self::bare(self::forFiles($query, $match, $word, $case));
    }

    /**
     * A match PCRE2 10.45–10.49's JIT start scan would skip is found: where
     * this PHP's misses, a regex runs without the scan — save one holding
     * `(*COMMIT)`, which the scan lets skip ahead, or one already asking.
     */
    public function testAMatchTheStartScanWouldSkipIsFound(): void
    {
        $misses = 0 === \preg_match('/foo\d{2}|bar/u', subject: 'bar');
        foreach (['foo\d{2}|bar' => 'bar', 'é\h{2}y|a' => 'a', '€?é\d{2}é?\w' => 'aé12b', 'ab \d{2}|cde \d{2}' => 'cde 12'] as $query => $line) {
            $bar = SearchPattern::build($query, MatchMode::Regex, WordMode::Anywhere, CaseMode::Insensitive);
            $this->assertSame($misses, \str_starts_with($bar, '/'.SearchPattern::NO_START_OPT), $query);
            $this->assertMatchesRegularExpression($bar, $line, $query);
            $this->assertMatchesRegularExpression(SearchPattern::forFiles($query, MatchMode::Regex, WordMode::Anywhere, CaseMode::Insensitive), $line, $query);
        }
        $this->assertSame('/'.\preg_quote('a\d{2}', delimiter: '/').'/u', SearchPattern::build('a\d{2}', MatchMode::Literal, WordMode::Anywhere, CaseMode::Sensitive), 'a literal is no regex');
        $this->assertMatchesRegularExpression(
            SearchPattern::build('(*COMMIT)abc', MatchMode::Regex, WordMode::Anywhere, CaseMode::Sensitive),
            'xyzabc',
            'the scan lets a leading (*COMMIT) skip ahead',
        );
        $this->assertMatchesRegularExpression(SearchPattern::build('(*COMMIT:m)abc', MatchMode::Regex, WordMode::Anywhere, CaseMode::Sensitive), 'xyzabc', 'named too');
        $this->assertSame('/(*NO_START_OPT)a|b/u', SearchPattern::build('(*NO_START_OPT)a|b', MatchMode::Regex, WordMode::Anywhere, CaseMode::Sensitive), 'asked once');
        $this->assertSame('', SearchPattern::noStartOpt('(*UCP)(*NO_START_OPT)a'), 'asked after another verb');
        $this->assertSame(SearchPattern::NO_START_OPT, SearchPattern::noStartOpt('a(*NO_START_OPT)'), 'not leading: no verb, text a PCRE refuses');
    }

    /** $pattern as built, without the `(*NO_START_OPT)` this PHP's PCRE decides ({@see testAMatchTheStartScanWouldSkipIsFound()}). */
    private static function build(string $query, MatchMode $match, WordMode $word, CaseMode $case): string
    {
        return self::scanned(SearchPattern::build($query, $match, $word, $case));
    }

    /** {@see SearchPattern::forFiles()}, as {@see build()}. */
    private static function forFiles(string $query, MatchMode $match, WordMode $word, CaseMode $case): string
    {
        return self::scanned(SearchPattern::forFiles($query, $match, $word, $case));
    }

    private static function scanned(string $pattern): string
    {
        return (string) \preg_replace('~^/((?:\(\*NO_AUTO_POSSESS\))?)\(\*NO_START_OPT\)~', replacement: '/$1', subject: $pattern);
    }

    /** $pattern without the `(*NO_AUTO_POSSESS)` a regex leads with ({@see testARegexRunsUnderNoAutoPossess()}). */
    private static function bare(string $pattern): string
    {
        return \str_starts_with($pattern, '/'.SearchPattern::NO_AUTO_POSSESS) ? '/'.\substr($pattern, \strlen('/'.SearchPattern::NO_AUTO_POSSESS)) : $pattern;
    }
}
