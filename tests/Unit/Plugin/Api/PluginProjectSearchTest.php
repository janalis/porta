<?php

declare(strict_types=1);

namespace Porta\Tests\Unit\Plugin\Api;

use PHPUnit\Framework\TestCase;
use Porta\Plugin\Runtime\PluginManager;
use Porta\Plugin\Runtime\PluginSettings;
use Porta\Search\ProjectSearch;
use Porta\Tests\Support\FakeRemoteTransport;
use Porta\Tests\Support\PumpsLoop;
use Porta\Tests\Support\TempProject;
use Porta\Tests\Support\TestPluginRuntime;
use Porta\Widget\CodeEditorWidget;
use Porta\Widget\StatusBarWidget;
use Symfony\Component\EventDispatcher\EventDispatcher;

/**
 * A plugin's search engine is wired as Find in Files' is: one built by hand
 * — the MCP tool's, the TODO scan's — read a remote project's opened files
 * only, and could not say so.
 */
final class PluginProjectSearchTest extends TestCase
{
    use PumpsLoop;

    public function testAPluginsEngineSearchesARemoteProjectOnItsServer(): void
    {
        $server = new TempProject(['src/A.php' => "<?php\n// needle\n"]);
        $cache = new TempProject(); // nothing opened here
        $transport = new FakeRemoteTransport($server->dir);
        $manager = new PluginManager(new EventDispatcher(), new PluginSettings($cache->dir, []));
        $manager->wireRuntime(TestPluginRuntime::create(new CodeEditorWidget(), new StatusBarWidget(), remote: $transport->filesystem($cache->dir)));
        $engine = $manager->api('demo', $cache->dir, new PluginSettings($cache->dir, []))->projectSearch();

        $this->assertSame(['src/A.php'], \array_column($this->found($engine, 'needle'), 'path'), 'found on the server, where every file is');
        $this->assertContains('run grep', $transport->calls);
        $this->assertFalse($engine->searchedLocalCopyOnly());
        $this->assertSame([], $this->found($engine, "<?php\n// needle"), 'across lines, the copy here is read…');
        $this->assertTrue($engine->searchedLocalCopyOnly(), '…and the engine says so');
    }

    /** @return list<array{path: string, line: int, text: string, ranges: list<array{start: int, length: int}>}> */
    private function found(ProjectSearch $engine, string $query): array
    {
        $results = null;
        $engine->search($query, static function (array $found) use (&$results): void {
            $results = $found;
        });
        $this->await(static function () use (&$results): bool {
            return null !== $results;
        }, what: 'the search');

        return $results ?? [];
    }
}
