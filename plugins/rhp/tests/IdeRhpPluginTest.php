<?php

declare(strict_types=1);

namespace Porta\Rhp\Tests;

use PHPUnit\Framework\TestCase;
use Porta\Config\CommandRegistry;
use Porta\Editor\BufferService;
use Porta\Editor\OpenFocus;
use Porta\Ide;
use Porta\Plugin\Lifecycle\PluginLifecycle;
use Porta\Tests\Support\ClearsPortaLsp;
use Porta\Tests\Support\LspWireLog;
use Porta\Tests\Support\PreservesPath;
use Porta\Tests\Support\Probe;
use Porta\Tests\Support\RunsIde;
use Porta\Tests\Support\Services;
use Porta\Tests\Support\TempProject;
use Porta\Tests\Support\Toasts;
use Porta\Tests\Support\UsesBundledPlugins;
use Porta\Tests\Support\Widgets;
use Symfony\Component\Tui\Terminal\VirtualTerminal;
use Symfony\Component\Tui\Tui;

/**
 * The rhp bundled plugin through a real IDE, against a stand-in that answers
 * as rhp 0.2.4 was seen to: one JSON report, exit 1 when it holds an error or,
 * under `--check`, anything at all; a fixing run does not say what it leaves; a file it cannot parse is reported AND
 * rewritten when not under `--check`.
 */
final class IdeRhpPluginTest extends TestCase
{
    use ClearsPortaLsp;
    use PreservesPath;
    use RunsIde;
    use UsesBundledPlugins;

    private const string STAND_IN = <<<'PHP'
        file_put_contents(LOG, implode(' ', array_slice($argv, 1, -1))."\n", FILE_APPEND);
        $file = $argv[count($argv) - 1];
        $source = (string) file_get_contents($file);
        if (str_contains($source, 'crash')) {
            $parses = str_contains($source, 'crash late') && in_array('--check', $argv, true);
            echo $parses ? '{"issues": []}' : 'boom';
            exit($parses ? 0 : 101);
        }
        $check = in_array('--check', $argv, true);
        $issue = static fn (string $level, string $code, string $message, int $line, int $column): array => compact('level', 'code', 'message', 'line', 'column');
        $issues = match (true) {
            str_contains($source, 'broken') => [$issue('error', 'parse-error', 'Parse error at 0:1:20-19:20: Unexpected token', 1, 20)],
            str_contains($source, '// fixed') => [$issue('warning', 'variable-casing', 'Still odd', 1, 1)],
            default => [
                $issue('error', 'argument-type-mismatch', 'Wrong type', 1, 5),
                $issue('warning', 'variable-casing', 'Odd name', 1, 1),
                $issue('note', 'string-style', 'Use a template', 1, 1),
                $issue('help', 'hint', 'Try this', 1, 1),
            ],
        };
        if (!$check) {
            file_put_contents($file, $source."// fixed\n");
        }
        echo json_encode(['status' => 'error', 'issues' => $check ? $issues : []]);
        exit(1);
        PHP;

    protected function setUp(): void
    {
        \putenv('PATH=/nonexistent');
    }

    /** @param array<string, bool|string> $settings extra plugins.rhp.* settings */
    private static function project(string $source = "\$a = 1;\n", array $settings = []): TempProject
    {
        $project = new TempProject(['a.rhp' => $source, 'page.rade' => "<p></p>\n", 'notes.txt' => "plain\n"]);
        // PATH is /nonexistent, so the shebang names the php binary itself.
        $project->write('rhp-stub', '#!'.\PHP_BINARY." -n\n<?php\nconst LOG = ".\var_export($project->path('rhp.log'), return: true).";\n".self::STAND_IN);
        \chmod($project->path('rhp-stub'), permissions: 0o755);
        $project->write('.porta.json', \json_encode(
            [
                'settings' => ['diagnosticMessages' => 'inline'],
                'enabledPlugins' => ['rhp'],
                'plugins' => ['rhp' => ['binary' => $project->path('rhp-stub'), ...$settings]],
            ],
            \JSON_THROW_ON_ERROR,
        ));

        return $project;
    }

    /** @return list<string> the argument lists the stand-in was run with, less the file */
    private static function runs(TempProject $project): array
    {
        $log = $project->path('rhp.log');

        return \is_file($log) ? \explode("\n", \trim((string) \file_get_contents($log))) : [];
    }

    private function awaitToast(Ide $ide, string $message): void
    {
        $this->await(static fn (): bool => \str_contains(Toasts::last($ide), $message), what: 'the toast "'.$message.'"');
    }

    public function testLintPublishesEveryFindingWithItsPlaceAndRule(): void
    {
        $project = self::project();

        $this->runIde($project, $project->path('a.rhp'), [
            200 => function (Tui $tui, VirtualTerminal $terminal, Ide $ide) use ($project): void {
                $this->awaitPainted($tui, $terminal, needle: 'LSP:no server'); // opt-in
                Services::resolve($ide, CommandRegistry::class)->run('rhp:lint');
                $this->awaitToast($ide, 'rhp: 4 issues in a.rhp');
                $this->assertSame(['lint --check --format=json'], self::runs($project));

                $tui->handleInput("\x1b6"); // alt+6: the Problems panel
                $this->awaitPainted($tui, $terminal, needle: 'Wrong type  argument-type-mismatch');
                $this->awaitPainted($tui, $terminal, needle: 'Use a template  string-style');
                $this->awaitPainted($tui, $terminal, needle: 'Try this  hint');
            },
        ]);
    }

    public function testEachLevelAndPlaceIsReadAsTheEditorCountsThem(): void
    {
        $plugin = require \dirname(__DIR__).'/porta.php';
        $this->assertIsObject($plugin);
        $row = static fn (string $level): array => ['level' => $level, 'code' => 'r', 'message' => 'm', 'line' => 3, 'column' => 5];
        $read = Probe::invoke($plugin, 'diagnostics', ['issues' => [...\array_map($row, ['error', 'warning', 'note', 'help']), []]]);

        $this->assertIsArray($read);
        $this->assertSame([1, 2, 3, 4, 4], \array_column($read, 'severity'));
        $this->assertSame([2, 2, 2, 2, 0], \array_column($read, 'line'), 'from 1-based, and the first line when there is none');
        $this->assertSame([4, 4, 4, 4, 0], \array_column($read, 'column'));
    }

    public function testFixLintsFirstThenRewritesWithoutRenamingAsOneUndoStep(): void
    {
        $project = self::project();

        $this->runIde($project, $project->path('a.rhp'), [
            200 => function (Tui $tui, VirtualTerminal $terminal, Ide $ide) use ($project): void {
                Services::resolve($ide, CommandRegistry::class)->run('rhp:fix');
                $this->awaitToast($ide, 'rhp: fixed a.rhp');
                $editor = Widgets::editor($tui);
                $this->assertSame("\$a = 1;\n// fixed\n", $editor->getDocument()->getText());
                $this->assertFalse($editor->getDocument()->isDirty(), 'the buffer matches disk');

                $tui->handleInput("\x1b6");
                $this->awaitPainted($tui, $terminal, needle: 'Still odd  variable-casing'); // what the fix left
                $this->assertSame(['lint --check --format=json', 'lint --no-case-change --format=json', 'lint --check --format=json'], self::runs($project));

                $editor->handleInput("\x1a"); // ctrl+z
                $this->assertSame("\$a = 1;\n", $editor->getDocument()->getText(), 'one undo step takes it back');
            },
        ]);
    }

    public function testAFileThatDoesNotParseIsReportedAndLeftAsItIs(): void
    {
        $project = self::project("fun broken(\$a: int {\n");

        $this->runIde($project, $project->path('a.rhp'), [
            200 => function (Tui $tui, VirtualTerminal $terminal, Ide $ide) use ($project): void {
                $commands = Services::resolve($ide, CommandRegistry::class);
                $commands->run('rhp:fix');
                $this->awaitToast($ide, 'rhp: a.rhp has a syntax error, so it was not fixed');
                $this->assertSame("fun broken(\$a: int {\n", (string) \file_get_contents($project->path('a.rhp')));
                $this->assertCount(1, self::runs($project), 'only the check ran');

                $tui->handleInput("\x1b6");
                $this->awaitPainted($tui, $terminal, needle: '✗ Unexpected token  parse-error');
                $tui->handleInput("\x1b");

                // The slot is free again.
                $commands->run('rhp:lint');
                $this->awaitToast($ide, 'rhp: 1 issue in a.rhp');
            },
        ]);
    }

    public function testFixRefusesUnsavedEditsAndBothRefuseAFileThatIsNotRhp(): void
    {
        $project = self::project();

        $this->runIde($project, $project->path('a.rhp'), [
            200 => function (Tui $tui, VirtualTerminal $terminal, Ide $ide) use ($project): void {
                $commands = Services::resolve($ide, CommandRegistry::class);
                Widgets::editor($tui)->handleInput('x');
                $commands->run('rhp:fix');
                $this->awaitToast($ide, 'rhp: save a.rhp before fixing it');

                Services::resolve($ide, BufferService::class)->openFile($project->path('notes.txt'), OpenFocus::Editor);
                foreach (['rhp:fix', 'rhp:lint'] as $command) {
                    $commands->run($command);
                    $this->awaitToast($ide, 'rhp: open an RHP file first');
                }
                $this->assertSame([], self::runs($project), 'rhp never ran');
            },
        ]);
    }

    public function testARunWithNoReportSaysSoAndFreesTheSlot(): void
    {
        $project = self::project("crash\n");

        $this->runIde($project, $project->path('a.rhp'), [
            200 => function (Tui $tui, VirtualTerminal $terminal, Ide $ide) use ($project): void {
                $commands = Services::resolve($ide, CommandRegistry::class);
                $commands->run('rhp:fix');
                $this->awaitToast($ide, 'rhp: exited with code 101');

                $project->write('a.rhp', content: "crash late\n");
                $commands->run('rhp:fix');
                $this->await(static fn (): bool => 3 === \count(self::runs($project)), what: 'the check, then the fix that fails');
                $this->awaitToast($ide, 'rhp: exited with code 101');
            },
        ]);
    }

    public function testABinaryThatCannotStartSaysSoAndFreesTheSlot(): void
    {
        $project = self::project();

        $this->runIde($project, $project->path('a.rhp'), [
            200 => function (Tui $tui, VirtualTerminal $terminal, Ide $ide) use ($project): void {
                $commands = Services::resolve($ide, CommandRegistry::class);
                // Its interpreter is gone: the file is there and executable, and nothing starts.
                $project->write('rhp-stub', content: "#!/nonexistent/php\n");
                \chmod($project->path('rhp-stub'), permissions: 0o755);
                $commands->run('rhp:fix');
                $this->await(static fn (): bool => 1 === \preg_match('/rhp could not be started|rhp: exited with code/', Toasts::last($ide)), what: 'the failure to be said');
            },
        ]);
    }

    public function testASaveLintsRhpFilesAndTemplatesOnlyWhenAsked(): void
    {
        $project = self::project();

        $this->runIde($project, $project->path('a.rhp'), [
            200 => function (Tui $tui, VirtualTerminal $terminal, Ide $ide) use ($project): void {
                $commands = Services::resolve($ide, CommandRegistry::class);
                $buffers = Services::resolve($ide, BufferService::class);
                $save = static function (string $name) use ($buffers, $commands, $project, $tui): void {
                    $buffers->openFile($project->path($name), OpenFocus::Editor);
                    Widgets::editor($tui)->handleInput(' ');
                    $commands->run('save');
                };

                $save('a.rhp');
                $commands->run('rhp:toggle-auto-lint');
                $this->awaitToast($ide, 'rhp lint on save: on');
                $this->assertSame([], self::runs($project), 'off by default: the save before linted nothing');

                $save('notes.txt');
                $save('page.rade');
                $this->awaitToast($ide, 'rhp: 4 issues in page.rade');
                $this->assertCount(1, self::runs($project), 'the text file was not linted');
            },
        ]);
    }

    public function testTheLanguageServerIsStartedOnlyWhenAskedAndThenASaveLintsNothing(): void
    {
        $project = self::project(settings: ['languageServer' => true, 'autoLint' => true]);
        $server = \dirname(__DIR__, levels: 3).'/tests/Support/logging-lsp-server.php';
        $log = $project->path('lsp.log');
        $project->write('rhp-stub', "#!/bin/sh\necho \"\$1\" >> '{$project->path('rhp.log')}'\n[ \"\$1\" = lsp ] && exec '".\PHP_BINARY."' '{$server}' '{$log}'\n");
        \chmod($project->path('rhp-stub'), permissions: 0o755);

        $this->runIde($project, $project->path('a.rhp'), [
            300 => function (Tui $tui, VirtualTerminal $terminal, Ide $ide) use ($log, $project): void {
                $this->await(static fn (): bool => [] !== LspWireLog::initializeOptions($log), what: 'the server to be initialized');
                Widgets::editor($tui)->handleInput(' ');
                Services::resolve($ide, CommandRegistry::class)->run('save');
                $this->await(static fn (): bool => \str_contains((string) \file_get_contents($log), 'didSave'), what: 'the save to reach the server');
                $plugin = Probe::object(Services::resolve($ide, PluginLifecycle::class), 'plugins');
                $plugin = Probe::array($plugin, 'instances')['rhp'] ?? null;
                $this->assertIsObject($plugin);
                $this->assertFalse(Probe::get($plugin, property: 'running'), 'no lint was started beside it');
                $this->assertSame(['lsp'], self::runs($project));
            },
        ]);
    }

    public function testALanguageServerWhoseBinaryIsMissingIsNamedAsNotFound(): void
    {
        $project = self::project(settings: ['languageServer' => true, 'binary' => '']);

        $this->runIde($project, $project->path('a.rhp'), [
            300 => function (Tui $tui, VirtualTerminal $terminal): void {
                $this->awaitPainted($tui, $terminal, needle: 'rhp not found');
            },
        ]);
    }
}
