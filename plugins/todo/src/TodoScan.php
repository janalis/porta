<?php

declare(strict_types=1);

namespace Porta\Todo;

use Porta\Overlay\State\ToastSeverity;
use Porta\Plugin\Api\PluginApi;
use Porta\Search\ProjectSearch;
use Porta\Search\SearchOptions;
use Porta\Workbench\Dock\ToolRun;

/**
 * One project-wide scan for the configured comment tags, published into this
 * plugin's dock tab. Case-sensitive on purpose, so prose "todo" stays out; the
 * regex ranges bold the keyword in each row.
 *
 * It lives here rather than in `porta.php` because a plugin file only WIRES:
 * everything under `src/` is analysed by mago and held at 100% coverage by this
 * plugin's own tests, and a scan with an async completion is exactly the logic
 * that must be.
 *
 * **This owns its own {@see ProjectSearch}**, which reverses a trade core used
 * to make: when the scanner was core's it shared the find-in-project engine's
 * single process slot, so starting either search cancelled the other. Two
 * engines means a TODO scan and a find now run concurrently — better for the
 * user, and worth saying out loud because the old behaviour was deliberate.
 */
final readonly class TodoScan
{
    public const string TOOL = 'todo';

    public function __construct(
        private PluginApi $api,
        private ProjectSearch $engine,
    ) {}

    /** Open (or F5-refresh) the TODO tab and kick off the scan. */
    public function run(): void
    {
        $this->api->showList(self::TOOL, [], ToolRun::Running);
        $this->engine->search(
            TodoTags::pattern((string) $this->api->setting('tags')),
            function (array $results): void {
                // No staleness check here: publishing by id is what makes a
                // late answer to a ✖'d tab a silent no-op.
                $this->api->updateList(self::TOOL, $results);
                // A list that may not be whole says so, in Find in Files' words
                // (core's catalogs have them), which it says for the same causes.
                if ($this->engine->searchedLocalCopyOnly()) {
                    $this->api->notify($this->api->trans('The server could not be searched: only the files opened here were'), ToastSeverity::Warn);
                }
                if ($this->engine->serverSearchFailed()) {
                    $this->api->notify(
                        $this->api->trans('The search on the server may not have read everything (a file or folder it could not open, or an early stop): some results may be missing'),
                        ToastSeverity::Warn,
                    );
                }
            },
            new SearchOptions(regex: true, caseSensitive: true),
        );
    }
}
