<?php

declare(strict_types=1);

namespace Porta\Search;

/** What a local grep's exit says of the lines it printed: all there are, or not. */
final class GrepExit
{
    /**
     * How grep says it passed a file and read on (`grep: path: …`, run in
     * C.UTF-8): GNU grep 3.11 listed the files after an unreadable one, and
     * after a symlink looping back on the command line; it passes its own
     * output file; BSD grep a socket (measured). Any other message is read
     * as grep stopping short: the built-in engine then reads every line.
     */
    private const array PASSED = [
        'Permission denied',
        'input file is also the output',
        'warning: recursive directory loop',
        'Operation not supported on socket',
    ];

    /**
     * How GNU grep warns of the pattern it was handed, then reads on: after
     * its own name (`grep: warning: stray \ before -`) — a path may be
     * `warning`, its message no such warning.
     */
    private const string WARNED = '/^[^:]*: warning: (?:stray \\\\ before|. at start of expression|\{\.\.\.\} at start of expression|GREP_COLOR)/';

    /**
     * Whether the built-in engine reads the search after grep ended so: here,
     * where grep stopped short ({@see stoppedShort()}); on a server, where
     * it printed nothing and failed or was killed — what a server's grep
     * printed is all there is to read, the copy here holding only what was
     * opened, and its stderr is not read.
     */
    // @mago-expect lint:no-boolean-flag-parameter -- where grep ran is the one fact the call carries
    public static function handsBack(bool $local, int $code, string $out, string $errors): bool
    {
        return $local ? self::stoppedShort($code, $out, $errors) : '' === $out && ($code >= 2 || $code < 0);
    }

    /** Whether grep died after it printed lines: past them, it read no further. */
    public static function diedMidWalk(string $out, string $errors): bool
    {
        return '' !== $out && self::died($errors);
    }

    /**
     * Whether grep stopped before it read every file, so its lines are not
     * all there are: it printed nothing on its own failure; it said more
     * than that it passed a file ({@see died()}); or it never got to say —
     * killed (-1), or exit past 2.
     */
    public static function stoppedShort(int $code, string $out, string $errors): bool
    {
        return $code < 0 || $code > 2 || (2 === $code && ('' === $out || self::died($errors)));
    }

    /**
     * Whether grep's $errors say more than that it passed a file ({@see
     * PASSED}), or warned of its pattern ({@see WARNED}): anything else may be grep dying mid-walk — GNU
     * grep 3.11 at a PCRE limit printed the files before the line, said
     * `exceeded PCRE's backtracking limit` and read no file after it, exit
     * 2 (measured); `internal PCRE error: -27`, `memory exhausted`, `stack
     * overflow` end it too. A message not known as passed is read as one.
     */
    public static function died(string $errors): bool
    {
        foreach (\explode("\n", $errors) as $line) {
            $said = \rtrim($line, characters: "\r");
            $warned = 1 === \preg_match(self::WARNED, $said);
            $passed = \array_any(self::PASSED, static fn (string $end): bool => \str_ends_with($said, ': '.$end));
            if ('' !== $said && !$warned && !$passed) {
                return true;
            }
        }

        return false;
    }
}
