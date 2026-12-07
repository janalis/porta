<?php

declare(strict_types=1);

namespace Porta\Search;

/**
 * What, in a lookbehind's body, makes its CRLF copy ({@see TypedLineBreaks})
 * take another way than as typed — a copy failing at a break where the typed
 * one went on, or, of two lengths, reading past its end otherwise — so it
 * finds on an LF line what as typed is refused.
 */
final class CopyHazards
{
    private const int ATOMIC = 1;
    private const int AHEAD = 2;
    private const int BREAK = 4;
    private const int CHOICE = 8;

    /**
     * Whether $text holds an atomic group (`(?>`, `(*atomic:`, `(*asr:`)
     * holding a break and a choice — a `|`, a quantifier that varies — or a
     * possessive quantifier (`?+`, `{1,2}+`) repeating what holds a break: in
     * the CRLF copy a way failing at the break, it takes another where as
     * typed it kept the first and failed (`(?>` break `|` break `x)y`, probed
     * 10.49). In a lookahead a break is spelled alike in every copy: none
     * counts there. $breaks says, per piece, whether it holds a typed break.
     *
     * @param list<string> $text
     * @param list<bool> $breaks
     */
    public static function atomic(array $text, array $breaks): bool
    {
        $frames = [0]; // the body, then each group open in it: what it is and holds, in flags
        $last = false; // whether the last atom, a group closed included, holds a break
        $found = false;
        foreach ($text as $at => $piece) {
            $next = \implode('', \array_slice($text, $at + 1, length: 3));
            $top = \count($frames) - 1;
            $frame = $frames[$top] ?? 0;
            $ahead = 0 !== ($frame & self::AHEAD);
            $possessive = '+' === $piece && \in_array($text[$at - 1] ?? '', ['?', '}'], strict: true);
            [$frames, $last, $found] = match (true) {
                !$ahead && $last && $possessive => [$frames, $last, true],
                PcreReading::opens($piece) => [[...$frames, self::opened($piece, $next, $frame)], false, false],
                ')' === $piece => self::closed($frames), // a body's `)` is always its own group's
                default => [
                    self::read($frames, $text, $at, $breaks),
                    ($breaks[$at] ?? false) || ($last && 1 === \preg_match('/^(?:[?{},+]|\d+)$/', $piece)), // a quantifier's own piece keeps what it repeats
                    false,
                ],
            };
            if ($found) {
                break;
            }
        }

        return $found;
    }

    /**
     * Whether, in $text, what is around an assertion that fails may take
     * another way — a `(*THEN)`, a negative assertion, a condition — so a
     * nested lookbehind's copy failing at a break finds what as typed is
     * refused. Without them, it fails one copy only: fewer matches, none new.
     *
     * @param list<string> $text
     */
    public static function reacts(array $text): bool
    {
        return \array_any(
            $text,
            static fn (string $piece, int $at): bool => (
                \str_starts_with($piece, '(*THEN')
                || ('(' === ($text[$at - 2] ?? '') && '?' === ($text[$at - 1] ?? '') && PcreReading::opens($piece))
                || ('(' === $piece && 1 === \preg_match('/^\?<?!/', \implode('', \array_slice($text, $at + 1, length: 3))))
                || 1 === \preg_match('/^\(\*(?:nl[ab]|negative_look(?:ahead|behind)):$/', $piece)
            ),
        );
    }

    /**
     * Whether a nested lookbehind in $text holds a piece $holds says yes to,
     * given what follows it: what reads past its end, which of two lengths it
     * would read otherwise; a `(*THEN)`, which of two lengths, as anywhere,
     * fails it before its other is tried.
     *
     * @param list<string> $text
     * @param \Closure(string, string): bool $holds
     */
    public static function inNestedBehind(array $text, \Closure $holds): bool
    {
        $behind = [false]; // the body, then each group open in it: whether it is in a nested lookbehind
        $found = false;
        foreach ($text as $at => $piece) {
            $next = \implode('', \array_slice($text, $at + 1, length: 3));
            $inside = $behind[\count($behind) - 1] ?? false;
            $found = $inside && $holds($piece, $next);
            if ($found) {
                break;
            }
            $behind = match (true) {
                PcreReading::opens($piece) => [...$behind, $inside || (PcreReading::opensAssertion($piece, $next) && !PcreReading::opensLookahead($piece, $next))],
                ')' === $piece => \array_slice($behind, offset: 0, length: -1),
                default => $behind,
            };
        }

        return $found;
    }

    /** The flags of the group $piece opens, followed by $next, in the one of flags $enclosing. */
    private static function opened(string $piece, string $next, int $enclosing): int
    {
        $ahead = 0 !== ($enclosing & self::AHEAD) || PcreReading::opensLookahead($piece, $next);

        return ($ahead ? self::AHEAD : 0) | (self::opensAtomic($piece, $next) ? self::ATOMIC : 0);
    }

    /**
     * $frames with the innermost closed, what it holds told its enclosing
     * one (in a lookahead, none recorded); whether it holds a break; whether
     * it is an atomic group holding a break and a choice.
     *
     * @param list<int> $frames
     *
     * @return array{list<int>, bool, bool}
     */
    private static function closed(array $frames): array
    {
        $frame = $frames[\count($frames) - 1] ?? 0;
        $enclosing = \array_slice($frames, offset: 0, length: -1);
        $enclosing[\count($enclosing) - 1] = ($enclosing[\count($enclosing) - 1] ?? 0) | ($frame & (self::BREAK | self::CHOICE));
        $all = self::ATOMIC | self::BREAK | self::CHOICE;

        return [$enclosing, 0 !== ($frame & self::BREAK), $all === ($frame & $all)];
    }

    /**
     * $frames with the piece at $at in $text read into the innermost: a
     * break ($breaks says) or a choice — in a lookahead, where a break is
     * spelled alike in every copy, neither.
     *
     * @param list<int> $frames
     * @param list<string> $text
     * @param list<bool> $breaks
     *
     * @return list<int>
     */
    private static function read(array $frames, array $text, int $at, array $breaks): array
    {
        $top = \count($frames) - 1;
        $frame = $frames[$top] ?? 0;
        $next = \implode('', \array_slice($text, $at + 1, length: 3));
        $held = ($breaks[$at] ?? false ? self::BREAK : 0) | (self::choice($text, $at, $next) ? self::CHOICE : 0);
        $frames[$top] = 0 === ($frame & self::AHEAD) ? $frame | $held : $frame;

        return $frames;
    }

    /** Whether $piece, followed by $next, opens an atomic group: `(?>`, `(*atomic:`, `(*asr:`. */
    private static function opensAtomic(string $piece, string $next): bool
    {
        return \in_array($piece, ['(*atomic:', '(*asr:', '(*atomic_script_run:'], strict: true) || ('(' === $piece && \str_starts_with($next, '?>'));
    }

    /**
     * Whether the piece at $at in $text, followed by $next, is a choice: a
     * `|` (not the one of `(?|`), a `?` quantifier, or a `{n,m}` that varies.
     *
     * @param list<string> $text
     */
    private static function choice(array $text, int $at, string $next): bool
    {
        $piece = $text[$at];
        $previous = $text[$at - 1] ?? '';

        return match ($piece) {
            '|' => '?' !== $previous || '(' !== ($text[$at - 2] ?? ''),
            '?' => '(' !== $previous,
            '{' => 1 !== \preg_match('/^\d{1,2}\}/', $next),
            default => false,
        };
    }
}
