<?php

declare(strict_types=1);

namespace Porta\Search\Everywhere;

use Porta\Editor\OpenFocus;
use Porta\I18n\Translator;
use Porta\Search\ProjectSearch;
use Porta\Search\SearchWarnings;
use Porta\Support\ProjectPaths;

/**
 * Text source: project-wide grep via the shared {@see ProjectSearch} (async,
 * self-cancelling on a new query). Activating a hit opens the file and jumps to
 * the matching line.
 */
final readonly class TextSource implements SearchSource
{
    /**
     * @param \Closure(string, OpenFocus): void $openFile fn(absolutePath, focus)
     * @param \Closure(int, int): void     $jumpTo   fn(line, col)
     * @param \Closure(string, string): void       $warn     what the search did not search, said as Find in Files says it — each in a slot of its own
     */
    public function __construct(
        private ProjectSearch $search,
        private ProjectPaths $paths,
        private \Closure $openFile,
        private \Closure $jumpTo,
        private Translator $translator,
        private \Closure $warn,
    ) {}

    #[\Override]
    public function category(): SearchCategory
    {
        return SearchCategory::Text;
    }

    #[\Override]
    public function query(string $query, \Closure $emit): void
    {
        $this->search->search($query, function (array $results) use ($emit): void {
            $hits = [];
            foreach ($results as $result) {
                $absolute = $this->paths->absolute($result['path']);
                $line = $result['line'];
                $hits[] = new SearchHit(
                    SearchCategory::Text,
                    \trim($result['text']),
                    $result['path'].':'.($line + 1),
                    function () use ($absolute, $line): void {
                        $column = 0;
                        ($this->openFile)($absolute, OpenFocus::Editor);
                        ($this->jumpTo)($line, $column);
                    },
                );
            }
            $emit($hits);
            // Asked each pause in the typing: each warning in a slot of its own, the next search's same one replacing it.
            foreach (SearchWarnings::of($this->search, $this->translator->trans(...)) as $kind => $warning) {
                ($this->warn)($warning, $kind);
            }
        });
    }

    #[\Override]
    public function cancel(): void
    {
        $this->search->cancel();
    }
}
