<?php

declare(strict_types=1);

namespace Porta\Search;

/**
 * What a project search that just answered did not search, said: wherever
 * its results are shown — Find in Files, Search Everywhere's text — a short
 * list is not read as the whole answer.
 */
final class SearchWarnings
{
    /**
     * @param \Closure(string, array<string, int>=): string $trans a catalog's: core's, or a plugin's API (core's catalogs hold these)
     *
     * @return array<'gaveUp'|'largeFiles'|'localCopyOnly'|'serverFailed', string> each by its kind: a count in its text is not another warning
     */
    public static function of(ProjectSearch $search, \Closure $trans): array
    {
        $large = $search->largeFilesPassed();

        return \array_filter(
            [
                // PCRE reports "I gave up" the same way it reports "nothing here".
                'gaveUp' => $search->gaveUp() ? $trans('pattern too complex') : null,
                'largeFiles' => $large > 0 ? $trans('%count% file over 1 MiB was not searched|%count% files over 1 MiB were not searched', ['%count%' => $large]) : null,
                'localCopyOnly' => $search->searchedLocalCopyOnly() ? $trans('The server could not be searched: only the files opened here were') : null,
                'serverFailed' => $search->serverSearchFailed()
                    ? $trans('The search on the server may not have read everything (a file or folder it could not open, or an early stop): some results may be missing')
                    : null,
            ],
            \is_string(...),
        );
    }
}
