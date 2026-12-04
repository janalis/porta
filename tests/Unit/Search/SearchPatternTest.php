<?php

declare(strict_types=1);

namespace Porta\Tests\Unit\Search;

use PHPUnit\Framework\TestCase;
use Porta\Search\CaseMode;
use Porta\Search\MatchMode;
use Porta\Search\SearchPattern;
use Porta\Search\WordMode;

final class SearchPatternTest extends TestCase
{
    public function testBuildsTheFourOptionCombinations(): void
    {
        $this->assertSame('/a\+b/iu', SearchPattern::build('a+b', MatchMode::Literal, WordMode::Anywhere, CaseMode::Insensitive), 'literal queries are quoted');
        $this->assertSame('/a+b/u', SearchPattern::build('a+b', MatchMode::Regex, WordMode::Anywhere, CaseMode::Sensitive), 'regex queries pass through');
        $this->assertSame('/(?:(?<!\w)|(?!\w))(?:foo)(?:(?<!\w)|(?!\w))/iu', SearchPattern::build('foo', MatchMode::Literal, WordMode::WholeWord, CaseMode::Insensitive));
        $this->assertSame('/(?:(?<!\w)|(?!\w))(?:fo+\E)(?:(?<!\w)|(?!\w))/u', SearchPattern::build('fo+', MatchMode::Regex, WordMode::WholeWord, CaseMode::Sensitive));
    }

    /** A regex is wrapped as a whole word only if it compiles alone, and an unclosed `\Q` does not quote the edge. */
    public function testWholeWordWrapsOnlyARegexThatCompilesAndClosesItsQuote(): void
    {
        $quoted = SearchPattern::build('\Qa.b', MatchMode::Regex, WordMode::WholeWord, CaseMode::Sensitive);
        $this->assertTrue(SearchPattern::compiles($quoted));
        $this->assertMatchesRegularExpression($quoted, 'x a.b y');
        $this->assertDoesNotMatchRegularExpression($quoted, 'xa.b');

        $this->assertFalse(SearchPattern::compiles(SearchPattern::build('foo)|(bar', MatchMode::Regex, WordMode::WholeWord, CaseMode::Sensitive)), 'still a bad regex');
        $wide = SearchPattern::build('\x{100}', MatchMode::Regex, WordMode::WholeWord, CaseMode::Sensitive);
        $this->assertDoesNotMatchRegularExpression($wide, 'xĀ', 'a regex only /u compiles is wrapped: checked with /u');
        $latin1 = SearchPattern::build("caf\xe9", MatchMode::Regex, WordMode::WholeWord, CaseMode::Sensitive);
        $this->assertDoesNotMatchRegularExpression($latin1, "xcaf\xe9", 'a regex not UTF-8 is wrapped too, checked as it is built: byte for byte');
    }

    /**
     * A regex valid alone stays valid as a whole word: a leading verb goes
     * before the edge, an `(?x)` comment running to the end is closed by a
     * line break.
     */
    public function testWholeWordKeepsAValidRegexValid(): void
    {
        foreach (['(*UCP)foo', '(*CRLF)(*UTF)foo', '(*LIMIT_MATCH=1000)foo', '(?x)foo # c', "(?x)fo # c\no"] as $regex) {
            $word = SearchPattern::build($regex, MatchMode::Regex, WordMode::WholeWord, CaseMode::Sensitive);
            $this->assertTrue(SearchPattern::compiles($word), $regex);
            $this->assertMatchesRegularExpression($word, 'a foo b', $regex);
            $this->assertDoesNotMatchRegularExpression($word, 'a foobar b', $regex);
        }
        $this->assertStringNotContainsString("\n", SearchPattern::build('foo # c', MatchMode::Regex, WordMode::WholeWord, CaseMode::Sensitive), 'a `#` is text outside (?x): no break added');
    }

    /**
     * A line break typed into a query searching files is the file's, CRLF or
     * not — wherever it was typed: outside a quote, inside one, in brackets.
     * A regex's own `\n` is its own, and under `(?x)` a typed break is layout.
     */
    public function testATypedLineBreakIsTheFilesWhereverItIsTyped(): void
    {
        $files = static fn (string $query, MatchMode $match = MatchMode::Regex, WordMode $word = WordMode::Anywhere): string => SearchPattern::forFiles($query, $match, $word, CaseMode::Sensitive);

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
    }

    /** A whole word splits no word at either edge: a non-word edge of the query is an edge already. */
    public function testAWholeWordSplitsNoWord(): void
    {
        $word = static fn (string $query): string => SearchPattern::build($query, MatchMode::Literal, WordMode::WholeWord, CaseMode::Sensitive);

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
        $build = static fn (string $query): string => SearchPattern::build($query, MatchMode::Regex, WordMode::Anywhere, CaseMode::Sensitive);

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
        $build = static fn (string $query): string => SearchPattern::build($query, MatchMode::Regex, WordMode::Anywhere, CaseMode::Sensitive);

        $this->assertSame('/\Qa\E\/\Qb\E/u', $build('\Qa/b\E'));
        $this->assertMatchesRegularExpression($build('\Qa/b\E'), 'a/b');
        $this->assertDoesNotMatchRegularExpression($build('\Qa/b\E'), 'a\/b');
        $this->assertMatchesRegularExpression($build('\Q/\E+'), '//', 'the quote closed only around the slash: what follows it is still regex');
        $this->assertSame('/\\\\Q\//u', $build('\\\\Q/'), 'an escaped backslash before a Q opens no quote');
    }

    /** Ignoring case folds É to é as it folds E to e; a line that is not UTF-8 is still searched, byte for byte. */
    public function testIgnoringCaseFoldsEveryLetterAndALatin1LineIsStillSearched(): void
    {
        $pattern = SearchPattern::build('CAFÉ', MatchMode::Literal, WordMode::Anywhere, CaseMode::Insensitive);

        $this->assertMatchesRegularExpression($pattern, 'un café noir');
        $this->assertMatchesRegularExpression(SearchPattern::build('café', MatchMode::Literal, WordMode::WholeWord, CaseMode::Sensitive), 'un café noir', 'é is a letter to \\b');
        $latin1 = "un caf\xe9 noir, CAFE";
        $this->assertMatchesRegularExpression(
            SearchPattern::fit(SearchPattern::build('cafe', MatchMode::Literal, WordMode::Anywhere, CaseMode::Insensitive), $latin1),
            $latin1,
            'a Latin-1 line is matched byte for byte',
        );
        $this->assertSame($pattern, SearchPattern::fit($pattern, subject: 'café'), 'a UTF-8 line keeps the Unicode pattern');
    }
}
