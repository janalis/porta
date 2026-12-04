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
 * matches: grep is handed `(*ANYCRLF)`, under which `\Z`, `.` and `(?m)$`
 * stop at that CR — but grep's `$` and `\z` do not (it reads `$` as
 * end-only), so both are handed as `\Z`: zero-width, so a lookbehind keeps
 * its one length. A lookahead on `\s` still sees the CR (measured, GNU grep
 * 3.11, PCRE2 10.42, 2026-12-04).
 */
final class GrepPcre
{
    /** What grep is asked whether it takes -P with: one that refuses the verb takes no -P. */
    public const string ASKED = '(*UCP)(*ANYCRLF)x';

    public static function of(string $regex): string
    {
        // Read as handed: under `(*ANYCRLF)` a CR ends an `(?x)` comment too.
        $handed = '(*UCP)';
        foreach (PcreReading::pieces('(*ANYCRLF)'.$regex) as [$piece]) {
            $handed .= match (true) {
                '$' === $piece, '\z' === $piece => '\Z',
                \str_starts_with($piece, '[') => self::inBrackets($piece),
                default => self::digits($piece),
            };
        }

        return $handed;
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
