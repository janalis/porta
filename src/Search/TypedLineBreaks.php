<?php

declare(strict_types=1);

namespace Porta\Search;

/**
 * A built pattern's typed line breaks made a file's, whichever it is: the
 * scan reads the disk's bytes, where a CRLF file's `\n` never stands alone.
 * The pattern is read ({@see PcreReading}), not replaced blindly — what a
 * break means depends on where it was typed:
 *
 * - as an atom, or escaped (`\` then a break), it is `(?:\r?\n)`: a group,
 *   so `+` after it repeats the whole break;
 * - in `\Q…\E`, the quote is closed around that group, or it would be text;
 * - in brackets, the class is wrapped to take a `\r` too — `(?:[…]|\r)`, or
 *   `(?:(?!\r)[^…])` for one that leaves the break out — never edited
 *   inside, where a `\r` would end or start a range (`[\t-` break `]`,
 *   `[` break `-]`);
 * - under `(?x)` it is layout, and ends a `#` comment: left as typed — but
 *   not in brackets, where even `(?xx)` keeps it a member;
 * - in a verb's name (`(*MARK:…)`) it is left as typed: a group would close
 *   the verb;
 * - in a lookbehind it is the file's where this PCRE takes a lookbehind of
 *   two lengths (10.43+, up to 255 characters) — and as typed where it does
 *   not (Ubuntu 24.04's PHP links 10.42): a CRLF file's break there is then
 *   not found, rather than the regex refused. One lookbehind refused keeps
 *   every one as typed. A pattern with no typed break in a lookbehind is
 *   the same on every PCRE. The 255 are characters, as a UTF-8 file is
 *   matched: byte for byte (fit(), a Latin-1 line) a multibyte literal
 *   counts more, and a lookbehind past 255 bytes is refused there — but
 *   such a literal is UTF-8 bytes, which in a Latin-1 file match only
 *   mojibake. Checking both forms cost UTF-8 files their CRLF match for
 *   it, and for any `\x{263A}` the byte form refuses anyway.
 *
 * A regex's own `\n` is its own.
 */
final class TypedLineBreaks
{
    /** The pattern searching files: $pattern with each typed break read where it stands. */
    public static function made(string $pattern): string
    {
        $made = '';
        $behindAsTyped = '';
        foreach (PcreReading::pieces($pattern) as [$piece, $layout, $behind]) {
            $spelled = self::spelled($piece, $layout);
            $made .= $spelled;
            $behindAsTyped .= $behind ? $piece : $spelled;
        }

        return SearchPattern::compiles($made) ? $made : $behindAsTyped;
    }

    /** $piece as it is searched for under $layout: a typed break in it made the file's. */
    private static function spelled(string $piece, int $layout): string
    {
        return match (true) {
            "\\\n" === $piece, "\n" === $piece && PcreReading::TEXT === $layout => '(?:\r?\n)',
            \str_starts_with($piece, '\\Q') => \str_replace("\n", replace: '\E(?:\r?\n)\Q', subject: $piece),
            !\str_starts_with($piece, '[') || !\str_contains($piece, "\n") => $piece,
            \str_starts_with($piece, '[^') => '(?:(?!\r)'.$piece.')',
            default => '(?:'.$piece.'|\r)',
        };
    }
}
