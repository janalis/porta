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
 * Behind `(*NO_AUTO_POSSESS)` too where the find bar reads it so ({@see
 * SearchPattern::noAutoPossess()}): a grep that does not take it is not
 * handed such a regex. Its types repeated spelled as copies, as the find
 * bar's are ({@see ExactRepeats}): a grep on PCRE2 10.45–10.49 skips the
 * same matches.
 *
 * Read as this PHP reads it where an older PCRE2 reads it otherwise, and
 * says nothing (grep 3.11 on 10.42, Ubuntu 24.04, measured): a count
 * 10.43 took, `{,2}` or `{ 1, 2 }`, is spelled `{0,2}`, `{1,2}`; run
 * caseless, `\p{Lu}`, `\p{Ll}` and `\p{Lt}` — any cased letter since
 * 10.45 — are `\p{L&}` (where this PHP reads the one case, a regex a
 * grep reading any may miss lines with goes to the built-in engine:
 * {@see mayMiss()}). What 10.42 refuses outright (a lookbehind of two
 * lengths, `\x{ 41 }`) makes grep fail: the built-in engine reads it.
 *
 * A CRLF line's CR is its ending, which the panel leaves out of the line it
 * matches: grep reads `$` as end-only, so `$`, `\z` and `\Z` are handed as
 * `(?=\r?\z)` — whatever newline verb the query names, zero-width (a
 * lookbehind keeps its one length on PCRE2 10.42), and with `.` left alone:
 * `(*ANYCRLF)` would stop it at a CR mid-line (measured, GNU grep 3.11,
 * PCRE2 10.42, 2026-12-04). An atom that can take a CR still sees the last
 * one, so grep misses `foo\r` for `foo(?!.)` or `foo(?!\s)`, where the
 * panel would list `foo`. Not handed as `(?:(?!\r\z).)`: wrapped, a leading
 * `.*` is no longer anchored, and a failing `.*\d` on a 20,000-character
 * line went from 0.2 ms to 1.2 s (measured). In a lookahead it is: an atom
 * that can take a CR — `.`, a bracket expression, `\s`, `\W`, `\r`… — is
 * handed as `(?:(?!\r\z)…)`, one character still, any CR but that last
 * one, so `foo(?!.)` and `foo(?!\s)` find `foo\r`, at no cost measured
 * with JIT (an assertion runs at its offset anyway; without JIT, about
 * 2.5× on a lookahead scanning a long line). An atomic group or a
 * possessive quantifier that takes the CR still sees it — as does a group
 * defined outside the lookahead and called in it (`(?&name)`, `(?1)`), or a
 * backreference, in any spelling, to a CR captured (`\1`, `\k<n>`): either
 * may match nothing, which a wrap would refuse at the line's end. A number
 * is read as PCRE reads it: `\15` is octal for a CR where fewer than 15
 * groups open before it (later ones do not count — probed, PCRE2 10.42 in
 * GNU grep 3.11 and 10.49), and wrapped; the groups are counted as
 * captures by their opener ({@see PcreReading::opensCapture()}), so a
 * count too high leaves it as typed, never wraps a backreference.
 */
final class GrepPcre
{
    /** What grep is asked whether it takes -P with. */
    public const string ASKED = '(*UCP)x';

    /**
     * What grep is asked whether it takes `(*NO_AUTO_POSSESS)` with — only
     * for a regex that wants it, which a grep refusing it (a PCRE before
     * 8.34) is never handed: it may read it wrong, and the verb would not
     * say otherwise.
     */
    public const string POSSESS_ASKED = SearchPattern::NO_AUTO_POSSESS.'x';

    /** How an escape that is one character given by an argument begins: a property or a code. */
    private const array ONE_BY_ARGUMENT = ['\p', '\P', '\x', '\o', '\0', '\N'];

    /** An escape in brackets, read whole: a quote, a control character, a property, any other. */
    private const string BRACKET_ESCAPE = '/\\\\Q.*?(?:\\\\E|\z)|\\\\c.|\\\\[pP]\{[^}]*\}|\\\\./s';

    /** The atoms without an argument that can take a CR. */
    private const array TAKE_A_CR = ['.', '\s', '\W', '\v', '\R', '\H', '\X', '\C', '\D', '\r', '\cM', '\cm'];

    /**
     * How grep is asked how it reads a caseless `\p{Lu}` (its argv past its
     * name): its own command line, an argument a line (`--null-data`, whole
     * lines by `-x` — grep 3.7 wraps the pattern for it, so no `(*UCP)`:
     * `\p` needs none) —
     * `skip` is one only where it reads any cased letter. 1 is the one case,
     * as this PHP reads it; 0 any, and 2 — no `/proc`, as on macOS, or no
     * `--null-data`, as ugrep 5.0 — refused, both (GNU grep 3.11 on PCRE2
     * 10.42, and grep 3.7 on PCRE 8.39: 1; `\p{L&}` asked, 0 — and 3.7 asked
     * with `(*UCP)`, 2. Caseless `\p{Lu}` without UCP: 10.44 no `skip`,
     * 10.49 `skip`).
     */
    public const array ONE_CASE_ASKED = ['-qixP', '--null-data', '-d', 'skip', '\p{Lu}+', '/proc/self/cmdline'];

    /**
     * What grep is asked, after -P, before it is handed $regex as PCRE — by
     * question, its argv past grep's name: whether it takes
     * `(*NO_AUTO_POSSESS)`, where $regex wants it; how it reads a caseless
     * cased letter, where a grep reading any may miss lines with it ({@see
     * mayMiss()}). One not taken — refused, unanswered — and the built-in
     * engine reads $regex. Each with the exit codes that refuse it.
     *
     * @return array<string, array{list<string>, list<int>}>
     */
    public static function questions(string $regex, bool $caseless): array
    {
        $possess = '' !== SearchPattern::noAutoPossess($regex, \mb_check_encoding($regex, encoding: 'UTF-8'));
        $oneCase = self::readsOneCase() && self::mayMiss($regex, $caseless);

        $asked = $possess ? ['possess' => [['-qP', self::POSSESS_ASKED, '/dev/null'], [2]]] : [];

        return $asked + ($oneCase ? ['onecase' => [self::ONE_CASE_ASKED, [0, 2]]] : []);
    }

    /**
     * Whether this PHP reads a caseless `\p{Lu}`, `\p{Ll}` or `\p{Lt}` as the
     * one case (PCRE2 10.44 or before: the desktop app's), where a grep on
     * 10.45+ reads any cased letter: {@see mayMiss()}.
     */
    private static function readsOneCase(): bool
    {
        return !self::anyCased();
    }

    /**
     * Whether a grep reading $regex's caseless cased letters as any may miss
     * a line it finds read as the one case — where wider takes a line away:
     * negated (`\P{Lu}` missed `a`), in brackets that may be (a `^` in them),
     * or in a regex that prunes its ways (a lookaround, an atomic group or a
     * possessive quantifier — `\p{Lu}*+a` missed `Ba` — a verb, a
     * condition; a limit, which a wider reading may reach first). Elsewhere
     * it lists more lines, which the find bar's reading filters ({@see
     * ProjectSearch}). Grep is asked how it reads one
     * ({@see ONE_CASE_ASKED}); reading any, or not saying, the built-in engine
     * reads such a regex as typed: held to the one case for grep it is no
     * longer one character class — `(?-i:\P{Lu})*\d` failing on 20,000
     * characters took 420 ms, `\P{Lu}*\d` 0.05 ms (10.49, JIT; a bracket
     * expression split the same way, 490 ms, or JIT's stack ran out).
     */
    public static function mayMiss(string $regex, bool $caseless): bool
    {
        $cased = false;
        $narrowed = false;
        $pruned = '' !== SearchPattern::noAutoPossess($regex, \mb_check_encoding($regex, encoding: 'UTF-8'));
        $at = 0;
        $options = \strlen(PcreReading::leadingOptions($regex)); // `(*UCP)`, `(*CRLF)`…: no way pruned, but a limit
        foreach (PcreReading::pieces($regex, $caseless) as [$piece, , $behind, $ahead, $folds]) {
            $condition = '(?(' === \substr($regex, $at, length: 3);
            $verb = \str_starts_with($piece, '(*') && ($at >= $options || \str_starts_with($piece, '(*LIMIT_'));
            $at += \strlen($piece);
            $escapes = [];
            $brackets = \str_starts_with($piece, '[');
            \preg_match_all(self::BRACKET_ESCAPE, $brackets ? $piece : '', $escapes);
            $letters = $folds ? \array_filter(\array_map(self::cased(...), [$piece, ...$escapes[0]])) : [];
            $negated = \array_filter($letters, static fn (array $letter): bool => 'P' === $letter[0] || '^' === $letter[1]);
            $cased = $cased || [] !== $letters;
            $narrowed = $narrowed || [] !== $negated || ([] !== $letters && $brackets && \str_contains($piece, needle: '^'));
            $pruned = $pruned || $behind || $ahead || $verb || $condition;
        }

        return $cased && ($narrowed || $pruned);
    }

    public static function of(string $regex, bool $caseless): string
    {
        $regex = ExactRepeats::spelled($regex); // as the find bar runs it
        $handed = '(*UCP)'.SearchPattern::noAutoPossess($regex, \mb_check_encoding($regex, encoding: 'UTF-8'));
        $at = 0;
        $groups = 0; // the captures opened so far, or more: a number past them is octal
        $pieces = \iterator_to_array(PcreReading::pieces($regex, $caseless), preserve_keys: false);
        $past = 0; // the first piece not yet handed: a count is handed whole
        foreach ($pieces as $index => [$piece, $layout, , $ahead, $folds]) {
            $at += \strlen($piece);
            $count = $index < $past ? null : self::count($pieces, $index);
            if ($index < $past || null !== $count) {
                [$handed, $past] = null === $count ? [$handed, $past] : [$handed.$count[0], $count[1]];
                continue;
            }
            $groups += (int) PcreReading::opensCapture($piece, \substr($regex, $at, length: 3));
            $atom = match (true) {
                '$' === $piece, '\z' === $piece, '\Z' === $piece => '(?=\r?\z)',
                \str_starts_with($piece, '[') => self::inBrackets($piece, $folds),
                default => self::letters(self::digits($piece), $folds),
            };
            $handed .= match (true) {
                !$ahead => $atom,
                \str_starts_with($piece, '\Q') => \str_replace("\r", replace: '\E(?:(?!\r\z)\r)\Q', subject: $atom),
                self::takesACr($piece, $layout) => '(?:(?!\r\z)'.$atom.')',
                default => self::octal($piece, $groups) ?? $atom,
            };
        }

        return $handed;
    }

    /**
     * The count a `{` at $index in $pieces opens, spelled as every PCRE reads
     * it, and the index past its `}`; null for none. PCRE2 10.43 took `{,2}`
     * and spaces or tabs in a count (`{ 1, 2 }`) — 10.42, Ubuntu 24.04's
     * grep, reads either as text: found nothing, said nothing (measured).
     * Only where this PHP reads them as a count, as the find bar does.
     *
     * @param list<array{string, int, bool, bool, bool}> $pieces
     *
     * @return array{string, int}|null
     */
    private static function count(array $pieces, int $index): ?array
    {
        $opens = '{' === $pieces[$index][0];
        $inside = '';
        $at = $index + 1;
        while ($opens && 1 === \preg_match('/^[\d, \t]$/', $pieces[$at][0] ?? '')) {
            $inside .= $pieces[$at][0];
            ++$at;
        }
        $m = [];
        $read = 1 === \preg_match('/^[ \t]*(?:(\d+)[ \t]*(,[ \t]*(\d*))?|,[ \t]*(\d+))[ \t]*$/', $inside, $m);
        // This PHP's reading, the find bar's: one linked to PCRE2 10.42 reads them as text, as that grep does.
        $counts = $read && '}' === ($pieces[$at][0] ?? '') && 1 === \preg_match('/^a{,1}$/', subject: '');
        $min = '' === ($m[1] ?? '') ? '0' : $m[1];
        $max = match (true) {
            '' === ($m[1] ?? '') => ','.($m[4] ?? ''), // `{,2}`
            '' !== ($m[2] ?? '') => ','.($m[3] ?? ''),
            default => '',
        };

        return $counts ? ['{'.$min.$max.'}', $at + 1] : null;
    }

    /**
     * A number past $groups captures, which PCRE reads as an octal code
     * (`\15`, a CR), kept off the last CR as any one character is — its
     * digits past the code's three, or past an `8` or `9`, after it, as text;
     * null for a backreference.
     */
    private static function octal(string $piece, int $groups): ?string
    {
        $m = [];
        if (1 !== \preg_match('/^(\\\\[1-7][0-7]{1,2})(\d*)$/', $piece, $m) || (int) \substr($piece, offset: 1) <= $groups) {
            return null;
        }

        return '(?:(?!\r\z)'.$m[1].')'.$m[2];
    }

    /**
     * Whether $piece under $layout is one character that can be a CR: an
     * escape with an argument stands for one (`\x0d`, `\p{Cc}`; wrapped, one
     * that is no CR is as it was), a backreference or a call for any number;
     * a CR typed outside `(?x)` is one, inside it is layout; escaped, it is
     * one under either. (In a quote, each CR is closed out of it.)
     */
    private static function takesACr(string $piece, int $layout): bool
    {
        return (
            \str_starts_with($piece, '[')
            || \in_array($piece, self::TAKE_A_CR, strict: true)
            || \in_array(\substr($piece, offset: 0, length: 2), self::ONE_BY_ARGUMENT, strict: true)
            || ("\r" === $piece && PcreReading::TEXT === $layout)
            || "\\\r" === $piece
        );
    }

    /** A bracket expression's `\d`, `\D` and cased letters rewritten, its quotes read whole (a POSIX class holds no `\`). */
    private static function inBrackets(string $brackets, bool $caseless): string
    {
        return (string) \preg_replace_callback(
            self::BRACKET_ESCAPE,
            static fn (array $m): string => self::letters(self::digits($m[0]), $caseless),
            $brackets,
        );
    }

    /**
     * $piece, a `\p{Lu}`, `\p{Ll}` or `\p{Lt}` however spelled (`\p{l_u}`,
     * `\p{^Lt}`, `\P{ ^Lu}`), as $caseless reads it: since PCRE2 10.45
     * caseless reads each as any cased letter, `\p{L&}` — 10.42, Ubuntu
     * 24.04's grep, as the one it names (measured: 1,831 code points, not
     * 4,200). Only where this PHP reads it so: one linked to 10.42 reads a
     * caseless `\P{Lu}` as no upper case, and `\P{L&}` would drop its `a`.
     */
    private static function letters(string $piece, bool $caseless): string
    {
        $cased = self::cased($piece);
        $anyCased = $caseless && self::anyCased();

        return null !== $cased && $anyCased ? '\\'.$cased[0].'{'.$cased[1].'L&}' : $piece;
    }

    /**
     * $piece's sign and caret where it is a `\p{Lu}`, `\p{Ll}` or `\p{Lt}`,
     * however spelled; null for anything else.
     *
     * @return array{string, string}|null
     */
    private static function cased(string $piece): ?array
    {
        $m = [];
        $property = 1 === \preg_match('/^\\\\([pP])\{[\s_-]*(\^?)([^}]*)\}$/', $piece, $m);
        $cased = $property && \in_array(\strtolower((string) \preg_replace('/[\s_-]/', replacement: '', subject: $m[3])), ['lu', 'll', 'lt'], strict: true);

        return $cased ? [$m[1], $m[2]] : null;
    }

    /** Whether this PHP, the find bar, reads a caseless cased letter as any cased letter, as PCRE2 10.45+ does. */
    private static function anyCased(): bool
    {
        return 1 === \preg_match('/^\p{Lu}$/iu', subject: 'a');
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
