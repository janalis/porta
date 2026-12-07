<?php

declare(strict_types=1);

namespace Porta\Tests\Unit\Search;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Porta\Search\CaseMode;
use Porta\Search\ExactRepeats;
use Porta\Search\GrepPcre;
use Porta\Search\MatchMode;
use Porta\Search\SearchPattern;
use Porta\Search\WordMode;

/** A type repeated at least twice is spelled as copies: PCRE2 10.45–10.49's JIT skips matches after one. */
final class ExactRepeatsTest extends TestCase
{
    /** @return iterable<string, array{string, string}> */
    public static function spellings(): iterable
    {
        yield 'exact' => ['\d{2}', '\d\d{1}'];
        yield 'at least' => ['.{3,}', '....*'];
        yield 'between' => ['\w{2,4}', '\w\w\w{0,2}'];
        yield 'between, equal' => ['\s{2,2}', '\s\s{1}'];
        yield 'lazy, exact' => ['\h{2}?', '\h\h{1}?'];
        yield 'lazy, at least' => ['\v{2,}?', '\v\v\v*?'];
        yield 'possessive' => ['\R{2,3}+', '\R\R\R{0,1}+'];
        yield 'every type' => ['\D{2}\W{2}\S{2}\H{2}\V{2}\N{2}\X{2}\C{2}', '\D\D{1}\W\W{1}\S\S{1}\H\H{1}\V\V{1}\N\N{1}\X\X{1}\C\C{1}'];
        yield 'a property' => ['\p{Lu}{2}\pL{2}\P{Nd}{2}', '\p{Lu}\p{Lu}{1}\pL\pL{1}\P{Nd}\P{Nd}{1}'];
        yield 'sixteen' => ['\d{16}', \str_repeat('\d', 15).'\d{1}'];
        yield 'past sixteen' => ['\d{17}', '\d{17}'];
        yield 'once' => ['\d{1}\d{1,3}\d{0,2}', '\d{1}\d{1,3}\d{0,2}'];
        yield 'fewer than it least' => ['\d{3,2}', '\d{3,2}'];
        yield 'a character, a class, a group' => ['a{2}[ab]{2}(?:a){2}\N{U+41}{2}', 'a{2}[ab]{2}(?:a){2}\N{U+41}{2}'];
        yield 'quoted, an escaped backslash' => ['\Q\d{2}\E\\\\d{2}', '\Q\d{2}\E\\\\d{2}'];
        yield 'in brackets' => ['[\d{2}]', '[\d{2}]'];
        yield 'spaced, laid out' => ['\d{ 2}(?x)\d {2}', '\d{ 2}(?x)\d {2}'];
        yield 'no count' => ['\d{,2}\d{2\d{a}\d{', '\d{,2}\d{2\d{a}\d{'];
        yield 'no brace' => ['\d22}', '\d22}'];
        yield 'in a lookbehind' => ['(?<=\d{2})x', '(?<=\d\d{1})x'];
    }

    #[DataProvider('spellings')]
    public function testATypeRepeatedIsSpelledAsCopies(string $regex, string $spelled): void
    {
        $this->assertSame($spelled, ExactRepeats::spelled($regex));
    }

    /** The JIT's skips: each line is found by the find bar, a file's search and grep -P as handed. */
    public function testAMatchAfterARepeatedTypeIsFound(): void
    {
        foreach (['foo\d{2}|bar' => 'bar', 'é\h{2}y|a' => 'a', '€?é\d{2}é?\w' => 'aé12b', 'ab \d{2}|cde \d{2}' => 'cde 12', 'é.{2}y|a' => 'a'] as $query => $line) {
            $this->assertMatchesRegularExpression(SearchPattern::build($query, MatchMode::Regex, WordMode::Anywhere, CaseMode::Insensitive), $line, $query);
            $this->assertMatchesRegularExpression(SearchPattern::forFiles($query, MatchMode::Regex, WordMode::Anywhere, CaseMode::Sensitive), $line, $query);
            $this->assertMatchesRegularExpression('/'.\str_replace('/', replace: '\/', subject: GrepPcre::of($query, caseless: false)).'/u', $line, $query);
        }
    }
}
