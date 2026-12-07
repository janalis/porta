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
 *   break; each in a quote is `\E(?:\r\n)\Q`; a class is wrapped as
 *   anywhere, as is a break in a lookahead, of no length, in every branch:
 *   one that mixed `\n` outside with `(?:\r\n)` in a `(?!` would find on
 *   an LF line what as typed is refused (fuzzed, 10.49). One holding an
 *   atomic group or a possessive is not branched: a branch of it failing in
 *   the CRLF copy, it takes another. Nor is one with a break in a nested
 *   lookbehind that holds what reads past its end (a copy of two lengths
 *   reads it otherwise), or sits where a `(*THEN)`, a negative or a
 *   condition would take another way where a copy fails there. Branches of fixed lengths that differ are PCRE's of old, with
 *   no limit, byte for byte too (probed, PCRE2 10.42 and 10.49). One not
 *   copied into branches — holding a capture (the copy would renumber the
 *   groups; even under `(?n)`, not followed), an option set at its top for
 *   the rest (`(?i)`, carried into the next branch), or more than four
 *   breaks outside a quote (sixteen branches; a quote past what they leave
 *   is branched all one way or the other) — is read as anywhere; and
 *   either is kept only where the pattern still compiles under /u, and
 *   byte for byte (fit(), a Latin-1 line) wherever as typed it does. Each
 *   lookbehind is decided in turn, the first form that passes kept: else as
 *   typed, a CRLF file's break there not found. One holding a backtracking
 *   verb (`(*COMMIT)`, `(*PRUNE)`, `(*SKIP)`) is as typed: a second way
 *   to match lets the match backtrack into the verb, which aborts it at
 *   that start. `(*THEN)` moves on to the next branch, so one holding it
 *   is branched — but not where a break sits in branches (in the CRLF
 *   copy that branch fails early, and another is tried), nor, loose, where
 *   it may vary as typed (the copies' `|` would hold it) — and read as
 *   anywhere only where branches hold it, a group's or the lookbehind's
 *   own (`(?:x(*THEN)y|z)`; not a condition's `|`, nor the one of `(?|`):
 *   loose, it fails the lookbehind before its other length is tried
 *   (fuzzed, 10.49). Nor is one holding what reads past its end — a
 *   lookahead, `\b`, `$`… — read as anywhere, nor branched where it may be
 *   of more than one length as typed or once branched (`(?:x` break
 *   `|yz)`): a lookbehind of more than one length ends the subject where
 *   it ends, so `(?=b)` and `\b` never hold there, `(?!b)` and `\B` always
 *   do (probed, 10.49). A verb in an assertion nested in
 *   it counts too: a `(*COMMIT)` in a lookahead aborts the whole match,
 *   and the CRLF branch, starting a character earlier, can reach it where
 *   as typed nothing does (`(?<=(?=a(*COMMIT)b)a.` break `)c|z` finds the
 *   `z` of `aqx` break `cz` as typed only — probed, 10.49).
 *
 * A regex's own `\n` is its own.
 */
final class TypedLineBreaks
{
    /** A group of {@see looseThen()}'s is a condition: its `|` is no branch. */
    private const int CONDITION = 1;

    /** It has a `|` of its own. */
    private const int BRANCHES = 2;

    /** It holds a (*THEN) it does not hold back: one with no branches of its own around it. */
    private const int LOOSE_THEN = 4;

    /** It holds a typed break, in a group of its own or not. */
    private const int HOLDS_BREAK = 8;

    /** It is an assertion: of no length, whatever its branches. */
    private const int ASSERTION = 16;

    /** What reads the character after it, past a lookbehind's end — and `^` too where `(?m)` may be on. */
    private const array READS_PAST = ['\b', '\B', '$', '\z', '\Z'];

    /** The pattern searching files: $pattern with each typed break read where it stands. */
    public static function made(string $pattern): string
    {
        if (!\str_contains($pattern, "\n")) {
            return $pattern; // no break typed, none to read: the common query, built often
        }
        $outside = ['']; // the pattern between its lookbehinds, spelled
        $forms = []; // each lookbehind's forms better than as typed, the best first
        $chosen = []; // each lookbehind as typed, until a better form is kept
        $behind = []; // the open lookbehind's pieces and their layouts
        // Under `(?m)` a `^` reads the character before it — after a break, the one past it. Any `m` set anywhere
        // counts; SearchPattern sets no `m` flag after the delimiter.
        $readers = [
            ...self::READS_PAST,
            ...(1 === \preg_match('/\(\?[\^a-zA-Z-]*m/', $pattern) ? ['^'] : []),
            // Under (*CRLF) a `.` at a CR reads on: it takes none followed by a `\n` — but not under a `(?s)` set at the
            // top, first, that nothing turns off or resets: where else `(?s)` is on is not followed.
            ...("\r\n" === PcreReading::lineBreak($pattern) ? ['\N', ...(self::dotAllEverywhere($pattern) ? [] : ['.'])] : []),
        ];
        foreach ([...PcreReading::pieces($pattern), ['', PcreReading::TEXT, false]] as [$piece, $layout, $inBehind]) {
            if ($inBehind) {
                $behind[] = [$piece, $layout];

                continue;
            }
            if ([] !== $behind) {
                [$forms[], $chosen[]] = self::forms($behind, $readers);
                $outside[] = '';
                $behind = [];
            }
            $outside[\array_key_last($outside)] .= self::spelled($piece, $layout);
        }
        $typed = self::joined($outside, $chosen);
        foreach ($forms as $at => $ways) {
            foreach ($ways as $way) {
                $tried = $chosen;
                $tried[$at] = $way;
                if (self::noWorse(self::joined($outside, $tried), $typed)) {
                    $chosen = $tried;

                    break;
                }
            }
        }

        return self::joined($outside, $chosen);
    }

    /**
     * Whether `(?s)` is on throughout $pattern: set at its top, after its
     * delimiter and leading verbs, and nowhere turned off (`-s`) or reset
     * (`(?^`) — read anywhere, in a quote too, the safe way.
     */
    private static function dotAllEverywhere(string $pattern): bool
    {
        return 1 === \preg_match('/^.(?:\(\*[A-Z_]+(?:=\d+)?\))*\(\?[a-zA-Z]*s[a-zA-Z]*\)/', $pattern) && 1 !== \preg_match('/\(\?[a-zA-Z]*(?:-[a-zA-Z]*s|\^)/', $pattern);
    }

    /**
     * Whether $pattern compiles: under /u — where $typed does not, the
     * regex is bad whichever is kept — and byte for byte, as fit() matches
     * a Latin-1 line, wherever $typed does (a `\x{263A}` compiles there in
     * neither).
     */
    private static function noWorse(string $pattern, string $typed): bool
    {
        $bytes = SearchPattern::fit($pattern, subject: "\xff");

        return SearchPattern::compiles($pattern) && (SearchPattern::compiles($bytes) || !SearchPattern::compiles(SearchPattern::fit($typed, subject: "\xff")));
    }

    /**
     * $outside with each lookbehind of $behinds in its place.
     *
     * @param non-empty-list<string> $outside
     * @param list<string> $behinds
     */
    private static function joined(array $outside, array $behinds): string
    {
        $joined = $outside[0];
        foreach ($behinds as $at => $behind) {
            $joined .= $behind.$outside[$at + 1];
        }

        return $joined;
    }

    /**
     * A lookbehind's forms — its opener, then its pieces up to its `)` —
     * the best first, branched and read as anywhere, each unlike as typed
     * (none where it holds a backtracking verb; no anywhere one where it
     * holds a `(*THEN)` no branches hold, one in a nested lookbehind, or
     * reads past its end; no branched one where it reads past its end and
     * may vary, where it holds a `(*THEN)` and a break in branches, a loose
     * `(*THEN)` and may vary, or a break in an atomic group or a possessive
     * — nor its break in a nested lookbehind copied, see branched()); then
     * it as typed.
     *
     * @param list<array{string, int}> $pieces
     * @param list<string> $readers what reads past where it stands, in this pattern
     *
     * @return array{list<string>, string}
     */
    private static function forms(array $pieces, array $readers): array
    {
        $opener = '(' === $pieces[0][0] ? 4 : 1; // `(` `?` `<` `=`, or `(*plb:`
        $head = \implode('', \array_column(\array_slice($pieces, offset: 0, length: $opener), column_key: 0));
        $body = \array_slice($pieces, $opener);
        $text = \array_column($body, column_key: 0);
        $typed = $head.\implode('', $text);
        $readsPast = self::readsPastItsEnd($text, $readers);
        $loose = self::looseThen($text);
        // Copies joined by a `|` hold a loose (*THEN): where the lookbehind as typed may be of more than one length, its others are tried.
        // A break in branches before a held (*THEN) fails its branch early, in the CRLF copy, where the typed one went on:
        // another is tried. Any (*THEN) counts — where it sits is not followed.
        $then = [] !== \preg_grep('/^\(\*THEN/', $text);
        $varies = self::mayVary($text);
        $refused = ($readsPast && $varies) || ($then && self::breakInBranches($body)) || ($loose && $varies) || self::atomic($body);
        $readsInNested = self::inNestedBehind($text, static fn (string $piece, string $next): bool => self::readsPast($piece, $next, $readers));
        $branched = $refused ? null : self::branched($body, !self::reacts($text) && !$readsInNested);
        $thenInNested = self::inNestedBehind($text, static fn (string $piece): bool => \str_starts_with($piece, '(*THEN'));
        $anywhere = $head.\implode('', \array_map(static fn (array $piece): string => self::spelled(...$piece), $body));
        $better = [] !== \preg_grep('/^\(\*(?:COMMIT|PRUNE|SKIP)/', $text) // by its verb, not a mark's name
            ? []
            : [...(null === $branched ? [] : [$head.$branched]), ...($readsPast || $loose || $thenInNested ? [] : [$anywhere])];

        return [\array_values(\array_diff($better, [$typed])), $typed];
    }

    /**
     * Whether $body holds a break in an atomic group (`(?>`, `(*atomic:`),
     * or a possessive quantifier (`?+`, `{2}+`) anywhere — what it repeats is
     * not followed: in the CRLF copy a branch failing at the break, it takes
     * another where as typed it kept the first and failed (`(?>` break `|`
     * break `x)y`, probed 10.49).
     *
     * @param list<array{string, int}> $body
     */
    private static function atomic(array $body): bool
    {
        $atomic = [false]; // the body, then each group open in it: whether it is in an atomic group
        foreach ($body as $at => [$piece, $layout]) {
            $previous = $body[$at - 1][0] ?? '';
            $inside = $atomic[\count($atomic) - 1] ?? false;
            $break = self::typedBreak($piece, $layout) || (\str_starts_with($piece, '\\Q') && \str_contains($piece, "\n"));
            if (($inside && $break) || ('+' === $piece && \in_array($previous, ['?', '}'], strict: true))) {
                return true;
            }
            $opens = '(*atomic:' === $piece || ('(' === $piece && \str_starts_with(($body[$at + 1][0] ?? '').($body[$at + 2][0] ?? ''), '?>'));
            $atomic = match (true) {
                PcreReading::opens($piece) => [...$atomic, $inside || $opens],
                ')' === $piece => \array_slice($atomic, offset: 0, length: -1),
                default => $atomic,
            };
        }

        return false;
    }

    /**
     * Whether, in $text, what is around an assertion that fails may take
     * another way — a `(*THEN)`, a negative assertion, a condition — so a
     * nested lookbehind's copy failing at a break finds what as typed is
     * refused. Without them, it fails one copy only: fewer matches, none new.
     *
     * @param list<string> $text
     */
    private static function reacts(array $text): bool
    {
        return \array_any(
            $text,
            static fn (string $piece, int $at): bool => (
                \str_starts_with($piece, '(*THEN')
                || ('?' === ($text[$at - 1] ?? '') && PcreReading::opens($piece))
                || ('(' === $piece && 1 === \preg_match('/^\?<?!/', \implode('', \array_slice($text, $at + 1, length: 3))))
                || 1 === \preg_match('/^\(\*(?:nl[ab]|negative_look(?:ahead|behind)):$/', $piece)
            ),
        );
    }

    /**
     * Whether a nested lookbehind in $text holds a piece $holds says yes to,
     * given what follows it: what reads past its end ({@see readsPast()}),
     * which of two lengths it would read otherwise; a `(*THEN)`, which of
     * two lengths, as anywhere, fails it before its other is tried.
     *
     * @param list<string> $text
     * @param \Closure(string, string): bool $holds
     */
    private static function inNestedBehind(array $text, \Closure $holds): bool
    {
        $behind = [false]; // the body, then each group open in it: whether it is in a nested lookbehind
        foreach ($text as $at => $piece) {
            $next = \implode('', \array_slice($text, $at + 1, length: 3));
            $inside = $behind[\count($behind) - 1] ?? false;
            if ($inside && $holds($piece, $next)) {
                return true;
            }
            $behind = match (true) {
                PcreReading::opens($piece) => [...$behind, $inside || (PcreReading::opensAssertion($piece, $next) && !PcreReading::opensLookahead($piece, $next))],
                ')' === $piece => \array_slice($behind, offset: 0, length: -1),
                default => $behind,
            };
        }

        return false;
    }

    /**
     * Whether $text, a lookbehind's body, may be of more than one length as
     * typed — what PCRE lets vary there: a quantifier (`?` but not the one
     * of `(?`, `{n,m}`; a `{2}` is fixed), a `|`, a condition, `\R`, a
     * backreference (`\1`, `\k`, `\g`, `(?P=n)`) or a call (`(?1)`,
     * `(?&n)`, `(?P>n)`, `\g<1>`) — not in an assertion, of no length. A
     * group's `|` counts whatever its branches' lengths, which are not
     * measured; the lookbehind's own does not, each branch of its own. A
     * `*`, `+`, `\X`, `\C` or `(?R)` would not compile there.
     *
     * @param list<string> $text
     */
    private static function mayVary(array $text): bool
    {
        $inAssertion = [false]; // the body, then each group open in it: whether it is in an assertion
        foreach ($text as $at => $piece) {
            $next = \implode('', \array_slice($text, $at + 1, length: 3));
            $inside = $inAssertion[\count($inAssertion) - 1] ?? false;
            $own = 1 === \count($inAssertion) && '|' === $piece; // the lookbehind's own: each branch is of its own length
            if (!$inside && !$own && self::varies($piece, $text[$at - 1] ?? '', $next)) {
                return true;
            }
            $inAssertion = match (true) {
                PcreReading::opens($piece) => [...$inAssertion, $inside || PcreReading::opensAssertion($piece, $next)],
                ')' === $piece => \array_slice($inAssertion, offset: 0, length: -1),
                default => $inAssertion,
            };
        }

        return false;
    }

    /**
     * Whether $piece, after the piece $previous and followed by $next, may
     * stand for more than one length. After a `?`, a `|` or `(` opens a
     * group or a condition (`(?|`, `(?(`) — or follows a `?` quantifier,
     * which varies already.
     */
    private static function varies(string $piece, string $previous, string $next): bool
    {
        return (
            ('{' === $piece && 1 !== \preg_match('/^\d{1,2}\}/', $next)) // not `{2}`, which repeats a fixed count
            || ('|' === $piece && '?' !== $previous) // not the one of `(?|`, which opens a group
            || ('?' === $piece && '(' !== $previous) // after a bare `(`, not `\(`, it opens a group
            || ('?' === $previous && PcreReading::opens($piece)) // a condition: `(?(`, `(?(*pla:`
            || ('(' === $piece && 1 === \preg_match('/^\?(?:[\d+&-]|P[>=])/', $next))
            || 1 === \preg_match('/^\\\\(?:[Rkg]|[1-9])/', $piece)
        );
    }

    /**
     * Whether $text, a lookbehind's body, holds what reads past where it
     * ends: a lookahead, one of $readers (`\b`, `\B`, `$`, `\z`, `\Z`; `^`
     * under `(?m)`; `.` and `\N` under `(*CRLF)`) — or a call, which may
     * hold one. A lookbehind of more than one length ends the subject where
     * it ends (probed, PCRE2 10.49): there `(?=b)` and `\b` never hold, `(?!b)`,
     * `\B` and `$` always do. A lookahead that stays inside it would be read
     * right (`(?<=(?=a)(a)…)`), but how far one reaches is not followed.
     * Nor is it branched where it may be of more than one length as typed
     * (a quantifier, a `|`, a condition…): its copies, the CRLF one longer,
     * would read it differently — LF lines too (probed, 10.49).
     *
     * @param list<string> $text
     * @param list<string> $readers
     */
    private static function readsPastItsEnd(array $text, array $readers): bool
    {
        return \array_any($text, static fn (string $piece, int $at): bool => self::readsPast($piece, \implode('', \array_slice($text, $at + 1, length: 3)), $readers));
    }

    /**
     * Whether $piece, followed by $next, reads past where it stands, or calls what may.
     *
     * @param list<string> $readers
     */
    private static function readsPast(string $piece, string $next, array $readers): bool
    {
        $call = match ($piece) {
            '(' => '/^\?(?:[\d+&-]|P>)/', // `(?1)`, `(?+1)`, `(?-1)`, `(?&n)`, `(?P>n)`
            '\g' => '/^[<\']/', // `\g<n>`, `\g'n'`
            default => null,
        };

        return \in_array($piece, $readers, strict: true) || PcreReading::opensLookahead($piece, $next) || (null !== $call && 1 === \preg_match($call, $next));
    }

    /**
     * Whether a typed break in $body sits in a group with branches, which
     * branched gives a copy two lengths: `(?:x` break `|yz)` is
     * `(?:x(?:\r\n)|yz)`, three or two — and the lookbehind of more than
     * one length again. Not the `|` of `(?|`, which opens a group; nor
     * branches in an assertion, which is of no length.
     *
     * @param list<array{string, int}> $body
     */
    private static function breakInBranches(array $body): bool
    {
        $text = \array_column($body, column_key: 0);
        $open = [0]; // the body, then each group open in it: what it is and holds, in flags
        foreach ($body as $at => [$piece, $layout]) {
            $group = $open[\count($open) - 1] ?? 0;
            if (')' === $piece && (self::BRANCHES | self::HOLDS_BREAK) === $group) {
                return true;
            }
            $next = \implode('', \array_slice($text, $at + 1, length: 3));
            $open = match (true) {
                self::typedBreak($piece, $layout), \str_starts_with($piece, '\Q') && \str_contains($piece, "\n") => self::marked($open, self::HOLDS_BREAK),
                '|' === $piece && '(?' !== ($text[$at - 2] ?? '').($text[$at - 1] ?? '') => self::marked($open, self::BRANCHES),
                PcreReading::opens($piece) => [...$open, PcreReading::opensAssertion($piece, $next) || 0 !== ($group & self::ASSERTION) ? self::ASSERTION : 0], // in one, of no length too
                ')' === $piece => self::marked(\array_slice($open, offset: 0, length: -1), 0 !== ($group & self::ASSERTION) ? 0 : $group & self::HOLDS_BREAK),
                default => $open,
            };
        }

        return false;
    }

    /**
     * Whether $text, a lookbehind's body, holds a `(*THEN)` that no branches
     * hold — a group's of its own, or the lookbehind's: one moves on to the
     * next branch, and the lookbehind's other length is still tried; one
     * loose fails the lookbehind (fuzzed, PCRE2 10.49). A condition's `|` is
     * none (one branch is ever taken), nor the `|` of `(?|`, which opens a
     * group.
     *
     * @param list<string> $text
     */
    private static function looseThen(array $text): bool
    {
        $open = [0]; // the body, then each group open in it: what it is and holds, in flags
        foreach ($text as $at => $piece) {
            $afterOpener = '(?' === ($text[$at - 2] ?? '').($text[$at - 1] ?? ''); // `(?(`, `(?|`
            $open = match (true) {
                \str_starts_with($piece, '(*THEN') => self::marked($open, self::LOOSE_THEN),
                '|' === $piece && !$afterOpener => self::marked($open, self::BRANCHES),
                PcreReading::opens($piece) => [...($afterOpener ? self::marked($open, self::CONDITION) : $open), 0],
                ')' === $piece => self::closed($open), // the body's own, so a group's
                default => $open,
            };
        }

        return self::LOOSE_THEN === (($open[0] ?? 0) & (self::LOOSE_THEN | self::BRANCHES));
    }

    /**
     * $open with the innermost group marked $flag.
     *
     * @param list<int> $open
     *
     * @return list<int>
     */
    private static function marked(array $open, int $flag): array
    {
        $last = \count($open) - 1;

        return [...\array_slice($open, offset: 0, length: $last), ($open[$last] ?? 0) | $flag];
    }

    /**
     * $open with its innermost group closed: a (*THEN) it does not hold —
     * no `|` of its own, or a condition's — is the enclosing one's.
     *
     * @param list<int> $open
     *
     * @return list<int>
     */
    private static function closed(array $open): array
    {
        $group = $open[\count($open) - 1] ?? 0;
        $enclosing = \array_slice($open, offset: 0, length: -1);
        $holds = self::BRANCHES === ($group & (self::BRANCHES | self::CONDITION));

        return 0 !== ($group & self::LOOSE_THEN) && !$holds ? self::marked($enclosing, self::LOOSE_THEN) : $enclosing;
    }

    /**
     * $body with each typed break `\n` in a branch and `(?:\r\n)` in
     * another — in a lookahead, of no length, read as anywhere in each: a
     * copy that mixed them would find, on an LF line, what a `(?!\n…)`
     * refused. Null where it holds a capture, sets an option at its top,
     * has more than four breaks, or one in a nested lookbehind where not
     * $nestedCopied: its CRLF copy failing there, a `(*THEN)`, a negative or
     * a condition around it would take another way ({@see reacts()}) — or,
     * of two lengths, it would read `$` or `\b` past its end (fuzzed, 10.49).
     *
     * @param list<array{string, int}> $body
     */
    // @mago-expect lint:no-boolean-flag-parameter -- whether a nested lookbehind's break may be copied IS the one fact forms() hands in
    private static function branched(array $body, bool $nestedCopied): ?string
    {
        $variants = [''];
        $branches = 1;
        $frames = [[false, false]]; // per group open: in a lookahead, in a lookbehind — the innermost
        foreach ($body as $at => [$piece, $layout]) {
            [$ahead, $behind] = $frames[\count($frames) - 1] ?? [false, false];
            $ways = $ahead ? [self::spelled($piece, $layout)] : self::ways($piece, $layout, \intdiv(16, $branches));
            $branches *= \count($ways);
            if ($branches > 16 || ($behind && !$nestedCopied && 1 < \count($ways)) || self::uncopied($body, $at, \count($frames) - 1)) {
                return null;
            }
            $variants = self::crossed($variants, $ways);
            $frames = match (true) {
                \str_starts_with($piece, '(') && !\str_ends_with($piece, ')') => [...$frames, self::frame($body, $at, [$ahead, $behind])],
                ')' === $piece => \array_slice($frames, offset: 0, length: -1),
                default => $frames,
            };
        }

        return \implode('|', $variants);
    }

    /**
     * The frame of the group the piece at $at in $body opens, in $outer: in
     * a lookahead or in a lookbehind, the innermost assertion counting.
     *
     * @param list<array{string, int}> $body
     * @param array{bool, bool} $outer
     *
     * @return array{bool, bool}
     */
    private static function frame(array $body, int $at, array $outer): array
    {
        $piece = $body[$at][0];
        $next = ($body[$at + 1][0] ?? '').($body[$at + 2][0] ?? '').($body[$at + 3][0] ?? '');
        if (!PcreReading::opensAssertion($piece, $next)) {
            return $outer;
        }
        $ahead = PcreReading::opensLookahead($piece, $next);

        return [$ahead, !$ahead];
    }

    /**
     * The ways $piece is branched under $layout: a typed break as `\n` and
     * as `(?:\r\n)`, each in a quote too where $budget branches hold them
     * all, else every one of its breaks one way or the other — anything else
     * spelled.
     *
     * @return list<string>
     */
    private static function ways(string $piece, int $layout, int $budget): array
    {
        return match (true) {
            self::typedBreak($piece, $layout) => [$piece, '(?:\r\n)'],
            !\str_starts_with($piece, '\\Q') => [self::spelled($piece, $layout)],
            (2 ** \substr_count($piece, needle: "\n")) <= $budget => self::quoted($piece),
            default => [$piece, \str_replace("\n", replace: '\E(?:\r\n)\Q', subject: $piece)],
        };
    }

    /** Whether $piece, under $layout, is a typed break: as an atom, or escaped. */
    private static function typedBreak(string $piece, int $layout): bool
    {
        return "\\\n" === $piece || ("\n" === $piece && PcreReading::TEXT === $layout);
    }

    /**
     * The ways a quote is branched: each break in it as typed, or with the
     * quote closed around `(?:\r\n)`.
     *
     * @return list<string>
     */
    private static function quoted(string $quote): array
    {
        $parts = \explode("\n", $quote);
        $ways = [\array_shift($parts)];
        foreach ($parts as $part) {
            $ways = self::crossed($ways, ["\n".$part, '\E(?:\r\n)\Q'.$part]);
        }

        return $ways;
    }

    /**
     * Each of $heads followed by each of $tails.
     *
     * @param list<string> $heads
     * @param list<string> $tails
     *
     * @return list<string>
     */
    private static function crossed(array $heads, array $tails): array
    {
        $crossed = [];
        foreach ($heads as $head) {
            foreach ($tails as $tail) {
                $crossed[] = $head.$tail;
            }
        }

        return $crossed;
    }

    /**
     * Whether the piece at $at in $body, $depth groups deep, opens what a
     * copy would change: a capture ({@see PcreReading::opensCapture()}),
     * but not a condition's `(?(` — or, at the top, an option set for the
     * rest, `(?i)`, which the next branch would start under (not a callout,
     * `(?C)`). (A verb in it is read whole: only a leading one, such as
     * `(*LIMIT_MATCH=9)`, is not.)
     *
     * @param list<array{string, int}> $body
     */
    private static function uncopied(array $body, int $at, int $depth): bool
    {
        $next = ($body[$at + 1][0] ?? '').($body[$at + 2][0] ?? '').($body[$at + 3][0] ?? '');
        // `(?(1)`: a `(` two back opens a condition — or is a capture, uncopied already.
        $condition = '(' === ($body[$at - 2][0] ?? '');

        return (0 === $depth && 1 === \preg_match('/^\(\?(?!C)[\^a-zA-Z-]*\)/', $body[$at][0])) || (!$condition && PcreReading::opensCapture($body[$at][0], $next));
    }

    /** $piece as it is searched for under $layout: a typed break in it made the file's. */
    private static function spelled(string $piece, int $layout): string
    {
        return match (true) {
            self::typedBreak($piece, $layout) => '(?:\r?\n)',
            \str_starts_with($piece, '\\Q') => \str_replace("\n", replace: '\E(?:\r?\n)\Q', subject: $piece),
            !\str_starts_with($piece, '[') || !\str_contains($piece, "\n") => $piece,
            \str_starts_with($piece, '[^') => '(?:(?!\r)'.$piece.')',
            default => '(?:'.$piece.'|\r)',
        };
    }
}
