<?php

declare(strict_types=1);

namespace Porta\Search;

/**
 * The one place search queries become PCRE patterns, so the in-file find bar
 * and the project-wide search stay semantically identical.
 */
final class SearchPattern
{
    /** The verb a regex runs under, here and in grep: PCRE2Project/pcre2#1100. */
    public const string NO_AUTO_POSSESS = '(*NO_AUTO_POSSESS)';

    public const string NO_START_OPT = '(*NO_START_OPT)';

    public static function build(string $query, MatchMode $match, WordMode $word, CaseMode $case): string
    {
        $body = MatchMode::Regex === $match ? self::delimited($query) : \preg_quote($query, delimiter: '/');
        // Unicode (`u`): ignoring case folds É to é as well as E to e, and
        // \w and \b know an accented letter — for a query that is UTF-8 at all.
        $unicode = \mb_check_encoding($query, encoding: 'UTF-8') ? 'u' : '';
        // A whole word splits no word at either edge: no word character on
        // both sides of it. `foo` is not in `foobar`; `$foo` is in ` $foo`,
        // `->save` in `$this->save()`, `foo(` in `foo(1)` — where `\b…\b`
        // wanted a word character beyond a `$` or a `(`.
        // A regex is wrapped only if it compiles alone — `foo)|(bar` would
        // close into one that does.
        if (WordMode::WholeWord === $word && (MatchMode::Literal === $match || self::compiles('/'.$body.'/'.$unicode))) {
            $body = MatchMode::Literal === $match ? self::EDGE.'(?:'.$body.')'.self::EDGE : self::wrapped($body, $unicode);
        }

        $verb = MatchMode::Regex === $match ? self::noAutoPossess($query, '' !== $unicode).(self::startScanMisses() ? self::noStartOpt($query) : '') : '';

        return '/'.$verb.$body.'/'.(CaseMode::Sensitive === $case ? '' : 'i').$unicode;
    }

    /**
     * `(*NO_AUTO_POSSESS)` for a $regex PCRE2 might read wrong: its
     * auto-possessification makes an `x?` before a group repeated
     * possessively, or in an atomic group, possessive too, so `x?(?:y)?+xa`
     * misses `xa` (PCRE2 10.49; PCRE2Project/pcre2#1100, open). Any
     * possessive quantifier or atomic group — `\R` and `\X` are ones — asks
     * for it, a group's shape not read: every rule for those shapes leaked
     * one. A $regex leading with the verb already gets none. Not for every regex: the
     * verb costs about 1.4x without JIT (the repo's 248,063 lines, ten
     * queries, A/B; nothing measured with it).
     */
    // @mago-expect lint:no-boolean-flag-parameter -- whether the query is UTF-8 is the one fact the reading takes
    public static function noAutoPossess(string $regex, bool $utf): string
    {
        $asked = \str_contains(PcreReading::leadingOptions($regex), self::NO_AUTO_POSSESS);

        return !$asked && PcreReading::possessive($regex, $utf) ? self::NO_AUTO_POSSESS : '';
    }

    /**
     * `(*NO_START_OPT)` for $regex: PCRE2's JIT, 10.45 to 10.49, misses a
     * match its start-of-match scan skips — the scan keeps a branch's repeat
     * count (`\d{2}`) into the next one, so `foo\d{2}|bar` misses `bar`
     * under /u, `é\h{2}y|a` misses `a`, and an optional `€?é\d{2}` misses
     * `é12` (PCRE2Project/pcre2#1107, fixed by #1111 after 10.49; measured
     * on 10.49, none missed on 10.44). A $regex holding `(*COMMIT)` gets
     * none: without the scan, a leading one no longer skips ahead, so
     * `(*COMMIT)abc` would miss `xyzabc`. Nor does one leading with the verb.
     */
    public static function noStartOpt(string $regex): string
    {
        $asked = \str_contains(PcreReading::leadingOptions($regex), self::NO_START_OPT);

        return $asked || \str_contains($regex, '(*COMMIT') ? '' : self::NO_START_OPT;
    }

    /**
     * Whether this PHP's PCRE2 misses what its start scan skips ({@see
     * noStartOpt()}): only then does the find bar pay the verb, about 3–4x
     * under JIT (the repo's 355,226 lines, ten queries, A/B, PCRE2 10.49).
     */
    private static function startScanMisses(): bool
    {
        return 0 === \preg_match('/foo\d{2}|bar/u', subject: 'bar');
    }

    /** No word character on both sides: a whole word's edge. */
    private const string EDGE = '(?:(?<!\w)|(?!\w))';

    /**
     * A regex $body that compiles alone, wrapped in edges so that it still
     * does where it can. Its group ends with `\E`, so an unclosed `\Q` does
     * not quote the edge (a lone `\E` is nothing). Two valid regexes break
     * inside a group: a leading `(*UCP)`, `(*CRLF)`… opens the pattern or is
     * no verb, so it is put before the edge (a control verb, `(*F)`, stays: a branch's); an `(?x)` comment running to the
     * end would swallow the group's close, so a line break — whitespace in
     * that mode, the one its newline verb names — ends it. Each is tried only where the plain wrap fails;
     * one that compiles no way is wrapped plainly, and said to be a bad regex.
     */
    private static function wrapped(string $body, string $flags): string
    {
        $verbs = PcreReading::leadingOptions($body);
        $tried = [];
        foreach (['', $verbs] as $before) {
            foreach (['', PcreReading::lineBreak($body)] as $end) {
                $tried[] = $before.self::EDGE.'(?:'.\substr($body, \strlen($before)).$end.'\E)'.self::EDGE;
            }
        }

        return \array_find($tried, static fn (string $wrapped): bool => self::compiles('/'.$wrapped.'/'.$flags)) ?? $tried[0];
    }

    /**
     * The pattern a search through files runs: {@see build()}'s, with each
     * line break typed into the query made the file's, whichever it is — the
     * scan reads the disk's bytes, where a CRLF file's `\n` never stands
     * alone. Find in Files checks this very pattern before it says "bad regex".
     */
    public static function forFiles(string $query, MatchMode $match, WordMode $word, CaseMode $case): string
    {
        return TypedLineBreaks::made(self::build($query, $match, $word, $case));
    }

    /**
     * $pattern made fit for $subject: as built, or — for a subject that is not
     * UTF-8, which a Unicode pattern refuses outright — matched byte for byte,
     * so a Latin-1 line is still searched, its case folded only for ASCII.
     */
    public static function fit(string $pattern, string $subject): string
    {
        return \str_ends_with($pattern, 'u') && !\mb_check_encoding($subject, encoding: 'UTF-8') ? \substr($pattern, offset: 0, length: -1) : $pattern;
    }

    /**
     * A regex query with its bare `/` escaped, since `/` delimits the pattern:
     * `src/Foo` is a slash to the user, not the end of the regex. An escape
     * pair is kept whole, so `\/` stays one escaped slash, and `\\/` (a
     * backslash, then a slash) gets its slash escaped. Inside `\Q…\E`, where
     * every character is literal and `\/` would be two, the quote is closed
     * around the slash: `\Qa/b\E` is `\Qa\E\/\Qb\E`.
     */
    private static function delimited(string $query): string
    {
        return (string) \preg_replace_callback(
            '~\\\\Q.*?(?:\\\\E|$)|\\\\.|/~s',
            static fn (array $m): string => match (true) {
                '/' === $m[0] => '\\/',
                \str_starts_with($m[0], '\\Q') => \str_replace(search: '/', replace: '\\E\\/\\Q', subject: $m[0]),
                default => $m[0],
            },
            $query,
        );
    }

    /**
     * Whether a built pattern compiles, swallowing the warning a malformed one
     * raises: the find bar and Find in Files say "bad regex" rather than
     * searching for nothing, and the project search skips the scan.
     */
    public static function compiles(string $pattern): bool
    {
        \set_error_handler(static fn (): bool => true);
        $ok = \preg_match($pattern, subject: '');
        \restore_error_handler();

        return false !== $ok;
    }
}
