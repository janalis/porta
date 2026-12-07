<?php

declare(strict_types=1);

namespace Porta\Search;

/** A Preserve Case replace: the replacement recast to the case pattern of what it replaces. */
final class CasePattern
{
    /**
     * Recast $replacement to match $match's case pattern: all-lowercase → lower,
     * ALL-UPPERCASE → upper, Titlecase → Title, anything else → verbatim.
     */
    public static function applied(string $match, string $replacement): string
    {
        if ('' === $replacement) {
            return $replacement;
        }
        $lower = \mb_strtolower($match);
        $upper = \mb_strtoupper($match);

        return match (true) {
            $match === $upper && $match !== $lower => \mb_strtoupper($replacement), // ALL CAPS (and has letters)
            $lower === $upper => $replacement, // no case to map (no letters)
            $match === $lower => \mb_strtolower($replacement), // all lowercase
            $match === self::titleCase($match) => self::titleCase($replacement), // Titlecase
            default => $replacement, // mixed / unknown → leave the replacement as typed
        };
    }

    private static function titleCase(string $text): string
    {
        return \mb_strtoupper(\mb_substr($text, start: 0, length: 1)).\mb_strtolower(\mb_substr($text, start: 1));
    }
}
