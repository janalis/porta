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
 * - under `(?x)` it is layout, and ends a `#` comment; under `(?xx)`, in
 *   brackets too: left as typed;
 * - in a lookbehind, or a verb's name (`(*MARK:…)`), it is left as typed:
 *   PCRE2 before 10.43 (Ubuntu 24.04's PHP links 10.42) takes no lookbehind
 *   of two lengths — a CRLF file's break there is not found, on any PCRE,
 *   rather than a bad regex on some — and a group would close the verb.
 *
 * A regex's own `\n` is its own.
 */
final class TypedLineBreaks
{
    /** The pattern searching files: $pattern with each typed break read where it stands. */
    public static function made(string $pattern): string
    {
        $made = '';
        foreach (PcreReading::pieces($pattern) as [$piece, $layout, $behind]) {
            $made .= $behind ? $piece : self::spelled($piece, $layout);
        }

        return $made;
    }

    /**
     * $pattern on one line — its breaks that are `(?x)` layout made spaces,
     * its `(?x)` comments and `(?#…)` dropped (a space would carry a comment
     * on) — or null when a break in it is text, and the pattern spans lines.
     * grep reads a break in its pattern as a second pattern.
     */
    public static function oneLine(string $pattern): ?string
    {
        if (!\str_contains($pattern, "\n")) {
            return $pattern;
        }
        $line = '';
        foreach (PcreReading::pieces($pattern) as [$piece, $layout]) {
            $laid = self::laidOut($piece, $layout);
            $line = null === $line || null === $laid ? null : $line.$laid;
        }

        return $line;
    }

    /** $piece on one line under $layout, or null when a break in it is text. */
    private static function laidOut(string $piece, int $layout): ?string
    {
        return match (true) {
            PcreReading::TEXT !== $layout && \str_starts_with($piece, '#'), \str_starts_with($piece, '(?#') => '',
            !\str_contains($piece, "\n") => $piece,
            "\n" === $piece && PcreReading::TEXT !== $layout => ' ',
            \str_starts_with($piece, '[') && PcreReading::BRACKETS_TOO === $layout, \str_starts_with($piece, '(*'), \str_starts_with($piece, '(?C') => \str_replace(
                "\n",
                replace: ' ',
                subject: $piece,
            ),
            default => null,
        };
    }

    /** $piece as it is searched for under $layout: a typed break in it made the file's. */
    private static function spelled(string $piece, int $layout): string
    {
        return match (true) {
            "\\\n" === $piece, "\n" === $piece && PcreReading::TEXT === $layout => '(?:\r?\n)',
            \str_starts_with($piece, '\\Q') => \str_replace("\n", replace: '\E(?:\r?\n)\Q', subject: $piece),
            !\str_starts_with($piece, '[') || !\str_contains($piece, "\n") || PcreReading::BRACKETS_TOO === $layout => $piece,
            \str_starts_with($piece, '[^') => '(?:(?!\r)'.$piece.')',
            default => '(?:'.$piece.'|\r)',
        };
    }
}
