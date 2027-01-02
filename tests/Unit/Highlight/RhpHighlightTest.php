<?php

declare(strict_types=1);

namespace Porta\Tests\Unit\Highlight;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Porta\Highlight\CodeHighlighter;
use Symfony\Component\Tui\Ansi\AnsiUtils;

/** The house RHP grammar — see {@see \Porta\Highlight\Rhp\RhpLanguage} for where it parts from PHP's. */
final class RhpHighlightTest extends TestCase
{
    private const string KEYWORD = "\x1b[38;5;176m";
    private const string TYPE = "\x1b[38;5;222m";
    private const string STRING = "\x1b[38;5;114m";
    private const string NUMBER = "\x1b[38;5;215m";
    private const string MEMBER = "\x1b[38;5;117m";
    private const string VARIABLE = "\x1b[38;5;210m";
    private const string CONTRACT = "\x1b[38;5;144m";
    private const string COMMENT = "\x1b[38;5;243m";
    private const string END = "\x1b[39m";

    /** @return iterable<string, array{string, list<string>}> source, the coloured tokens expected in it */
    public static function sources(): iterable
    {
        yield 'a method' => [
            'public fun add($id: int) -> Todo {',
            [
                self::KEYWORD.'public',
                self::KEYWORD.'fun',
                self::MEMBER.'add',
                self::VARIABLE.'$id',
                self::TYPE.'int',
                self::TYPE.'Todo',
            ],
        ];
        yield 'a member through a dot' => [
            '$this.completed = false;',
            [
                self::VARIABLE.'$this',
                self::MEMBER.'completed',
                self::KEYWORD.'false',
            ],
        ];
        yield 'a member named like a keyword or a type' => [
            '$a.match.list; $b->class; C::DEFAULT; C::new()',
            [
                self::MEMBER.'match',
                self::MEMBER.'list',
                self::MEMBER.'class',
                self::MEMBER.'DEFAULT',
                self::MEMBER.'new',
            ],
        ];
        yield 'for in' => ['for ($todo in $this.todos) {', [self::KEYWORD.'for', self::VARIABLE.'$todo', self::KEYWORD.'in']];
        yield 'a word that only starts like one' => ['iffy(intern, $int)', [self::MEMBER.'iffy', self::VARIABLE.'$int']];
        yield 'collection types' => ['list $a = []; hashMap $b;', [self::TYPE.'list', self::TYPE.'hashMap']];
        yield 'contracts and attributes' => [
            "#param \$a\n#[Route('/a')]",
            [
                self::CONTRACT.'#param',
                self::CONTRACT.'#[',
                self::TYPE.'Route',
                self::STRING."'/a'",
            ],
        ];
        yield 'numbers' => [
            '0xFF + 0b1_0 + 0o17 + 1_000.5e-3',
            [
                self::NUMBER.'0xFF',
                self::NUMBER.'0b1_0',
                self::NUMBER.'0o17',
                self::NUMBER.'1_000.5e-3',
            ],
        ];
        yield 'a range is two numbers' => ['1..10', [self::NUMBER.'1', self::NUMBER.'10']];
        yield 'an apostrophe in a string opens none' => [
            '$a = "it\'s" + \'b\' + "c";',
            [
                self::STRING.'"it\'s"',
                self::STRING."'b'",
                self::STRING.'"c"',
            ],
        ];
        yield 'an escaped quote closes nothing' => ['"a\\"b" + \'c\\\'d\'', [self::STRING.'"a\\"b"', self::STRING."'c\\'d'"]];
        yield 'bytes and runes' => ['b"x" + r\'y\'', [self::STRING.'b"x"', self::STRING."r'y'"]];
        yield 'an apostrophe in a comment opens no string' => ["/* don't */ 'a'", [self::COMMENT."/* don't */", self::STRING."'a'"]];
        yield 'slashes in a string open no comment' => ['"http://x" // "y"', [self::STRING.'"http://x"', self::COMMENT.'// "y"']];
        yield 'a fence is closed by one as long' => ['``a`b``` ``; $c', [self::STRING.'``a`b``` ``', self::VARIABLE.'$c']];
    }

    /** @param list<string> $tokens */
    #[DataProvider('sources')]
    public function testTokens(string $source, array $tokens): void
    {
        $painted = $this->highlight($source);

        foreach ($tokens as $token) {
            $this->assertStringContainsString($token.self::END, $painted);
        }
        $this->assertSame($source, AnsiUtils::stripAnsiCodes($painted));
    }

    public function testAHashOpensNoComment(): void
    {
        $this->assertStringNotContainsString(self::COMMENT, $this->highlight('#param $a'));
    }

    public function testAStringAndACommentSpanLines(): void
    {
        $string = \explode("\n", $this->highlight("\$a = \"\"\"\nsay \"hi\" \\\"\"\"\n\"\"\";\n\$b"));
        $this->assertStringContainsString(self::STRING.'say "hi" \\"""', $string[1]);
        $this->assertStringContainsString(self::VARIABLE.'$b', $string[3], 'the string ended');

        $unclosed = \explode("\n", $this->highlight("/* a\n\$b"));
        $this->assertStringContainsString(self::COMMENT.'$b', $unclosed[1]);
    }

    private function highlight(string $source): string
    {
        $highlighter = new CodeHighlighter();
        $highlighter->setFile('t.rhp');

        return \implode("\n", $highlighter->highlight(\explode("\n", $source), version: 1));
    }
}
