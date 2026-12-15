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
use Revolt\EventLoop;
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
        $this->assertSame([true, false], [$engine->onRemote(), new ProjectSearch($cache->dir)->onRemote()], 'a hit may be a placeholder here: only on a remote project');
        $this->assertSame([], $this->found($engine, "<?php\n// needle"), 'across lines, the copy here is read…');
        $this->assertTrue($engine->searchedLocalCopyOnly(), '…and the engine says so');
    }

    public function testAMatchsFileIsFetchedBeforeAToolOpensIt(): void
    {
        $server = new TempProject([
            'src/A.php' => "<?php\n// needle\n",
            'src/B.php' => "<?php\n// needle\n",
            'zz/Many.php' => \str_repeat("// hay\n", ProjectSearch::MAX_RESULTS), // stopped at the cap, not at grep's end
        ]);
        $cache = new TempProject(); // nothing opened here
        $transport = new FakeRemoteTransport($server->dir);
        $manager = new PluginManager(new EventDispatcher(), new PluginSettings($cache->dir, []));
        $manager->wireRuntime(TestPluginRuntime::create(new CodeEditorWidget(), new StatusBarWidget(), remote: $remote = $transport->filesystem($cache->dir)));
        $api = $manager->api('demo', $cache->dir, new PluginSettings($cache->dir, []));
        $remote->listed($cache->dir); // as the tree does first: src/ is the server's, made again, not made over
        $remote->mkdir($cache->path('src')); // a change of ours there BEFORE the search: its hits are not stale
        $this->found($api->projectSearch(), 'needle');
        $transport->fail['src/B.php'] = 'permission denied';
        $this->assertSame('', \file_get_contents($cache->path('src/A.php')), 'a match lands as a placeholder');
        $this->found($api->projectSearch(), 'hay');
        $this->assertFileExists($cache->path('zz/Many.php'), 'at the cap too');
        $buffers = $api->openBuffers();
        $here = [];
        EventLoop::queue(static function () use ($buffers, $cache, &$here): void {
            // A tool's handler, in a fiber of its own: each waits for its fetch.
            $here = [$buffers->here($cache->path('src/A.php')), $buffers->here($cache->path('src/B.php')), $buffers->here($cache->path('nowhere.php')), $buffers->here($cache->path('src'))];
        });
        $this->await(static function () use (&$here): bool {
            return [] !== $here;
        }, what: 'the fetches');

        $this->assertSame([true, false, false, false], $here, 'fetched; refused (its empty placeholder is no content); on no side; a folder');
        $this->assertSame("<?php\n// needle\n", \file_get_contents($cache->path('src/A.php')));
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
