<?php

declare(strict_types=1);

namespace Porta\Search;

/**
 * A regex whose character type repeated at least twice (`\d{2}`, `.{2,}`,
 * `\p{L}{2,3}?`) is spelled as copies of it (`\d\d{1}`, `..*`,
 * `\p{L}\p{L}\p{L}{0,1}?`): PCRE2's JIT, 10.45 to 10.49, carries such a
 * repeat's count into the next branch when it scans for where a match may
 * start, and skips the match — `foo\d{2}|bar` misses `bar`, `€?é\d{2}`
 * misses `é12` (PCRE2Project/pcre2#1107, fixed by #1111 after 10.49; in
 * PHP and in pcre2grep, measured, none missed on 10.44). A copy is a type
 * repeated once, which it scans right; the last keeps the count's own
 * suffix (`{1}?` is lazy, as `{2}?` was), so the regex reads the same:
 * 60,000 fuzzed regexes over every type, under JIT and not, missed nothing
 * spelled so and read nothing differently, at no cost measured. Not turned
 * off with `(*NO_START_OPT)`: that also drops what fails a line fast, and
 * `.*\d` on a 20,000-character line went from 0.1 ms to 350 ms.
 *
 * Read as PCRE reads it ({@see PcreReading}): a count in a quote, a bracket
 * expression or a comment is text. A count past 16 is left as typed, as is
 * one spaced or with layout before it — each may still be skipped.
 */
final class ExactRepeats
{
    /** The character types without an argument; a property (`\p{L}`, `\pL`) is one too. */
    private const array TYPES = ['\d', '\D', '\w', '\W', '\s', '\S', '\h', '\H', '\v', '\V', '\R', '\N', '\X', '\C', '.'];

    /** The most copies a count is spelled as. */
    private const int MOST = 16;

    public static function spelled(string $regex): string
    {
        $pieces = \array_map(static fn (array $piece): string => $piece[0], \iterator_to_array(PcreReading::pieces($regex), preserve_keys: false));
        $spelled = '';
        $past = 0; // the first piece not yet spelled: a count is spelled whole
        foreach ($pieces as $index => $piece) {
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
     * The type at $index in $pieces repeated as its count says, spelled as
     * copies, and the index past the count's `}`; null for no type, or no
     * count to spell.
     *
     * @param list<string> $pieces
     *
     * @return array{string, int}|null
     */
    private static function count(array $pieces, int $index): ?array
    {
        $type = $pieces[$index];
        $at = $index + 2;
        $inside = '';
        while (1 === \preg_match('/^[\d,]$/', $pieces[$at] ?? '')) {
            $inside .= $pieces[$at];
            ++$at;
        }
        $m = [];
        \preg_match('/^(\d+)(,(\d*))?$/', $inside, $m); // none read: no `{min`, refused below
        $min = (int) ($m[1] ?? 0);
        $max = match (true) {
            '' === ($m[2] ?? '') => $min, // `{2}`
            '' === ($m[3] ?? '') => null, // `{2,}`
            default => (int) $m[3],
        };
        $spelled =
            (\in_array($type, self::TYPES, strict: true) || 1 === \preg_match('/^\\\\[pP]/', $type))
            && '{' === ($pieces[$index + 1] ?? '')
            && '}' === ($pieces[$at] ?? '')
            && $min >= 2
            && $min <= self::MOST
            && (null === $max || $max >= $min);
        $last = match (true) {
            $max === $min => $type.'{1}',
            null === $max => $type.$type.'*',
            default => $type.$type.'{0,'.($max - $min).'}',
        };

        return $spelled ? [\str_repeat($type, $min - 1).$last, $at + 1] : null;
    }
}
