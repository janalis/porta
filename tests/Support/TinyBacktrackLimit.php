<?php

declare(strict_types=1);

namespace Porta\Tests\Support;

/** PHP's backtrack limit made tiny for one run, where a test needs a match that cannot finish. */
final class TinyBacktrackLimit
{
    /**
     * $run's result, run with PHP's backtrack limit at 10 and no JIT: a
     * pattern that backtracks at all cannot finish, while grep, whose limit
     * this is not, does. A short input keeps grep's own limit out of it.
     *
     * @template T
     *
     * @param \Closure(): T $run
     *
     * @return T
     */
    public static function run(\Closure $run): mixed
    {
        $limit = (string) \ini_get('pcre.backtrack_limit');
        $jit = (string) \ini_get('pcre.jit');
        // @mago-expect lint:no-ini-set -- the limit is what is under test, restored below
        \ini_set('pcre.backtrack_limit', value: '10');
        // @mago-expect lint:no-ini-set -- JIT counts its own way: off, the limit reads the same everywhere
        \ini_set('pcre.jit', value: '0');
        try {
            return $run();
        } finally {
            // @mago-expect lint:no-ini-set -- restoring what was set above
            \ini_set('pcre.backtrack_limit', $limit);
            // @mago-expect lint:no-ini-set -- restoring what was set above
            \ini_set('pcre.jit', $jit);
        }
    }
}
