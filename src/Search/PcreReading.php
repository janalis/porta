<?php

declare(strict_types=1);

namespace Porta\Search;

/**
 * A PCRE pattern read in pieces as PCRE reads it, for the rewrites that must
 * not touch text: what a typed line break means ({@see TypedLineBreaks}) and
 * what grep -P is handed ({@see GrepPcre}). One reading serves both, so a
 * piece one of them mistook is mistaken by neither.
 *
 * A piece is a quote (`\Q…\E`), an escape (`\cX` is three characters), a
 * bracket expression (a POSIX class or a quote in it read whole, the scan
 * stopping at the first `]`), an `(?#…)` comment, an `(?x)` comment to its
 * line break, a verb with a name (`(*MARK:…)`, `(*:…)`), a group
 * opener (`(`, `(?x:`, `(*atomic:`), an option setting (`(?x)`), or one
 * character. Each comes with what is in effect there:
 *
 * - the layout: whether `(?x)` is on, and `(?xx)`, which reaches brackets.
 *   Scoped as PCRE scopes it — `(?x)` to the end of its group, `(?x:…)`
 *   inside one, `(?x)` after `(?xx)` back to plain x, `(?-x)` and `(?^)`
 *   turning both off (probed);
 * - whether it is in a lookbehind: `(?<=`, `(?<!` or one of their alpha
 *   names (`(*plb:`, `(*negative_lookbehind:`…).
 */
final class PcreReading
{
    /** No `(?x)`: whitespace is text. */
    public const int TEXT = 0;

    /** `(?x)`: whitespace is layout, `#` starts a comment. */
    public const int LAYOUT = 1;

    /** `(?xx)`: whitespace is layout in brackets too. */
    public const int BRACKETS_TOO = 2;

    /** The alpha names of a lookbehind. */
    private const array BEHIND = ['plb', 'nlb', 'naplb', 'positive_lookbehind', 'negative_lookbehind', 'non_atomic_positive_lookbehind'];

    /**
     * $pattern's pieces, each with the layout in effect there and whether it
     * is in a lookbehind.
     *
     * @return \Generator<int, array{string, int, bool}>
     */
    public static function pieces(string $pattern): \Generator
    {
        $layout = self::TEXT;
        $behind = false;
        $layouts = []; // the layout where each open group opened
        $behinds = []; // whether each open group opened in a lookbehind
        $length = \strlen($pattern);
        $at = 0;
        while ($at < $length) {
            $piece = self::TEXT !== $layout && '#' === $pattern[$at] ? self::comment($pattern, $at) : self::piece($pattern, $at);
            $at += \strlen($piece);
            if (self::opens($piece)) {
                $layouts[] = $layout;
                $behinds[] = $behind;
                $behind = $behind || self::looksBehind($piece, \substr($pattern, $at, length: 3));
            }
            if (')' === $piece) {
                $behind = \array_pop($behinds) ?? $behind;
            }
            $layout = match (true) {
                ')' === $piece => \array_pop($layouts) ?? $layout,
                \str_starts_with($piece, '(?') && !\str_starts_with($piece, '(?#') => self::layoutAfter($piece, $layout),
                default => $layout,
            };

            yield [$piece, $layout, $behind];
        }
    }

    /** The piece at $at, outside an `(?x)` comment. */
    private static function piece(string $pattern, int $at): string
    {
        $m = [];
        $read = match ($pattern[$at]) {
            '\\' => \preg_match('/\G\\\\Q.*?(?:\\\\E|\z)|\G\\\\c.|\G\\\\./s', $pattern, $m, offset: $at),
            '[' => \preg_match('/\G\[\^?\]?(?:\[([:.=])[^\]]*?\1\]|\\\\Q.*?(?:\\\\E|\z)|\\\\.|[^\]])*\]/s', $pattern, $m, offset: $at),
            '(' => \preg_match('/\G\(\?#[^)]*\)|\G\(\*[A-Z_]*(?::[^)]*)?\)|\G\(\*[a-z_]+:|\G\(\?\^?[a-zA-Z]*(?:-[a-zA-Z]*)?[:)]/', $pattern, $m, offset: $at),
            default => 0,
        };

        return 1 === $read ? $m[0] : $pattern[$at];
    }

    /** An `(?x)` comment from its `#` at $at to the line break that ends it. */
    private static function comment(string $pattern, int $at): string
    {
        return \substr($pattern, $at, \strcspn($pattern, characters: "\n", offset: $at));
    }

    /** Whether $piece opens a group: `(`, `(?x:`, `(?:`, `(*atomic:`. */
    private static function opens(string $piece): bool
    {
        return '(' === $piece || (\str_ends_with($piece, ':') && (\str_starts_with($piece, '(?') || \str_starts_with($piece, '(*')));
    }

    /** Whether the group $piece opens, followed by $next, is a lookbehind. */
    private static function looksBehind(string $piece, string $next): bool
    {
        return '(' === $piece
            ? 1 === \preg_match('/^\?<[=!]/', $next)
            : \in_array(\substr($piece, offset: 2, length: -1), self::BEHIND, strict: true);
    }

    /** The layout in effect after the option setting $piece, where $was was. */
    private static function layoutAfter(string $piece, int $was): int
    {
        [$on, $off] = \explode('-', \trim($piece, characters: '(?:)'), limit: 2) + [1 => ''];

        return match (true) {
            \str_contains($on, 'xx') => self::BRACKETS_TOO,
            \str_contains($on, 'x') => self::LAYOUT,
            \str_starts_with($on, '^') || \str_contains($off, 'x') => self::TEXT,
            default => $was,
        };
    }
}
