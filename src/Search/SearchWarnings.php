<?php

declare(strict_types=1);

namespace Porta\Search;

use Porta\I18n\Translator;

/**
 * What a project search that just answered did not search, said: wherever
 * its results are shown — Find in Files, Search Everywhere's text — a short
 * list is not read as the whole answer.
 */
final class SearchWarnings
{
    /** @return list<string> */
    public static function of(ProjectSearch $search, Translator $translator): array
    {
        $large = $search->largeFilesPassed();

        return \array_values(\array_filter(
            [
                // PCRE reports "I gave up" the same way it reports "nothing here".
                $search->gaveUp() ? $translator->trans('pattern too complex') : null,
                $large > 0 ? $translator->trans('%count% file over 1 MiB was not searched|%count% files over 1 MiB were not searched', ['%count%' => $large]) : null,
                $search->searchedLocalCopyOnly() ? $translator->trans('The server could not be searched: only the files opened here were') : null,
                $search->serverSearchFailed()
                    ? $translator->trans('The search on the server may not have read everything (a file or folder it could not open, or an early stop): some results may be missing')
                    : null,
            ],
            \is_string(...),
        ));
    }
}
