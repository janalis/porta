<?php

declare(strict_types=1);

namespace Porta\Search;

/**
 * A regex as grep -P is handed it, read as the find bar's /u reads it:
 * `\d`, `\w`, `\b` and `\s` Unicode's. GNU grep 3.11's -P, in C.UTF-8 and
 * linked to PCRE2 10.42, found no `\d` in `٣` and no `\w` in `é` or `²`
 * without `(*UCP)`, and each with it. Linked to PCRE2 10.43+, grep sets
 * ASCII_BSD, which keeps `\d` ASCII under `(*UCP)` too (pcre2test 10.49):
 * `\p{Nd}`, what `\d` is under /u, is read the same by both, as `\P{Nd}`
 * is `\D` — in brackets too. Measured 2026-12-04. Read as PCRE reads it
 * ({@see PcreReading}): a `\d` in a quote, a comment or a verb's name is
 * text, and `\c\` is one atom.
 *
 * A CRLF line's CR is its ending, which the panel leaves out of the line it
 * matches: grep reads `$` as end-only, so `$`, `\z` and `\Z` are handed as
 * `(?=\r?\z)` — whatever newline verb the query names, zero-width (a
 * lookbehind keeps its one length on PCRE2 10.42), and with `.` left alone:
 * `(*ANYCRLF)` would stop it at a CR mid-line (measured, GNU grep 3.11,
 * PCRE2 10.42, 2026-12-04). An atom that can take a CR — `.`, a bracket
 * expression, `\s`, `\W`… — is handed as `(?:(?!\r\z)…)`: one character
 * still, any CR but that last one, so `foo(?!.)` finds `foo\r`. An escape
 * with an argument (`\p{…}`, `\x{…}`) is read in pieces, so is left as
 * typed: grep may miss a hit it ends on.
 */
final class GrepPcre
{
    /** What grep is asked whether it takes -P with: one that refuses the verb takes no -P. */
    public const string ASKED = '(*UCP)x';

    /** The atoms without an argument that can take a CR. */
    private const array TAKE_A_CR = ['.', '\N', '\s', '\W', '\v', '\R', '\H', '\X', '\C', '\D'];

    public static function of(string $regex): string
    {
        $handed = '(*UCP)';
        foreach (PcreReading::pieces($regex) as [$piece]) {
            $handed .= match (true) {
                '$' === $piece, '\z' === $piece, '\Z' === $piece => '(?=\r?\z)',
                \str_starts_with($piece, '[') => self::short(self::inBrackets($piece)),
                \in_array($piece, self::TAKE_A_CR, strict: true) => self::short(self::digits($piece)),
                default => self::digits($piece),
            };
        }

        return $handed;
    }

    /** $atom, one character, kept off a line's last CR. */
    private static function short(string $atom): string
    {
        return '(?:(?!\r\z)'.$atom.')';
    }

    /** A bracket expression's `\d` and `\D` rewritten, its quotes read whole (a POSIX class holds no `\`). */
    private static function inBrackets(string $brackets): string
    {
        return (string) \preg_replace_callback(
            '/\\\\Q.*?(?:\\\\E|\z)|\\\\c.|\\\\./s',
            static fn (array $m): string => self::digits($m[0]),
            $brackets,
        );
    }

    /** $piece, a `\d` or `\D` spelled as /u reads it. */
    private static function digits(string $piece): string
    {
        return match ($piece) {
            '\d' => '\p{Nd}',
            '\D' => '\P{Nd}',
            default => $piece,
        };
    }
}
