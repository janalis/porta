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
 * it so, as PCRE2 10.43 began to. Layout past ASCII (U+2028) is read as a
 * UTF-8 query reads it, also where a line that is not UTF-8 runs it byte by
 * byte ({@see SearchPattern::fit()}): as grep, in C.UTF-8, reads the query.
 */
final class ExactRepeats
{
    /** The character types without an argument; a property (`\p{L}`, `\pL`) is one too. */
    private const array TYPES = ['\d', '\D', '\w', '\W', '\s', '\S', '\h', '\H', '\v', '\V', '\R', '\N', '\X', '\C', '.'];

    /** The largest count PCRE takes: one past it is refused, and stays so. */
    private const int LARGEST = 65_535;

    public static function spelled(string $regex): string
    {
        $pieces = \iterator_to_array(PcreReading::pieces($regex), preserve_keys: false);
        $utf = \mb_check_encoding($regex, encoding: 'UTF-8');
        $spelled = '';
        $past = 0; // the first piece not yet spelled: a count is spelled whole
        foreach ($pieces as $index => [$piece]) {
            $count = $index < $past ? null : self::count($pieces, $index, $utf);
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
    private static function count(array $pieces, int $index, bool $utf): ?array
    {
        $type = $pieces[$index][0];
        $typed = \in_array($type, self::TYPES, strict: true) || 1 === \preg_match('/^\\\\[pP]/', $type);
        $open = $index + 1;
        while ($typed && 0 < ($width = self::nothing($pieces, $open, $utf))) { // only after a type: a run of layout is walked once
            $open += $width;
        }
        $at = $open + 1;
        $inside = '';
        while ($typed && 1 === \preg_match('/^(?:[\d,]|[ \t]+)$/', $pieces[$at][0] ?? '')) {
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
            $typed
            && '{' === ($pieces[$open][0] ?? '')
            && '}' === ($pieces[$at][0] ?? '')
            && $read
            && $min >= 2
            && $min <= self::LARGEST
            && ('' === ($m[3] ?? '') || ((int) $m[3] >= $min && (int) $m[3] <= self::LARGEST));

        return $spelled ? [$type.$type.'{'.($min - 1).$max.'}', $at + 1] : null;
    }

    /**
     * How many pieces from $at read as nothing ({@see PcreReading::noAtom()}):
     * a comment, an empty quote, a lone `\E`, or `(?x)` layout — under $utf
     * a character whole (U+2028 is three pieces); 0 for none.
     *
     * @param list<array{string, int, bool, bool, bool}> $pieces
     */
    private static function nothing(array $pieces, int $at, bool $utf): int
    {
        $text = $pieces[$at][0] ?? '';
        $width = 1;
        while ($utf && 1 === \preg_match('/^[\x80-\xBF]$/', $pieces[$at + $width][0] ?? '')) {
            $text .= $pieces[$at + $width][0];
            ++$width;
        }

        return '' !== $text && PcreReading::noAtom($text, $pieces[$at][1]) ? $width : 0;
    }
}
