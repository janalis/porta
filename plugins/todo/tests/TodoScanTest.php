<?php

declare(strict_types=1);

namespace Porta\Todo\Tests;

use PHPUnit\Framework\TestCase;
use Porta\Config\ConfigFiles;
use Porta\Config\ConfigScope;
use Porta\Filesystem\RemoteFilesystem;
use Porta\Plugin\Api\PluginApi;
use Porta\Plugin\Runtime\PluginManager;
use Porta\Plugin\Runtime\PluginSettings;
use Porta\Search\ProjectSearch;
use Porta\Settings\SettingsScope;
use Porta\Support\ProjectPaths;
use Porta\Tests\Support\FakeRemoteTransport;
use Porta\Tests\Support\PreservesPath;
use Porta\Tests\Support\PumpsLoop;
use Porta\Tests\Support\StatusReads;
use Porta\Tests\Support\TempProject;
use Porta\Tests\Support\TestBottomDock;
use Porta\Tests\Support\TestPluginRuntime;
use Porta\Tests\Support\TestTui;
use Porta\Todo\TodoScan;
use Porta\Todo\TodoTags;
use Porta\Widget\CodeEditorWidget;
use Porta\Widget\DebugPanelWidget;
use Porta\Widget\ResultsPanelWidget;
use Porta\Widget\StatusBarWidget;
use Porta\Widget\TerminalPanelWidget;
use Porta\Workbench\Dock\BottomDock;
use Porta\Workbench\Dock\DockToolController;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\Tui\Ansi\AnsiUtils;
use Symfony\Component\Tui\Render\RenderContext;

/**
 * The scan itself, driven through the real plugin API onto a real dock — the
 * seam it publishes over is the point, so faking it would test nothing.
 */
final class TodoScanTest extends TestCase
{
    use PreservesPath;
    use PumpsLoop;
    use StatusReads;

    private BottomDock $dock;
    private ResultsPanelWidget $results;
    private StatusBarWidget $status;

    protected function setUp(): void
    {
        // No grep on PATH → the engine's PHP walk: one file system everywhere.
        \putenv('PATH=/nonexistent');
    }

    private function api(TempProject $project, string $tags = '', ?RemoteFilesystem $remote = null): PluginApi
    {
        // Pinned to Project: SettingsScope defaults to Global for a project
        // with no `settings` block, and Global is the suite's SHARED fixture
        // home — a setting persisted there leaks into every later test.
        $scope = new SettingsScope(ConfigFiles::for($project->dir));
        $scope->set(ConfigScope::Project);
        $settings = new PluginSettings($project->dir, [], null, $scope);
        $manager = new PluginManager(new EventDispatcher(), $settings);
        $tui = TestTui::create(120, rows: 24);
        $this->results = new ResultsPanelWidget();
        $this->dock = TestBottomDock::create($tui, new TerminalPanelWidget(), $this->results, new DebugPanelWidget());
        $manager->wireRuntime(TestPluginRuntime::create(
            new CodeEditorWidget(),
            $this->status = new StatusBarWidget(),
            $tui,
            dock: new DockToolController($manager, $this->dock, new ProjectPaths($project->dir)),
            remote: $remote,
        ));

        $api = $manager->api('todo', $project->dir, $settings);
        if (null !== $remote) {
            $plugin = require \dirname(__DIR__).'/porta.php';
            $plugin->activate($api);
            $manager->commit($api, $plugin);

            return $api;
        }
        $api->registerSetting('tags', label: 'Tags', kind: 'text', default: '' === $tags ? TodoTags::DEFAULT : $tags);
        $api->registerListTool(TodoScan::TOOL, title: 'TODO');
        $manager->commit($api);

        return $api;
    }

    /** Run a scan and wait it out: the walk answers between frames. */
    private function scan(PluginApi $api, TempProject $project): void
    {
        new TodoScan($api, new ProjectSearch($project->dir))->run();
        $this->await(fn (): bool => !\str_contains($this->results->statusText(), 'searching'), what: 'the scan to finish');
    }

    private function panel(): string
    {
        return AnsiUtils::stripAnsiCodes(\implode("\n", $this->results->render(new RenderContext(120, 12))));
    }

    public function testTheScanFillsTheTabWithEveryMarkerCaseSensitively(): void
    {
        $project = new TempProject([
            'src/A.php' => "<?php\n// TODO extract this\n",
            'src/B.py' => "# FIXME races\n# just a todo word in prose\n",
        ]);
        $api = $this->api($project);

        $this->scan($api, $project);

        $this->assertSame('TODO', $this->results->getTitle());
        $this->assertNull($this->dock->mode(), 'a contributed tool serves no core mode');
        $plain = $this->panel();
        $this->assertStringContainsString('TODO extract this', $plain);
        $this->assertStringContainsString('FIXME races', $plain);
        $this->assertStringNotContainsString('prose', $plain, 'lower-case "todo" prose is not a hit');
        $this->assertStringContainsString('2 results', $this->results->statusText());
    }

    public function testTheConfiguredTagsWidenAndNarrowTheScan(): void
    {
        $project = new TempProject(['src/A.php' => "<?php\n// HACK temporary\n// TODO later\n"]);
        $api = $this->api($project, tags: 'HACK');

        $this->scan($api, $project);

        $plain = $this->panel();
        $this->assertStringContainsString('HACK temporary', $plain, 'HACK is scanned when configured');
        $this->assertStringNotContainsString('TODO later', $plain, 'a tag outside the list is not a hit');

        // The setting is read per RUN, so an edit lands on the next scan with
        // nothing to invalidate — the live-apply path the core version needed.
        $api->changeSetting('tags', value: '  ,  ');
        $this->scan($api, $project);
        $this->assertStringContainsString('TODO later', $this->panel(), 'blank tags fall back to TODO|FIXME');
    }

    public function testARemoteProjectIsScannedOnItsServer(): void
    {
        \putenv('PATH=/usr/bin:/bin'); // the server's grep, run here
        $server = new TempProject(['src/A.php' => "<?php\n// TODO on the server\n"]);
        $cache = new TempProject(); // nothing opened here
        $transport = new FakeRemoteTransport($server->dir);
        $api = $this->api($cache, remote: $transport->filesystem($cache->dir));
        $scan = \array_first(\array_filter($api->bufferedCommands(), static fn (array $command): bool => 'ide_todo' === $command['id']))['handler'];

        $scan();
        $this->await(fn (): bool => !\str_contains($this->results->statusText(), 'searching'), what: 'the scan to finish');

        $this->assertStringContainsString('TODO on the server', $this->panel(), 'every file is on the server, not here');
        $this->assertStringNotContainsString('server', $this->flashText($this->status), 'a whole list says nothing');

        $transport->dropsGrep = true;
        $scan();
        $this->await(fn (): bool => !\str_contains($this->results->statusText(), 'searching'), what: 'the scan to finish');
        $this->assertSame(
            'The search on the server may not have read everything (a file or folder it could not open, or an early stop): some results may be missing',
            $this->flashText($this->status),
            'a list that may not be whole says so',
        );

        $transport->dropsGrep = false;
        $transport->env = ['PATH=/nonexistent']; // a server with no grep
        $scan();
        $this->await(fn (): bool => !\str_contains($this->results->statusText(), 'searching'), what: 'the scan to finish');
        $this->assertSame('The server could not be searched: only the files opened here were', $this->flashText($this->status));
    }

    public function testARescanReusesTheSameTabRatherThanAppending(): void
    {
        $project = new TempProject(['a.php' => "<?php\n// TODO one\n"]);
        $api = $this->api($project);

        $this->scan($api, $project);
        $this->scan($api, $project);

        $this->assertCount(1, $this->dock->aliveTabs(), 'the tool id keys the tab; F5 is a refresh, not a new tab');
    }
}
