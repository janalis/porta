<?php

declare(strict_types=1);

namespace Porta\Search;

/**
 * A PCRE pattern read in pieces as PCRE reads it, for the rewrites that must
 * not touch text: what a typed line break means ({@see TypedLineBreaks}) and
 * what grep -P is handed ({@see GrepPcre}). One reading serves both, so a
 * piece one of them mistook is mistaken by neither.
 *
 * A piece is a quote (`\Q…\E`), an escape (`\cX`, `\x{…}`, `\p{…}` are
 * each one), a
 * bracket expression (a POSIX class or a quote in it read whole, the scan
 * stopping at the first `]`), an `(?#…)` comment, a callout's string
 * (`(?C"…")`, `(?C{…})`), an `(?x)` comment to the line break its newline
 * verb names, a verb with a name (`(*MARK:…)`, `(*:…)`), a group
 * opener (`(`, `(?x:`, `(*atomic:`), an option setting (`(?x)`), or one
 * character. Each comes with what is in effect there:
 *
 * - the layout: whether `(?x)` (or `(?xx)`) is on. Scoped as PCRE scopes
 *   it — `(?x)` to the end of its group, `(?x:…)` inside one, `(?-x)` and
 *   `(?^)` turning it off (probed). `(?xx)` reaches brackets only for space
 *   and tab — a line break there is a member (probed, PCRE2 10.49) — so
 *   for a line break the two are one;
 * - whether it is in a lookbehind: `(?<=`, `(?<!`, `(?<*` or one of their alpha
 *   names (`(*plb:`, `(*negative_lookbehind:`…);
 * - whether it is in a lookahead: `(?=`, `(?!`, `(?*` or one of theirs
 *   (`(*pla:`, `(*negative_lookahead:`…);
 * - whether it is caseless: from where the pattern starts (`-i`), `(?i)`
 *   on, `(?-i)` and `(?^)` off, scoped as the layout is.
 */
final class PcreReading
{
    /** No `(?x)`: whitespace is text. */
    public const int TEXT = 0;

    /** `(?x)`: whitespace is layout, `#` starts a comment. */
    public const int LAYOUT = 1;

    /**
     * Under each newline verb: what ends an `(?x)` comment, as a regex — in a
     * pattern that is UTF-8, and so runs under /u; and one line break that
     * does. One table, so a verb cannot be read by one and not the other.
     */
    private const array NEWLINES = [
        'CR' => ['\r', "\r"],
        'LF' => ['\n', "\n"],
        'CRLF' => ['\r\n', "\r\n"],
        'ANYCRLF' => ['\r|\n', "\n"],
        'ANY' => ['\r|\n|\x0b|\x0c|\xc2\x85|\xe2\x80[\xa8\xa9]', "\n"],
        'NUL' => ['\x00', "\0"],
    ];

    /** What ends an `(?x)` comment under `(*ANY)` in a pattern that is not UTF-8, so runs byte for byte: NEL is one byte. */
    private const string ANY_BYTES = '\r|\n|\x0b|\x0c|\x85';

    /**
     * An escape, read whole: a quote; `\cX`; one character given by an
     * argument — a property (`\pL`, `\p{…}`), a code (`\x41`, `\x{…}`,
     * `\o{…}`, `\015`, `\N{U+…}`); a number, all its digits — a
     * backreference, or by the groups before it octal, whose code is three
     * digits at most, the rest text ({@see GrepPcre::octal()} splits them) —
     * or a backslash and the character after it.
     */
    private const string ESCAPE = '/\G\\\\(?:Q.*?(?:\\\\E|\z)|c.|[pP](?:\{[^}]*\}|.)|x(?:\{[^}]*\}|[0-9a-fA-F]{1,2})|o\{[^}]*\}|0[0-7]{0,2}|N\{U\+[^}]*\}|[1-9]\d*|.)/s';

    /** The alpha names of a lookbehind. */
    private const array BEHIND = ['plb', 'nlb', 'naplb', 'positive_lookbehind', 'negative_lookbehind', 'non_atomic_positive_lookbehind'];

    /** The alpha names of a lookahead. */
    private const array AHEAD = ['pla', 'nla', 'napla', 'positive_lookahead', 'negative_lookahead', 'non_atomic_positive_lookahead'];

    /**
     * $pattern's pieces, each with the layout in effect there, whether it is
     * in a lookbehind, whether in a lookahead, and whether caseless — as it
     * starts out when $caseless.
     *
     * @return \Generator<int, array{string, int, bool, bool, bool}>
     */
    public static function pieces(string $pattern, bool $caseless = false): \Generator
    {
        $layout = self::TEXT;
        $caselesses = []; // whether each open group opened caseless
        $behind = false;
        $layouts = []; // the layout where each open group opened
        $behinds = []; // whether each open group opened in a lookbehind
        $ahead = false;
        $aheads = []; // whether each open group opened in a lookahead
        $newline = self::newline($pattern);
        $ends = 'ANY' === $newline && !\mb_check_encoding($pattern, encoding: 'UTF-8') ? self::ANY_BYTES : self::NEWLINES[$newline][0];
        $length = \strlen($pattern);
        $at = 0;
        while ($at < $length) {
            $piece = self::TEXT !== $layout && '#' === $pattern[$at] ? self::comment($pattern, $at, $ends) : self::piece($pattern, $at);
            $at += \strlen($piece);
            if (self::opens($piece)) {
                $layouts[] = $layout;
                $caselesses[] = $caseless;
                $behinds[] = $behind;
                $aheads[] = $ahead;
                $next = \substr($pattern, $at, length: 3);
                $behind = $behind || self::opensLookbehind($piece, $next);
                $ahead = $ahead || self::opensLookahead($piece, $next);
            }
            if (')' === $piece) {
                $behind = \array_pop($behinds) ?? $behind;
                $ahead = \array_pop($aheads) ?? $ahead;
            }
            $sets = \str_starts_with($piece, '(?') && !\str_starts_with($piece, '(?#') && !\str_starts_with($piece, '(?C');
            $layout = match (true) {
                ')' === $piece => \array_pop($layouts) ?? $layout,
                $sets => self::layoutAfter($piece, $layout),
                default => $layout,
            };
            $caseless = match (true) {
                ')' === $piece => \array_pop($caselesses) ?? $caseless,
                $sets => self::sets($piece, letter: 'i') ?? $caseless,
                default => $caseless,
            };

            yield [$piece, $layout, $behind, $ahead, $caseless];
        }
    }

    /** The piece at $at, outside an `(?x)` comment. */
    private static function piece(string $pattern, int $at): string
    {
        $m = [];
        $read = match ($pattern[$at]) {
            '\\' => \preg_match(self::ESCAPE, $pattern, $m, offset: $at),
            '[' => \preg_match('/\G\[\^?\]?(?:\[([:.=])[^\]]*?\1\]|\\\\Q.*?(?:\\\\E|\z)|\\\\.|[^\]])*\]/s', $pattern, $m, offset: $at),
            '(' => \preg_match(
                '/\G\(\?#[^)]*\)|\G\(\?C(?:\{(?:[^}]|\}\})*\}|([`\'"^%#$])(?:(?!\1).|\1\1)*\1)\)|\G\(\*(?:[A-Z_][A-Z\d_]*)?(?:=\d+|:[^)]*)?\)|\G\(\*[a-z_]+:|\G\(\?\^?[a-zA-Z]*(?:-[a-zA-Z]*)?[:)]/s',
                $pattern,
                $m,
                offset: $at,
            ),
            default => 0,
        };

        return 1 === $read ? $m[0] : $pattern[$at];
    }

    /** An `(?x)` comment from its `#` at $at to the line break that ends it, which $ends matches. */
    private static function comment(string $pattern, int $at, string $ends): string
    {
        $m = [];
        \preg_match('/\G#.*?(?=(?:'.$ends.')|\z)/s', $pattern, $m, offset: $at);

        return $m[0] ?? '#';
    }

    /** A line break that ends an `(?x)` comment in $pattern, under its leading verbs. */
    public static function lineBreak(string $pattern): string
    {
        return self::NEWLINES[self::newline($pattern)][1];
    }

    /**
     * The newline convention $pattern's leading verbs name — the last of
     * `(*CR)`, `(*LF)`, `(*CRLF)`, `(*ANYCRLF)`, `(*ANY)`, `(*NUL)` — or LF,
     * PHP's (probed). A delimiter may come first. Under `(*ANY)` a lone
     * `\x85` ends a comment only in a pattern that is not UTF-8: a UTF-8
     * pattern matched byte for byte (fit() drops /u for a Latin-1 line) may
     * end one at an `Å`'s `\x85` this reading does not.
     */
    private static function newline(string $pattern): string
    {
        $m = [];
        \preg_match_all('/\G\/?\(\*([A-Z_][A-Z\d_]*)(?:=\d+)?\)/', $pattern, $m);
        $newline = \array_values(\array_intersect($m[1], \array_keys(self::NEWLINES)));

        return $newline[\count($newline) - 1] ?? 'LF';
    }

    /**
     * Whether $piece, followed by $next, opens a capture: `(` but not `(?`
     * nor `(*`, save `(?<name>` (any name: /u takes `(?<é>`), `(?'name'`,
     * `(?P<name>` — under `(?n)` too, and in `(?|…)` where it may not count
     * one more: a count by this is never too low.
     */
    public static function opensCapture(string $piece, string $next): bool
    {
        return '(' === $piece && 1 !== \preg_match('/^(?:\?(?!<[^=!*]|\'|P<)|\*)/', $next);
    }

    /** Whether $piece, followed by $next, opens a lookahead: `(?=`, `(?!`, `(?*`, or one of their alpha names. */
    public static function opensLookahead(string $piece, string $next): bool
    {
        return self::opens($piece) && self::looks($piece, $next, opener: '/^\?[=!*]/', names: self::AHEAD);
    }

    /** Whether $piece, followed by $next, opens an assertion: a lookahead or a lookbehind, either way. */
    public static function opensAssertion(string $piece, string $next): bool
    {
        return self::opensLookahead($piece, $next) || self::opensLookbehind($piece, $next);
    }

    /** Whether $piece, followed by $next, opens a lookbehind: `(?<=`, `(?<!`, `(?<*`, or one of their alpha names. */
    private static function opensLookbehind(string $piece, string $next): bool
    {
        return self::opens($piece) && self::looks($piece, $next, opener: '/^\?<[=!*]/', names: self::BEHIND);
    }

    /**
     * $pieces read as atoms: under $utf a UTF-8 character whole (a piece is a
     * byte), and what is no atom left out — a comment, an empty quote's ends,
     * `(?x)` layout: PCRE2's list, U+0085, U+200E, U+200F, U+2028 and U+2029
     * under UTF, NEL's byte without.
     *
     * @param list<array{string, int}> $pieces
     *
     * @return list<array{string, int}>
     */
    // @mago-expect lint:no-boolean-flag-parameter -- whether the pattern is UTF-8 is the one fact the reading takes
    public static function atoms(array $pieces, bool $utf): array
    {
        $texts = [];
        $layouts = [];
        foreach ($pieces as [$piece, $layout]) {
            $last = \array_key_last($texts); // null only first, where a delimiter or an opener is
            if ($utf && null !== $last && 1 === \preg_match('/^[\x80-\xBF]$/', $piece)) {
                $texts[$last] .= $piece;
                continue;
            }
            $texts[] = $piece;
            $layouts[] = $layout;
        }
        $atoms = \array_map(static fn (string $text, int $layout): array => [$text, $layout], $texts, $layouts);

        return \array_values(\array_filter($atoms, static fn (array $atom): bool => !self::noAtom($atom[0], $atom[1])));
    }

    /** Whether $piece, under $layout, is no atom: a comment, an empty quote's ends, `(?x)` layout — a UTF-8 character whole. */
    public static function noAtom(string $piece, int $layout): bool
    {
        $space = 1 === \preg_match('/^(?:[ \t\n\x0B\f\r\x85]|\xC2\x85|\xE2\x80[\x8E\x8F\xA8\xA9])$/', $piece);

        return \str_starts_with($piece, '(?#') || \in_array($piece, ['\Q\E', '\E'], strict: true) || (self::LAYOUT === $layout && ($space || \str_starts_with($piece, '#')));
    }

    /**
     * The verbs $pattern leads with that set an option — `(*UTF)`, `(*UCP)`,
     * a newline or `\R` verb, `(*LIMIT_MATCH=n)`, `(*NO_…)`, and any newer
     * one (`(*CASELESS_RESTRICT)`) — which hold only at its start; a control
     * verb, `(*F)`, `(*COMMIT)`, `(*MARK:n)`, is a branch's first atom.
     */
    public static function leadingOptions(string $pattern): string
    {
        $m = [];
        \preg_match('/^(?:\(\*(?!(?:ACCEPT|F|FAIL|COMMIT|PRUNE|SKIP|THEN)\))[A-Z_][A-Z\d_]*(?:=\d+)?\))*/', $pattern, $m);

        return $m[0] ?? '';
    }

    /**
     * Whether $pattern holds what PCRE2's auto-possessification can read
     * wrong (PCRE2Project/pcre2#1100): a possessive quantifier — a `+` after
     * a `?`, `}`, `*` or `+`, comments and layout between — or an atomic
     * group, `\R` and `\X` among them. Read under $utf as {@see atoms()};
     * loose on purpose.
     */
    public static function possessive(string $pattern, bool $utf): bool
    {
        $pieces = [];
        foreach (self::pieces($pattern) as [$piece, $layout]) {
            $pieces[] = [$piece, $layout];
        }
        $text = \array_column(self::atoms($pieces, $utf), column_key: 0);

        return \array_any(
            $text,
            static fn (string $piece, int $at): bool => (
                ('+' === $piece && \in_array($text[$at - 1] ?? '', ['?', '}', '*', '+'], strict: true))
                || ('(' === $piece && '?' === ($text[$at + 1] ?? '') && '>' === ($text[$at + 2] ?? ''))
                || \str_starts_with($piece, '(*atomic')
                || \str_starts_with($piece, '(*asr')
                || \in_array($piece, ['\R', '\X'], strict: true) // each an atomic group: `.+\R` missed `xa` and a form feed
            ),
        );
    }

    /** Whether $piece opens a group: `(`, `(?x:`, `(?:`, `(*atomic:`. */
    public static function opens(string $piece): bool
    {
        return '(' === $piece || (\str_ends_with($piece, ':') && (\str_starts_with($piece, '(?') || \str_starts_with($piece, '(*')));
    }

    /**
     * Whether the group $piece opens, followed by $next, is an assertion
     * that way: `(` then what $opener matches, or one of the alpha $names.
     *
     * @param list<string> $names
     */
    private static function looks(string $piece, string $next, string $opener, array $names): bool
    {
        return '(' === $piece
            ? 1 === \preg_match($opener, $next)
            : \in_array(\substr($piece, offset: 2, length: -1), $names, strict: true);
    }

    /** The layout in effect after the option setting $piece, where $was was. */
    private static function layoutAfter(string $piece, int $was): int
    {
        return match (self::sets($piece, letter: 'x')) {
            true => self::LAYOUT,
            false => self::TEXT,
            null => $was,
        };
    }

    /** Whether the option setting $piece turns $letter on (true), off (`(?-…)`, `(?^)`: false), or leaves it (null). */
    private static function sets(string $piece, string $letter): ?bool
    {
        [$on, $off] = \explode('-', \trim($piece, characters: '(?:)'), limit: 2) + [1 => ''];

        return match (true) {
            \str_contains($on, $letter) => true,
            \str_starts_with($on, '^') || \str_contains($off, $letter) => false,
            default => null,
        };
    }
}
