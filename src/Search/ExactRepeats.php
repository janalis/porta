<?php

declare(strict_types=1);

namespace Porta\Search;

/**
 * A regex whose character type is repeated at least twice (`\d{2}`,
 * `.{2,}`, `\p{L}{2,30}?`) is spelled with one copy of it first (`\d\d{1}`,
 * `..{1,}`, `\p{L}\p{L}{1,29}?`): PCRE2's JIT, 10.45 to 10.49, carries such
 * a repeat's count into the next branch when it scans for where a match may
 * start, and skips the match — `foo\d{2}|bar` misses `bar`, `€?é\d{2}`
 * misses `é12` (PCRE2Project/pcre2#1107, fixed by #1111 after 10.49; in
 * PHP and in pcre2grep, measured, none missed on 10.44). Led by one copy,
 * the scan reads the type once; the rest keeps the count's own suffix
 * (`{1}?` is lazy, as `{2}?` was), so the regex reads the same: 100,000
 * fuzzed regexes over every type and counts up to 40, under JIT and not,
 * on 10.49 and 10.42, missed nothing spelled so and read nothing
 * differently, at no cost measured. Not turned off with `(*NO_START_OPT)`:
 * that also drops what fails a line fast, and `.*\d` on a 20,000-character
 * line went from 0.1 ms to 350 ms.
 *
 * Read as PCRE reads it ({@see PcreReading}): a count in a quote, a bracket
 * expression or a comment is text; what reads as nothing between a type
 * and its count — a `(?#…)`, an empty `\Q\E`, a lone `\E`, `(?x)` layout —
 * is left out; a spaced count (`{ 1, 2 }`) is one only where this PHP reads
 * it so, as PCRE2 10.43 began to.
 */
final class ExactRepeats
{
    /** The character types without an argument; a property (`\p{L}`, `\pL`) is one too. */
    private const array TYPES = ['\d', '\D', '\w', '\W', '\s', '\S', '\h', '\H', '\v', '\V', '\R', '\N', '\X', '\C', '.'];

    public static function spelled(string $regex): string
    {
        $pieces = \iterator_to_array(PcreReading::pieces($regex), preserve_keys: false);
        $spelled = '';
        $past = 0; // the first piece not yet spelled: a count is spelled whole
        foreach ($pieces as $index => [$piece]) {
            $count = $index < $past ? null : self::count($pieces, $index);
            $spelled .= match (true) {
                $index < $past => '',
                null === $count => $piece,
                default => $count[0],
            };
            $past = null === $count ? $past : $count[1];
        }

        return $spelled;
    }

    /**
     * The type at $index in $pieces repeated as its count says, led by one
     * copy, and the index past the count's `}`; null for no type, or no
     * count to spell.
     *
     * @param list<array{string, int, bool, bool, bool}> $pieces
     *
     * @return array{string, int}|null
     */
    private static function count(array $pieces, int $index): ?array
    {
        $type = $pieces[$index][0];
        $open = $index + 1;
        while (self::nothing($pieces[$open] ?? null)) {
            ++$open;
        }
        $at = $open + 1;
        $inside = '';
        while (1 === \preg_match('/^(?:[\d,]|[ \t]+)$/', $pieces[$at][0] ?? '')) {
            $inside .= $pieces[$at][0];
            ++$at;
        }
        $m = [];
        \preg_match('/^[ \t]*(\d+)[ \t]*(?:(,)[ \t]*(\d*)[ \t]*)?$/', $inside, $m); // none read: no `{min`, refused below
        $min = (int) ($m[1] ?? 0);
        $max = match (true) {
            '' === ($m[2] ?? '') => '', // `{2}`
            '' === ($m[3] ?? '') => ',', // `{2,}`
            default => ','.((int) $m[3] - 1),
        };
        // This PHP's reading, the find bar's: one linked to PCRE2 10.42 reads a spaced count as text.
        $read = 1 !== \preg_match('/[ \t]/', $inside) || 1 === \preg_match('/^a{ 1 }$/', subject: 'a');
        $spelled =
            (\in_array($type, self::TYPES, strict: true) || 1 === \preg_match('/^\\\\[pP]/', $type))
            && '{' === ($pieces[$open][0] ?? '')
            && '}' === ($pieces[$at][0] ?? '')
            && $read
            && $min >= 2
            && ('' === ($m[3] ?? '') || (int) $m[3] >= $min);

        return $spelled ? [$type.$type.'{'.($min - 1).$max.'}', $at + 1] : null;
    }

    /**
     * Whether $piece reads as nothing: a comment, an empty quote, a lone
     * `\E`, or layout under `(?x)`.
     *
     * @param array{string, int, bool, bool, bool}|null $piece
     */
    private static function nothing(?array $piece): bool
    {
        return (
            null !== $piece
            && (\str_starts_with($piece[0], '(?#') || '\Q\E' === $piece[0] || '\E' === $piece[0] || (PcreReading::LAYOUT === $piece[1] && 1 === \preg_match('/^(?:\s+|#.*)$/s', $piece[0])))
        );
    }
}
