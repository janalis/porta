<?php

declare(strict_types=1);

namespace Porta\Search;

/**
 * A built pattern's typed line breaks made a file's, whichever it is: the
 * scan reads the disk's bytes, where a CRLF file's `\n` never stands alone.
 * The pattern is read, not replaced blindly — what a break means depends on
 * where it was typed:
 *
 * - as an atom, or escaped (`\` then a break), it is `(?:\r?\n)`: a group,
 *   so `+` after it repeats the whole break;
 * - in `\Q…\E`, the quote is closed around that group, or it would be text;
 * - in brackets, the class is wrapped to take a `\r` too — `(?:[…]|\r)`, or
 *   `(?:(?!\r)[^…])` for one that leaves the break out — never edited
 *   inside, where a `\r` would end or start a range (`[\t-` break `]`,
 *   `[` break `-]`);
 * - where `(?x)` is in effect it is layout, and ends a `#` comment; under
 *   `(?xx)`, in brackets too: left as typed. The mode is tracked as PCRE
 *   scopes it — `(?x)` to the end of its group, `(?x:…)` inside one, `(?x)`
 *   after `(?xx)` back to plain x, `(?-x)` and `(?^)` turning both off — past
 *   escapes (`\cX` is one), brackets and quotes, where a `(?x` is text;
 * - in a lookbehind, or a verb's name (`(*MARK:…)`), it is left as typed:
 *   PCRE2 before 10.43 (Ubuntu 24.04's PHP links 10.42) takes no lookbehind
 *   of two lengths, and a group would close the verb.
 *
 * A regex's own `\n` is its own.
 */
final class TypedLineBreaks
{
    /** No `(?x)`: whitespace is text. */
    private const int TEXT = 0;

    /** `(?xx)`: whitespace is layout in brackets too. */
    private const int BRACKETS_TOO = 2;

    /** The pattern searching files: $pattern with each typed break read where it stands. */
    public static function made(string $pattern): string
    {
        $made = '';
        $layout = self::TEXT;
        $scopes = []; // the layout in effect where each open group opened
        $behinds = []; // whether each open group is in a lookbehind
        $behind = false;
        $length = \strlen($pattern);
        $at = 0;
        while ($at < $length) {
            $piece = self::TEXT !== $layout && '#' === $pattern[$at] ? self::comment($pattern, $at) : self::piece($pattern, $at);
            $at += \strlen($piece);
            if ('(' === $piece || self::opensWithOptions($piece)) {
                $scopes[] = $layout;
                $behinds[] = $behind;
                $behind = $behind || ('(' === $piece && 1 === \preg_match('/\G\?<[=!]/', $pattern, offset: $at));
            }
            if (')' === $piece) {
                $behind = \array_pop($behinds) ?? $behind;
            }
            $layout = match (true) {
                ')' === $piece => \array_pop($scopes) ?? $layout,
                self::opensWithOptions($piece) || self::setsOptions($piece) => self::layoutAfter($piece, $layout),
                default => $layout,
            };
            $made .= $behind ? $piece : self::spelled($piece, $layout);
        }

        return $made;
    }

    /**
     * The piece at $at: a quote, an escape (`\cX` is three characters), a
     * bracket expression (a quote in it read as one), an `(?#…)` comment, a
     * `(*…)` verb, an option setting (`(?x)`, `(?-x:`), or one character.
     */
    private static function piece(string $pattern, int $at): string
    {
        $m = [];
        $read = match ($pattern[$at]) {
            '\\' => \preg_match('/\G\\\\Q.*?(?:\\\\E|\z)|\G\\\\c.|\G\\\\./s', $pattern, $m, offset: $at),
            '[' => \preg_match('/\G\[\^?\]?(?:\[([:.=])[^\]]*?\1\]|\\\\Q.*?(?:\\\\E|\z)|\\\\.|[^\]])*\]/s', $pattern, $m, offset: $at),
            '(' => \preg_match('/\G\(\?#[^)]*\)|\G\(\*[^)]*\)|\G\(\?\^?[a-zA-Z]*(?:-[a-zA-Z]*)?[:)]/', $pattern, $m, offset: $at),
            default => 0,
        };

        return 1 === $read ? $m[0] : $pattern[$at];
    }

    /** An `(?x)` comment from its `#` at $at to the line break that ends it. */
    private static function comment(string $pattern, int $at): string
    {
        return \substr($pattern, $at, \strcspn($pattern, characters: "\n", offset: $at));
    }

    /** $piece as it is searched for under $layout: a typed break in it made the file's. */
    private static function spelled(string $piece, int $layout): string
    {
        return match (true) {
            "\\\n" === $piece, "\n" === $piece && self::TEXT === $layout => '(?:\r?\n)',
            \str_starts_with($piece, '\\Q') => \str_replace("\n", replace: '\E(?:\r?\n)\Q', subject: $piece),
            !\str_starts_with($piece, '[') || !\str_contains($piece, "\n") || self::BRACKETS_TOO === $layout => $piece,
            \str_starts_with($piece, '[^') => '(?:(?!\r)'.$piece.')',
            default => '(?:'.$piece.'|\r)',
        };
    }

    /** Whether $piece opens a group with options of its own: `(?x:`, `(?-x:`, `(?:`. */
    private static function opensWithOptions(string $piece): bool
    {
        return \str_starts_with($piece, '(?') && \str_ends_with($piece, ':');
    }

    /** Whether $piece sets options to the end of its group: `(?x)`, `(?^)` — not an `(?#…)` comment. */
    private static function setsOptions(string $piece): bool
    {
        return \str_starts_with($piece, '(?') && \str_ends_with($piece, ')') && !\str_starts_with($piece, '(?#');
    }

    /** The layout in effect after the option setting $piece, where $was was. */
    private static function layoutAfter(string $piece, int $was): int
    {
        [$on, $off] = \explode('-', \trim($piece, characters: '(?:)'), limit: 2) + [1 => ''];

        return match (true) {
            \str_contains($on, 'xx') => self::BRACKETS_TOO,
            \str_contains($on, 'x') => 1,
            \str_starts_with($on, '^') || \str_contains($off, 'x') => self::TEXT,
            default => $was,
        };
    }
}
