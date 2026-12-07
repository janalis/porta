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
        yield 'at least' => ['.{3,}', '..{2,}'];
        yield 'between' => ['\w{2,4}', '\w\w{1,3}'];
        yield 'between, equal' => ['\s{2,2}', '\s\s{1,1}'];
        yield 'lazy, exact' => ['\h{2}?', '\h\h{1}?'];
        yield 'lazy, at least' => ['\v{2,}?', '\v\v{1,}?'];
        yield 'possessive' => ['\R{2,3}+', '\R\R{1,2}+'];
        yield 'every type' => ['\D{2}\W{2}\S{2}\H{2}\V{2}\N{2}\X{2}\C{2}', '\D\D{1}\W\W{1}\S\S{1}\H\H{1}\V\V{1}\N\N{1}\X\X{1}\C\C{1}'];
        yield 'a property' => ['\p{Lu}{2}\pL{2}\P{Nd}{2}', '\p{Lu}\p{Lu}{1}\pL\pL{1}\P{Nd}\P{Nd}{1}'];
        yield 'many' => ['\d{100}\d{17,40}', '\d\d{99}\d\d{16,39}'];
        yield 'once' => ['\d{1}\d{1,3}\d{0,2}', '\d{1}\d{1,3}\d{0,2}'];
        yield 'fewer at most than at least' => ['\d{3,2}', '\d{3,2}'];
        yield 'a character, a class, a group' => ['a{2}[ab]{2}(?:a){2}\N{U+41}{2}', 'a{2}[ab]{2}(?:a){2}\N{U+41}{2}'];
        yield 'quoted, an escaped backslash' => ['\Q\d{2}\E\\\\d{2}', '\Q\d{2}\E\\\\d{2}'];
        yield 'in brackets' => ['[\d{2}]', '[\d{2}]'];
        yield 'nothing between' => ["\\d(?#c){2}\\d\\Q\\E{2}\\d\\E{2}(?x)\\d #c\n {2}", "\\d\\d{1}\\d\\d{1}\\d\\d{1}(?x)\\d\\d{1}"];
        yield 'layout past ASCII' => ["(?x)\\d\u{2028}{2}\\d\u{85}{2}\\d\u{200E}{2}", '(?x)\d\d{1}\d\d{1}\d\d{1}'];
        yield "NEL's byte, not UTF-8" => ["(?x)\\d\x85{2}", '(?x)\d\d{1}'];
        yield 'a byte, not UTF-8, and NEL after it' => ["(?x)\\d\xC2\x85{2}\xFF", "(?x)\\d\xC2\x85{2}\xFF"]; // the {2} is the byte's
        yield 'the largest' => ['\d{65535}\d{2,65535}', '\d\d{65534}\d\d{1,65534}'];
        yield 'past the largest, refused as typed' => ['\d{65536}\d{2,65536}\d{65536,}', '\d{65536}\d{2,65536}\d{65536,}'];
        yield 'something between' => ['\d(?:){2}\d\Qa\E{2}\d {2}', '\d(?:){2}\d\Qa\E{2}\d {2}'];
        yield 'no count' => ['\d{,2}\d{2\d{a}\d{', '\d{,2}\d{2\d{a}\d{'];
        yield 'no brace' => ['\d22}', '\d22}'];
        yield 'in a lookbehind' => ['(?<=\d{2})x', '(?<=\d\d{1})x'];
    }

    /** A spaced count is one where this PHP reads it so (PCRE2 10.43+): elsewhere, text. */
    public function testASpacedCountIsSpelledWhereThisPhpReadsOne(): void
    {
        $spaced = 1 === \preg_match('/^a{ 1 }$/', subject: 'a');
        $this->assertSame($spaced ? '\d\d{1}\d\d{1,2}' : "\d{ 2}\d{\t2 , 3 }", ExactRepeats::spelled("\d{ 2}\d{\t2 , 3 }"));
        $this->assertSame($spaced ? '(?x)\d\d{2}' : '(?x)\d{ 3 }', ExactRepeats::spelled('(?x)\d{ 3 }'));
    }

    #[DataProvider('spellings')]
    public function testATypeRepeatedIsSpelledAsCopies(string $regex, string $spelled): void
    {
        $this->assertSame($spelled, ExactRepeats::spelled($regex));
    }

    /** A run of layout is walked once, from the type before it: spelling stays linear (10,000 spaces each side: 9 ms, under pcov too; walked from every piece, 7.5 s). */
    public function testALongRunOfLayoutIsSpelledInLinearTime(): void
    {
        $regex = '(?x)\d'.\str_repeat(' ', times: 10_000).'{2}'.\str_repeat(' ', times: 10_000).'a';
        $started = \hrtime(as_number: true);
        $spelled = ExactRepeats::spelled($regex);
        $this->assertSame('(?x)\d\d{1}'.\str_repeat(' ', times: 10_000).'a', $spelled);
        $this->assertLessThan(3.0, (\hrtime(as_number: true) - $started) / 1e9, 'linear: a quadratic walk took seconds');
    }

    /** The JIT's skips: each line is found by the find bar, a file's search and grep -P as handed. */
    public function testAMatchAfterARepeatedTypeIsFound(): void
    {
        foreach ([
            'foo\d{ 2}|bar' => 'bar',
            'foo\d(?#c){2}|bar' => 'bar',
            'é.{20}y|a' => 'a',
            'foo\d{2}|bar' => 'bar',
            'é\h{2}y|a' => 'a',
            '€?é\d{2}é?\w' => 'aé12b',
            'ab \d{2}|cde \d{2}' => 'cde 12',
            'é.{2}y|a' => 'a',
        ] as $query => $line) {
            $this->assertMatchesRegularExpression(SearchPattern::build($query, MatchMode::Regex, WordMode::Anywhere, CaseMode::Insensitive), $line, $query);
            $this->assertMatchesRegularExpression(SearchPattern::forFiles($query, MatchMode::Regex, WordMode::Anywhere, CaseMode::Sensitive), $line, $query);
            $this->assertMatchesRegularExpression('/'.\str_replace('/', replace: '\/', subject: GrepPcre::of($query, caseless: false)).'/u', $line, $query);
        }
    }
}
