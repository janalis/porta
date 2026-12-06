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
 * - in a lookbehind, which takes no `(?:\r?\n)` on PCRE2 before 10.43
 *   (Ubuntu 24.04's PHP links 10.42) nor past 255 characters on any, each
 *   is `\n` in a branch and `(?:\r\n)` in another: `(?<=a` break `)` is
 *   `(?<=a` break `|a(?:\r\n))` — a group, so `{2}` repeats the whole
 *   break; a quote's is `\E(?:\r\n)\Q`; a class is wrapped as anywhere.
 *   Branches of fixed lengths that differ are PCRE's of old, with no limit,
 *   byte for byte too (probed, PCRE2 10.42 and 10.49). One that cannot be
 *   copied into branches — holding a capture (the copy would renumber the
 *   groups; even under `(?n)`, not followed), an option set for the rest
 *   (`(?i)`, carried into the next branch), or more than four breaks
 *   (sixteen branches) — is read as anywhere where this PCRE takes it, and
 *   as typed where not: a CRLF file's break there then not found.
 *
 * A regex's own `\n` is its own.
 */
final class TypedLineBreaks
{
    /** The pattern searching files: $pattern with each typed break read where it stands. */
    public static function made(string $pattern): string
    {
        $made = '';
        $typed = ''; // the same, with each lookbehind that is not branched as typed
        $behind = []; // the open lookbehind's pieces and their layouts
        foreach ([...PcreReading::pieces($pattern), ['', PcreReading::TEXT, false]] as [$piece, $layout, $inBehind]) {
            if ($inBehind) {
                $behind[] = [$piece, $layout];

                continue;
            }
            [$read, $asTyped] = self::lookbehind($behind);
            $made .= $read.self::spelled($piece, $layout);
            $typed .= $asTyped.self::spelled($piece, $layout);
            $behind = [];
        }

        return SearchPattern::compiles($made) ? $made : $typed;
    }

    /**
     * A lookbehind — its opener, then its pieces up to its `)` — branched;
     * or, where it cannot be, read as anywhere and as typed.
     *
     * @param list<array{string, int}> $pieces
     *
     * @return array{string, string}
     */
    private static function lookbehind(array $pieces): array
    {
        $opener = '(' === ($pieces[0][0] ?? '') ? 4 : 1; // `(` `?` `<` `=`, or `(*plb:`
        $head = \implode('', \array_column(\array_slice($pieces, offset: 0, length: $opener), column_key: 0));
        $body = \array_slice($pieces, $opener);
        $branched = self::branched($body);
        $read = $head.\implode('', \array_map(static fn (array $piece): string => self::spelled(...$piece), $body));

        return null === $branched ? [$read, $head.\implode('', \array_column($body, column_key: 0))] : [$head.$branched, $head.$branched];
    }

    /**
     * $body with each typed break `\n` in a branch and `(?:\r\n)` in
     * another; null where it holds a capture, sets an option for the rest,
     * or has more than four breaks.
     *
     * @param list<array{string, int}> $body
     */
    private static function branched(array $body): ?string
    {
        $variants = [''];
        $branches = 1;
        foreach ($body as $at => [$piece, $layout]) {
            $ways = match (true) {
                "\\\n" === $piece, "\n" === $piece && PcreReading::TEXT === $layout => [$piece, '(?:\r\n)'],
                \str_starts_with($piece, '\\Q') && \str_contains($piece, "\n") => [$piece, \str_replace("\n", replace: '\E(?:\r\n)\Q', subject: $piece)],
                default => [self::spelled($piece, $layout)],
            };
            $variants = \array_merge(...\array_map(
                static fn (string $variant): array => \array_map(static fn (string $way): string => $variant.$way, $ways),
                $variants,
            ));
            $branches *= \count($ways);
            if ($branches > 16 || self::uncopied($body, $at)) {
                return null;
            }
        }

        return \implode('|', $variants);
    }

    /**
     * Whether the piece at $at in $body opens what a copy would change: a
     * capture — `(` but not `(?`, save `(?<name>`, `(?'name'`, `(?P<name>` —
     * or an option set for the rest, `(?i)`. (A verb is read whole.)
     *
     * @param list<array{string, int}> $body
     */
    private static function uncopied(array $body, int $at): bool
    {
        $next = ($body[$at + 1][0] ?? '').($body[$at + 2][0] ?? '').($body[$at + 3][0] ?? '');

        return 1 === \preg_match('/^\(\?[\^a-zA-Z-]*\)/', $body[$at][0]) || ('(' === $body[$at][0] && 1 !== \preg_match('/^\?(?!<[a-zA-Z_]|\'|P<)/', $next));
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
