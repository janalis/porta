<?php

declare(strict_types=1);

namespace Porta\Search;

/**
 * A regex read as PCRE2 defines it where its auto-possessification would read
 * it wrong: that makes an `x?` before a group repeated possessively, or
 * repeated in an atomic group, possessive too, so `x?(?:y)?+xa` and
 * `x?(?>(?:y)?)xa` miss `xa` (PCRE2 10.49; PCRE2Project/pcre2#1100, open).
 * Any group so repeated counts — however its quantifier is spelled (`{ ,1}`,
 * a comment or `\Q\E` before its `+`), as typed or made around a break by
 * {@see TypedLineBreaks}, which turns `x?(?:\n*)?+xa`, read right, into one
 * read wrong — so the find bar and Find in Files read a query alike. Only
 * there: `(*NO_AUTO_POSSESS)` costs time (`\w+\s*(?:\w*\s*){5};` on a
 * 500-character line, 0.5 ms to 0.7 ms — measured A/B).
 */
final class AutoPossession
{
    /** After a group closed: none, the group, `?` or `{…}` on it, `*` on it, its `{…}` open. */
    private const int NONE = 0;
    private const int GROUP = 1;
    private const int QUANTIFIED = 2;
    private const int STARRED = 3;
    private const int COUNTING = 4;

    /** $pattern, under `(*NO_AUTO_POSSESS)` where it trips — not added twice: one among the leading verbs is kept. */
    public static function escaped(string $pattern): string
    {
        $asked = 1 === \preg_match('/^.(?:\(\*[A-Z_]+(?:=\d+)?\))*\(\*NO_AUTO_POSSESS\)/', $pattern);

        return !$asked && self::trips($pattern) ? $pattern[0].'(*NO_AUTO_POSSESS)'.\substr($pattern, offset: 1) : $pattern;
    }

    private static function trips(string $pattern): bool
    {
        $pieces = [];
        foreach (PcreReading::pieces($pattern) as [$piece, $layout]) {
            $pieces[] = [$piece, $layout];
        }
        $text = \array_column(PcreReading::atoms($pieces, utf: \str_ends_with($pattern, 'u')), column_key: 0);
        $atomic = [false]; // the pattern, then each group open: whether in an atomic group
        $after = self::NONE;
        $found = false;
        foreach ($text as $at => $piece) {
            $held = $atomic[\count($atomic) - 1] ?? false;
            // A `*+` trips nothing (probed).
            $found = ('+' === $piece && self::QUANTIFIED === $after) || ($held && \in_array($after, [self::QUANTIFIED, self::STARRED], strict: true));
            if ($found) {
                break;
            }
            $next = \implode('', \array_slice($text, $at + 1, length: 3));
            [$atomic, $after] = match (true) {
                PcreReading::opens($piece) => [[...$atomic, $held || self::opensAtomic($piece, $next)], self::NONE],
                ')' === $piece => [\array_slice($atomic, offset: 0, length: -1), self::GROUP],
                default => [$atomic, self::quantifying($after, $piece)],
            };
        }

        return $found;
    }

    /** Whether $piece, followed by $next, opens an atomic group that trips it: not a script run's (`(*asr:` — probed). */
    private static function opensAtomic(string $piece, string $next): bool
    {
        return CopyHazards::opensAtomic($piece, $next) && !\in_array($piece, ['(*asr:', '(*atomic_script_run:'], strict: true);
    }

    /** Where $piece leaves a group closed, $after: quantified, starred, its count open, or none. */
    private static function quantifying(int $after, string $piece): int
    {
        $group = self::GROUP === $after;
        $counting = self::COUNTING === $after;

        return match (true) {
            ($group && '?' === $piece) || ($counting && '}' === $piece) => self::QUANTIFIED,
            $group && '*' === $piece => self::STARRED, // a `+` on it trips nothing (probed)
            ($group && '{' === $piece) || ($counting && 1 === \preg_match('/^[\d,\s]$/', $piece)) => self::COUNTING,
            default => self::NONE,
        };
    }
}
