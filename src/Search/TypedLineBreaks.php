<?php

declare(strict_types=1);

namespace Porta\Search;

/**
 * A built pattern's typed line breaks made a file's, whichever it is: the
 * scan reads the disk's bytes, where a CRLF file's `\n` never stands alone.
 * The pattern is read, not replaced blindly — what a break means depends on
 * where it was typed:
 *
 * - as an atom, it is `(?:\r?\n)`: a group, so `+` after it repeats the
 *   whole break;
 * - in `\Q…\E`, the quote is closed around that group, or it would be text;
 * - in brackets, a `\r` joins the class at its end, not before the break,
 *   where it would end a range (`[\t-` break `]` is not `\t` to `\r`);
 * - where `(?x)` is in effect it is layout, and ends a `#` comment: left as
 *   typed. The mode is tracked as PCRE scopes it — `(?x)` to the end of its
 *   group, `(?x:…)` inside one, `(?-x)` and `(?^)` turning it off — past
 *   escape pairs, brackets and quotes, where a `(?x` is text.
 *
 * A regex's own `\n` is its own.
 */
final class TypedLineBreaks
{
    /** The pattern searching files: $pattern with each typed break read where it stands. */
    public static function made(string $pattern): string
    {
        $made = '';
        $extended = false;
        $scopes = []; // whether `(?x)` was in effect where each open group opened
        $length = \strlen($pattern);
        $at = 0;
        while ($at < $length) {
            $piece = $extended && '#' === $pattern[$at] ? self::comment($pattern, $at) : self::piece($pattern, $at);
            $at += \strlen($piece);
            if ('(' === $piece || self::opensWithOptions($piece)) {
                $scopes[] = $extended;
            }
            $extended = match (true) {
                ')' === $piece => \array_pop($scopes) ?? $extended,
                self::opensWithOptions($piece) || self::setsOptions($piece) => self::flagged($piece, $extended),
                default => $extended,
            };
            $made .= "\n" === $piece && !$extended ? '(?:\r?\n)' : self::spelled($piece);
        }

        return $made;
    }

    /**
     * The piece at $at: a quote, an escape pair, a bracket expression, an
     * `(?#…)` comment, an option setting (`(?x)`, `(?-x:`), or one character.
     */
    private static function piece(string $pattern, int $at): string
    {
        $m = [];
        $read = match ($pattern[$at]) {
            '\\' => \preg_match('/\G\\\\Q.*?(?:\\\\E|\z)|\G\\\\./s', $pattern, $m, offset: $at),
            '[' => \preg_match('/\G\[\^?\]?(?:\[([:.=]).*?\1\]|\\\\.|[^\]])*\]/s', $pattern, $m, offset: $at),
            '(' => \preg_match('/\G\(\?#[^)]*\)|\G\(\?\^?[a-zA-Z]*(?:-[a-zA-Z]*)?[:)]/', $pattern, $m, offset: $at),
            default => 0,
        };

        return 1 === $read ? $m[0] : $pattern[$at];
    }

    /** An `(?x)` comment from its `#` at $at to the line break that ends it. */
    private static function comment(string $pattern, int $at): string
    {
        return \substr($pattern, $at, \strcspn($pattern, characters: "\n", offset: $at));
    }

    /** $piece as it is searched for: a quote or a bracket expression holding a typed break made the file's. */
    private static function spelled(string $piece): string
    {
        return match (true) {
            \str_starts_with($piece, '\\Q') => \str_replace("\n", replace: '\E(?:\r?\n)\Q', subject: $piece),
            \str_starts_with($piece, '[') && \str_contains($piece, "\n") => \substr($piece, offset: 0, length: -1).'\r]',
            default => $piece,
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

    /** Whether `(?x)` is in effect after the option setting $piece, where it was $extended. */
    private static function flagged(string $piece, bool $extended): bool
    {
        [$on, $off] = \explode('-', \trim($piece, characters: '(?:)'), limit: 2) + [1 => ''];

        return \str_contains($on, 'x') || (!\str_starts_with($on, '^') && $extended && !\str_contains($off, 'x'));
    }
}
