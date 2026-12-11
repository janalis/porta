<?php

declare(strict_types=1);

namespace Porta\Search;

/** What a local grep's exit says of the lines it printed: all there are, or not. */
final class GrepExit
{
    /**
     * How grep says it passed a file and read on (`grep: path: …`, run in
     * C.UTF-8): GNU grep 3.11 listed the files after an unreadable one, and
     * after a symlink looping back on the command line, and after a socket
     * named on it (BusyBox's too); it passes its own output file; BSD grep
     * a socket in the walk, and a folder macOS keeps from it (`Operation not
     * permitted`, under a sandbox's read denial, as privacy controls deny
     * ~/Desktop) (measured). Any other message is read
     * as grep stopping short: the built-in engine then reads every line.
     */
    private const array PASSED = [
        'Permission denied',
        'Operation not permitted',
        'input file is also the output',
        'warning: recursive directory loop',
        'Operation not supported on socket',
        'No such device or address',
    ];

    /**
     * How grep says it died, whatever the reason ends with — one a passed
     * file ends with too: BSD grep's walk failing (`err(2, "fts_read")`,
     * `grep: fts_read: Operation not permitted`), GNU grep's output failing
     * (`grep: write error: …`). A scope entry so named, passed, reads as
     * grep dying too: the built-in engine reads the search again, nothing
     * lost. GNU grep's own walk failing names the file it was at, as a
     * passed one: that is not told apart.
     */
    private const string DIED = '/^[^:]*: (?:fts_read|fts_open|write error): /';

    /**
     * How GNU grep warns of the pattern it was handed, or of a GREP_
     * variable in its environment, then reads on: after
     * its own name (`grep: warning: stray \ before -`) — a path may be
     * `warning`, its message no such warning.
     */
    private const string WARNED = '/^[^:]*: warning: (?:stray \\\\ before|. at start of expression|\{\.\.\.\} at start of expression|GREP_)/';

    /**
     * Whether the built-in engine reads the search after grep ended so: here,
     * where grep stopped short ({@see stoppedShort()}); on a server, where
     * it printed no hit, whole or cut ($hits: a login's banner on stdout is
     * none) and
     * failed or was killed — what a server's grep
     * printed is all there is to read, the copy here holding only what was
     * opened, and its stderr is not read.
     */
    // @mago-expect lint:no-boolean-flag-parameter -- where grep ran, and whether it printed a hit, are the facts the call carries
    public static function handsBack(bool $local, int $code, string $out, string $errors, bool $hits): bool
    {
        return $local ? self::stoppedShort($code, $out, $errors) : !$hits && self::failed($code);
    }

    /** Whether grep failed somewhere or was killed: 2 for an error, past that an ssh that dropped (255), or a signal (-1). */
    public static function failed(int $code): bool
    {
        return $code >= 2 || $code < 0;
    }

    /**
     * Whether a server's grep, which printed lines, may have stopped before
     * the rest: killed (-1), its ssh dropped (255) — or, handed a -P regex,
     * exit 2, which is how GNU grep dies at a PCRE limit as well as how it
     * says it passed a file it could not read: its stderr is not read there
     * to tell. Searching a literal or an ERE, 2 is taken as that passed
     * file — grep reads on — which a server holding a folder of another
     * user's would say after every search; GNU grep's rarer fatal error
     * there ("memory exhausted", an ERE back-reference) goes unsaid.
     */
    public static function mayHaveStopped(int $code, bool $pcre): bool
    {
        return $code < 0 || $code > 2 || ($pcre && 2 === $code);
    }

    /**
     * Whether grep stopped before it read every file, so its lines are not
     * all there are: it failed and said nothing; it said more
     * than that it passed a file ({@see died()}); or it never got to say —
     * killed (-1), or exit past 2.
     */
    public static function stoppedShort(int $code, string $out, string $errors): bool
    {
        return $code < 0 || $code > 2 || (2 === $code && (('' === $out && '' === $errors) || self::died($errors)));
    }

    /**
     * Whether grep's $errors say more than that it passed a file ({@see
     * PASSED}, unless the line says it died: {@see DIED}), or warned of its pattern ({@see WARNED}): anything else may be grep dying mid-walk — GNU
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
            $passed = 1 !== \preg_match(self::DIED, $said) && \array_any(self::PASSED, static fn (string $end): bool => \str_ends_with($said, ': '.$end));
            if ('' !== $said && !$warned && !$passed) {
                return true;
            }
        }

        return false;
    }
}
