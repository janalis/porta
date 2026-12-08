<?php

declare(strict_types=1);

namespace Porta\Search;

/** What grep's exit says of the lines it printed: all there are, or not. */
final class GrepExit
{
    /**
     * Whether grep stopped before it read every file, so its lines are not
     * all there are: it printed nothing on its own failure; it died ({@see
     * died()}); or it never got to say — killed (-1), or an ssh that dropped
     * (255). An unreadable file is said and passed, exit 2 as well: not short.
     */
    public static function stoppedShort(int $code, string $out, string $errors): bool
    {
        return $code < 0 || $code > 2 || (2 === $code && ('' === $out || self::died($errors)));
    }

    /**
     * Whether grep's $errors say it died mid-walk: at a PCRE limit — GNU grep
     * 3.11 printed the files before the line, said `exceeded PCRE's
     * backtracking limit` and read no file after it, exit 2 (measured) — or
     * out of memory (GNU's `memory exhausted`, BSD's `malloc: Cannot
     * allocate memory`). Each message is read past its path (`grep: path: …`): a
     * path may name PCRE too. Read on a local grep only, run in C.UTF-8.
     */
    public static function died(string $errors): bool
    {
        foreach (\explode("\n", $errors) as $said) {
            $message = \substr($said, (int) \strrpos($said, needle: ': '));
            if (\str_contains($message, needle: 'PCRE') || \str_contains($message, needle: 'memory exhausted') || \str_contains($message, needle: 'Cannot allocate memory')) {
                return true;
            }
        }

        return false;
    }
}
