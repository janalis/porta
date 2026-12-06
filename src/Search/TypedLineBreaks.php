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
 *   is `\n` or `\r\n` in a branch of its own: `(?<=a` break `)` is
 *   `(?<=a` break `|a\r\n)`. Branches of fixed lengths that differ are
 *   PCRE's of old, with no limit, byte for byte too (probed, PCRE2 10.42 and
 *   10.49). Left as typed — a CRLF file's break there not found — in one
 *   holding a capture (a copy would renumber the groups), a quote with a
 *   break in it, or more than four breaks (sixteen branches).
 *
 * A regex's own `\n` is its own.
 */
final class TypedLineBreaks
{
    /** The pattern searching files: $pattern with each typed break read where it stands. */
    public static function made(string $pattern): string
    {
        $made = '';
        $behind = []; // the outermost open lookbehind's pieces and their layouts
        foreach (PcreReading::pieces($pattern) as [$piece, $layout, $inBehind]) {
            if ($inBehind) {
                $behind[] = [$piece, $layout];

                continue;
            }
            $made .= self::branched($behind).self::spelled($piece, $layout);
            $behind = [];
        }

        return $made.self::branched($behind);
    }

    /**
     * A lookbehind — its opener, then its pieces up to its `)` — with each
     * typed break in a branch as `\n` and in another as `\r\n`; as typed
     * where it holds none, a capture or more than four. (A break in a quote
     * is no typed break here: it stays as typed.)
     *
     * @param list<array{string, int}> $pieces
     */
    private static function branched(array $pieces): string
    {
        $opener = '(' === ($pieces[0][0] ?? '') ? 4 : 1; // `(` `?` `<` `=`, or `(*plb:`
        $head = \implode('', \array_column(\array_slice($pieces, offset: 0, length: $opener), column_key: 0));
        $body = \array_slice($pieces, $opener);
        $variants = [''];
        foreach ($body as $at => [$piece, $layout]) {
            $breaks = "\\\n" === $piece || ("\n" === $piece && PcreReading::TEXT === $layout);
            $variants = \array_merge(...\array_map(
                static fn (string $variant): array => $breaks ? [$variant.$piece, $variant.'\r\n'] : [$variant.$piece],
                $variants,
            ));
            $variants = self::captures($body, $at) || \count($variants) > 16 ? [] : $variants;
            if ([] === $variants) {
                return $head.\implode('', \array_column($body, column_key: 0));
            }
        }

        return $head.\implode('|', $variants);
    }

    /**
     * Whether the piece at $at in $pieces opens a capture: `(` but not `(?`
     * — save `(?<name>`, `(?'name'`, `(?P<name>`. (A verb or `(*atomic:` is
     * read whole.)
     *
     * @param list<array{string, int}> $pieces
     */
    private static function captures(array $pieces, int $at): bool
    {
        $next = ($pieces[$at + 1][0] ?? '').($pieces[$at + 2][0] ?? '').($pieces[$at + 3][0] ?? '');

        return '(' === $pieces[$at][0] && 1 !== \preg_match('/^\?(?!<[a-zA-Z_]|\'|P<)/', $next);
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
