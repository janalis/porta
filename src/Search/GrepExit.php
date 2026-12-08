<?php

declare(strict_types=1);

namespace Porta\Search;

/** What a local grep's exit says of the lines it printed: all there are, or not. */
final class GrepExit
{
    /**
     * How grep says it passed a file it could not read (`grep: path: …`,
     * the system's own words, run in C.UTF-8) and read on: GNU grep 3.11
     * listed the files after one (measured), as after its own output file.
     */
    private const array PASSED = [
        'Permission denied',
        'No such file or directory',
        'Input/output error',
        'Operation not permitted',
        'Too many levels of symbolic links',
        'No such device or address',
        'Device not configured',
        'Is a directory',
        'input file is also the output',
    ];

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
     * Whether grep's $errors say more than that it passed a file it could
     * not read, or warned: anything else may be grep dying mid-walk — GNU
     * grep 3.11 at a PCRE limit printed the files before the line, said
     * `exceeded PCRE's backtracking limit` and read no file after it, exit
     * 2 (measured); `internal PCRE error: -27`, `memory exhausted`, `stack
     * overflow` end it too. A message not known as passed is read as one.
     */
    public static function died(string $errors): bool
    {
        foreach (\explode("\n", $errors) as $said) {
            $warned = 1 === \preg_match('/^[^:]*: warning: /', $said);
            $passed = \array_any(self::PASSED, static fn (string $end): bool => \str_ends_with($said, ': '.$end));
            if ('' !== $said && !$warned && !$passed) {
                return true;
            }
        }

        return false;
    }
}
