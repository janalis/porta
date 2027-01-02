<?php

declare(strict_types=1);

namespace Porta\Highlight\Rhp;

use Porta\Highlight\TokenPattern;
use Tempest\Highlight\Languages\Base\BaseLanguage;
use Tempest\Highlight\Tokens\TokenTypeEnum;

/**
 * RHP (github.com/vuenice/rhp): a compiled language of the PHP family.
 *
 * Not the `php` grammar under another name, because the two disagree on what
 * the same characters mean. `#` opens a contract (`#param`) or an attribute,
 * never a comment; `.` reaches a member and `->` names a return type; a
 * backtick quotes raw text. The words are its lexer's own
 * (`crates/rhp-lexer/src/token.rs`).
 *
 * Strings and comments are each matched by ONE pattern that steps over the
 * other kind whole (`(*SKIP)(*F)`). Matched apart, as Tempest's PHP grammar
 * does, the apostrophe in `"it's"` opens a string that ends at the next real
 * one's first quote, and every string after it on the line is inside out.
 *
 * Everything inside a string or a comment needs no care here: Tempest drops a
 * token that starts inside an earlier one. On an exact-span tie the first rule
 * listed wins, which is why a keyword comes before a call: `if (` is both.
 */
final class RhpLanguage extends BaseLanguage
{
    /** `null`, `true` and `false` too: as LITERAL, project search would take them for strings. */
    private const array KEYWORDS = [
        'abstract',
        'and',
        'as',
        'async',
        'await',
        'break',
        'case',
        'catch',
        'class',
        'clone',
        'const',
        'continue',
        'declare',
        'default',
        'defer',
        'die',
        'do',
        'echo',
        'else',
        'elseif',
        'empty',
        'enum',
        'exit',
        'extends',
        'false',
        'final',
        'finally',
        'fn',
        'for',
        'foreach',
        'from',
        'fun',
        'function',
        'global',
        'goto',
        'if',
        'implements',
        'import',
        'in',
        'instanceof',
        'insteadof',
        'interface',
        'isset',
        'loop',
        'match',
        'namespace',
        'new',
        'null',
        'or',
        'private',
        'protected',
        'public',
        'readonly',
        'return',
        'shared',
        'static',
        'struct',
        'switch',
        'throw',
        'trait',
        'true',
        'try',
        'unset',
        'use',
        'while',
        'xor',
        'yield',
    ];

    private const array TYPES = [
        'array',
        'bool',
        'byte',
        'bytes',
        'callable',
        'dict',
        'float',
        'hashMap',
        'hashmap',
        'int',
        'iterable',
        'list',
        'mixed',
        'never',
        'object',
        'rune',
        'set',
        'string',
        'void',
    ];

    private const array CONTRACTS = ['const', 'effects', 'let', 'param', 'prop', 'pure', 'returns', 'throws', 'var'];

    /** An unclosed block comment runs to the end of the file, as the compiler reads it. */
    private const string COMMENT = '\/\/[^\r\n]*|\/\*[\s\S]*?(?:\*\/|\z)';

    private const string TRIPLE_QUOTED = '"""(?:[^"\\\\]++|\\\\[\s\S]|"(?!""))*+"""';

    /** Raw text, closed by a run of backticks as long as the one that opened it. */
    private const string FENCED = '(?<fence>`++)(?:[^`]++|(?!\k<fence>(?!`))`++)*+\k<fence>';

    private const string DOUBLE_QUOTED = '"(?:[^"\\\\\r\n]++|\\\\.)*+"';

    private const string SINGLE_QUOTED = '\'(?:[^\'\\\\\r\n]++|\\\\.)*+\'';

    /** Any of them, `b` marking bytes and `r` a rune. */
    private const string STRING = '(?:\b[br])?(?:'.self::TRIPLE_QUOTED.'|'.self::FENCED.'|'.self::DOUBLE_QUOTED.'|'.self::SINGLE_QUOTED.')';

    /** Not the tail of a longer word, nor a variable's or a member's name. */
    private const string WORD_START = '(?<![\w$.\x7f-\xff])(?<!->|::)';

    private const string NAME = '[a-zA-Z_\x7f-\xff][\w\x7f-\xff]*';

    #[\Override]
    public function getName(): string
    {
        return 'rhp';
    }

    #[\Override]
    public function getPatterns(): array
    {
        return [
            ...parent::getPatterns(),
            new TokenPattern('(?:'.self::STRING.')(*SKIP)(*F)|(?<match>'.self::COMMENT.')', TokenTypeEnum::COMMENT),
            new TokenPattern('(?:'.self::COMMENT.')(*SKIP)(*F)|(?<match>'.self::STRING.')', TokenTypeEnum::VALUE),
            new TokenPattern('(?<match>#(?:\[|(?:'.\implode('|', self::CONTRACTS).')\b))', TokenTypeEnum::ATTRIBUTE),
            new TokenPattern('(?<match>\$'.self::NAME.')', TokenTypeEnum::VARIABLE),
            new TokenPattern(self::words(self::KEYWORDS), TokenTypeEnum::KEYWORD),
            new TokenPattern(self::words(self::TYPES), TokenTypeEnum::TYPE),
            new TokenPattern(self::WORD_START.'(?<match>[A-Z][\w\x7f-\xff]*)', TokenTypeEnum::TYPE),
            new TokenPattern('(?<=\.|->|::)(?<match>'.self::NAME.')', TokenTypeEnum::PROPERTY),
            new TokenPattern(self::WORD_START.'(?<match>'.self::NAME.')(?=\s*\()', TokenTypeEnum::PROPERTY),
            // `1..10` is a range of two numbers, so only a dot after a word bars one.
            new TokenPattern('(?<![\w$\x7f-\xff])(?<!\w\.)(?<match>0[xX][\da-fA-F_]+|0[bB][01_]+|0[oO][0-7_]+|\d[\d_]*(?:\.\d[\d_]*)?(?:[eE][+-]?\d[\d_]*)?)', TokenTypeEnum::NUMBER),
        ];
    }

    /** @param list<string> $words */
    private static function words(array $words): string
    {
        return self::WORD_START.'(?<match>'.\implode('|', $words).')(?![\w\x7f-\xff])';
    }
}
