<?php

declare(strict_types=1);

namespace Porta\Search;

/**
 * Where PCRE2's auto-possessification reads a rewritten pattern wrong: it
 * makes an `x?` before a group repeated possessively, or held atomic,
 * possessive too, so `x?(?:y)?+xa` and `x?(?>(?:y)?)xa` miss `xa` (PCRE2
 * 10.49; PCRE2Project/pcre2#1100, open). {@see TypedLineBreaks} wraps a break
 * in a group holding a `\r` — `(?:\r?\n)`, a class's `(?:[\nz]|\r)` — so such
 * a group, however its quantifier is spelled (`{ ,1}`, a comment or `\Q\E`
 * before its `+`), or a `\r` in an atomic group, is what trips it. Only
 * there: `(*NO_AUTO_POSSESS)` costs time elsewhere (`\w+\s*(?:\w*\s*){5};`
 * on a 500-character line, 0.5 ms to 0.7 ms — measured A/B).
 */
final class AutoPossession
{
    /** After a group holding a CR closed: none, the group, a quantifier on it, its `{…}` open. */
    private const int NONE = 0;
    private const int GROUP = 1;
    private const int QUANTIFIED = 2;
    private const int COUNTING = 3;

    public static function trips(string $made): bool
    {
        $text = [];
        $layouts = [];
        foreach (PcreReading::pieces($made) as [$piece, $layout]) {
            $text[] = $piece;
            $layouts[] = $layout;
        }
        $frames = [[false, false]]; // the pattern, then each group open: [atomic, holds a CR]
        $after = self::NONE;
        $found = false;
        foreach ($text as $at => $piece) {
            $next = \implode('', \array_slice($text, $at + 1, length: 3));
            $found = ('+' === $piece && self::QUANTIFIED === $after) || ('\r' === $piece && \in_array(true, \array_column($frames, 0), strict: true));
            if ($found) {
                break;
            }
            [$frames, $after] = match (true) {
                self::ignored($piece, $layouts[$at] ?? PcreReading::TEXT) => [$frames, $after],
                PcreReading::opens($piece) => [[...$frames, [CopyHazards::opensAtomic($piece, $next), false]], self::NONE],
                ')' === $piece => self::closed($frames),
                '\r' === $piece => [self::holding($frames), self::NONE],
                default => [$frames, self::quantifying($after, $piece)],
            };
        }

        return $found;
    }

    /** Whether $piece, under $layout, is no atom: a comment, an empty quote's ends, `(?x)` layout. */
    private static function ignored(string $piece, int $layout): bool
    {
        return \str_starts_with($piece, '(?#') || \in_array($piece, ['\Q\E', '\E'], strict: true) || (PcreReading::LAYOUT === $layout && ('' === \trim($piece) || \str_starts_with($piece, '#')));
    }

    /**
     * $frames with the innermost closed, its CR told its enclosing one; and
     * whether it held one.
     *
     * @param list<array{bool, bool}> $frames
     *
     * @return array{list<array{bool, bool}>, int}
     */
    private static function closed(array $frames): array
    {
        $held = $frames[\count($frames) - 1][1] ?? false;
        $enclosing = \array_slice($frames, offset: 0, length: -1);

        return [$held ? self::holding($enclosing) : $enclosing, $held ? self::GROUP : self::NONE];
    }

    /**
     * $frames, never empty, with the innermost holding a CR.
     *
     * @param list<array{bool, bool}> $frames
     *
     * @return list<array{bool, bool}>
     */
    private static function holding(array $frames): array
    {
        $frames[\count($frames) - 1][1] = true;

        return $frames;
    }

    /** Where $piece leaves a group holding a CR, $after: quantified, its count open, or none. */
    private static function quantifying(int $after, string $piece): int
    {
        $ends = (self::GROUP === $after && '?' === $piece) || (self::COUNTING === $after && '}' === $piece); // a `*+` trips nothing (probed)
        $counts = (self::GROUP === $after && '{' === $piece) || (self::COUNTING === $after && 1 === \preg_match('/^[\d,\s]$/', $piece));

        return match (true) {
            $ends => self::QUANTIFIED,
            $counts => self::COUNTING,
            default => self::NONE,
        };
    }
}
