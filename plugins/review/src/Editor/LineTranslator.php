<?php

declare(strict_types=1);

namespace Porta\ReviewPlugin\Editor;

/**
 * Where a LOCAL thread's line is in the working copy now: it was written
 * against the working copy itself and carries the text its line had, so the
 * answer is a search for that text nearest the line it was on. A forge
 * thread names a line of the reviewed commit instead, which a diff answers
 * ({@see \Porta\DiffPlugin\DiffDocument::lineNow()}).
 */
final class LineTranslator
{
    /** How far from the recorded line a local thread's text is looked for. */
    private const int SEARCH_RADIUS = 200;

    /**
     * The 1-based line of $lines holding $text, nearest $line — the line itself
     * first, then outward, the earlier of two equally near. Null when the text
     * is nowhere within reach, which reads as outdated. Compared trimmed, so a
     * re-indent does not lose the thread.
     *
     * @param list<string> $lines the file, one entry per line
     */
    public static function byText(array $lines, int $line, string $text): ?int
    {
        $wanted = \trim($text);
        $count = \count($lines);
        for ($distance = 0; $distance <= self::SEARCH_RADIUS; ++$distance) {
            foreach ([$line - $distance, $line + $distance] as $candidate) {
                if ($candidate >= 1 && $candidate <= $count && \trim($lines[$candidate - 1]) === $wanted) {
                    return $candidate;
                }
            }
            if (($line - $distance) < 1 && ($line + $distance) > $count) {
                break;
            }
        }

        return null;
    }
}
