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
 * is `\D` — in brackets too. Measured 2026-12-04. Read as PCRE reads it:
 * a quote's `\d` is text, as an `(?#…)` comment's is, and `\c\` is one atom.
 */
final class GrepPcre
{
    /** What grep is asked whether it takes -P with: one that refuses the verb takes no -P. */
    public const string ASKED = '(*UCP)x';

    public static function of(string $regex): string
    {
        return '(*UCP)'
        .\preg_replace_callback(
            '/\\\\Q.*?(?:\\\\E|\z)|\\\\c.|\(\?#[^)]*\)|\\\\./s',
            static fn (array $m): string => match ($m[0]) {
                '\d' => '\p{Nd}',
                '\D' => '\P{Nd}',
                default => $m[0],
            },
            $regex,
        );
    }
}
