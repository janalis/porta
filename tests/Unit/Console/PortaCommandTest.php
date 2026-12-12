<?php

declare(strict_types=1);

namespace Porta\Tests\Unit\Console;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Porta\Config\WorkspaceTrust;
use Porta\Console\PortaCommand;
use Porta\Console\Workspace;
use Porta\Container\Ansi;
use Porta\Container\LspMode;
use Porta\Container\ToolMode;
use Porta\Desktop\DesktopSession;
use Porta\Install\Installation;
use Porta\Install\InstallMethod;
use Porta\Tests\Support\Presence;
use Porta\Tests\Support\Probe;
use Porta\Tests\Support\TempProject;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Tester\CommandTester;

final class PortaCommandTest extends TestCase
{
    /** @var array{0: Workspace, 1: ?string, 2: LspMode, 3: Ansi}|null captured launch arguments */
    private ?array $launched = null;

    /** What the fake IDE exits with. */
    private int $exitCode = 0;

    private function command(Presence $interactive = Presence::With, ?WorkspaceTrust $trust = null): PortaCommand
    {
        $this->launched = null;

        return new PortaCommand(
            launch: function (Workspace $workspace, ?string $lsp, LspMode $noLsp, Ansi $ansi, \Closure $onBooted): int {
                $onBooted();
                $this->launched = [$workspace, $lsp, $noLsp, $ansi];

                return $this->exitCode;
            },
            isInteractive: static fn (): bool => Presence::With === $interactive,
            trust: $trust,
        );
    }

    public function testLaunchesADirectory(): void
    {
        $project = new TempProject(['a.php' => '']);
        $tester = new CommandTester($this->command());

        $this->assertSame(Command::SUCCESS, $tester->execute(['path' => [$project->dir]]));
        [$workspace, $lsp, $noLsp] = $this->launched;
        $this->assertSame(\realpath($project->dir), $workspace->rootDir);
        $this->assertNull($workspace->initialFile);
        $this->assertNull($lsp);
        $this->assertSame(LspMode::Enabled, $noLsp);
        $this->assertSame([], $workspace->plugins);
    }

    /** --plugin turns bundled plugins on for the project it is given with — `porta assist`'s copy opens with assist so. */
    public function testPluginOptionsReachTheWorkspace(): void
    {
        $project = new TempProject(['a.php' => '']);
        $tester = new CommandTester($this->command());

        $this->assertSame(Command::SUCCESS, $tester->execute(['path' => [$project->dir], '--plugin' => ['assist', 'todo']]));
        [$workspace] = $this->launched;
        $this->assertSame(['assist', 'todo'], $workspace->plugins);
    }

    public function testTheWindowAroundALaunchReachesTheIde(): void
    {
        $project = new TempProject(['a.php' => '']);
        $desktop = null;
        $command = new PortaCommand(
            launch: static function (Workspace $workspace, ?string $lsp, LspMode $noLsp, Ansi $ansi, \Closure $onBooted, DesktopSession $session) use (&$desktop): int {
                $onBooted();
                $desktop = $session;

                return 0;
            },
            isInteractive: static fn (): bool => true,
            env: [DesktopSession::FLAG => '1', DesktopSession::TOKEN => \str_repeat('a', times: 32), DesktopSession::APPEARANCE => 'light'],
        );

        new CommandTester($command)->execute(['path' => [$project->dir]]);

        $this->assertInstanceOf(DesktopSession::class, $desktop);
        $this->assertSame('light', $desktop->appearance, 'the IDE is drawn in the window\'s look from its first frame');
    }

    public function testTheNextIdeInAWindowStartsInTheLookItLastReported(): void
    {
        $launched = new DesktopSession(active: true, token: \str_repeat('a', times: 32), appearance: 'light');
        $before = \getenv(DesktopSession::APPEARANCE);
        try {
            $next = PortaCommand::handOver($launched, 'dark');

            $this->assertSame('dark', $next->appearance, 'a project switched to in-process');
            $this->assertSame('dark', \getenv(DesktopSession::APPEARANCE), 'and a restart, a new process reading the environment');
            $this->assertSame($launched, PortaCommand::handOver($launched, null), 'nothing reported: as launched');
        } finally {
            \putenv(false === $before ? DesktopSession::APPEARANCE : DesktopSession::APPEARANCE.'='.$before);
        }
    }

    public function testTheLookTheWindowTookWhileThePickerWasUpReachesTheIde(): void
    {
        $project = new TempProject(['a.php' => '']);
        $desktop = null;
        $before = \getenv(DesktopSession::APPEARANCE);
        $command = new PortaCommand(
            launch: static function (Workspace $workspace, ?string $lsp, LspMode $noLsp, Ansi $ansi, \Closure $onBooted, DesktopSession $session) use (&$desktop): int {
                $onBooted();
                $desktop = $session;

                return 0;
            },
            isInteractive: static fn (): bool => true,
            env: [DesktopSession::FLAG => '1', DesktopSession::TOKEN => \str_repeat('a', times: 32), DesktopSession::APPEARANCE => 'light'],
            pickProject: static function () use ($project): string {
                // As the picker leaves it when the window goes dark under it.
                \putenv(DesktopSession::APPEARANCE.'=dark');

                return $project->dir;
            },
        );
        try {
            new CommandTester($command)->execute([]);
        } finally {
            \putenv(false === $before ? DesktopSession::APPEARANCE : DesktopSession::APPEARANCE.'='.$before);
        }

        $this->assertInstanceOf(DesktopSession::class, $desktop);
        $this->assertSame('dark', $desktop->appearance, 'not the launch\'s light');
    }

    public function testFileLineShorthandOpensAtLine(): void
    {
        $project = new TempProject(['composer.json' => '{}', 'src/Foo.php' => "<?php\n"]);
        $tester = new CommandTester($this->command());

        $tester->execute(['path' => [$project->path('src/Foo.php').':17']]);
        [$workspace] = $this->launched;
        $this->assertSame(\realpath($project->path('src/Foo.php')), $workspace->initialFile);
        $this->assertSame(17, $workspace->line);
    }

    public function testLineOptionOverridesShorthand(): void
    {
        $project = new TempProject(['a.php' => '']);
        $tester = new CommandTester($this->command());

        $tester->execute(['path' => [$project->path('a.php').':5'], '--line' => '99']);
        $this->assertSame(99, $this->launched[0]->line, '--line wins over file:line');
    }

    public function testTheLspOptionReachesTheLauncher(): void
    {
        $project = new TempProject(['a.php' => '']);
        $tester = new CommandTester($this->command());

        $tester->execute(['path' => [$project->dir], '--lsp' => 'my-ls --stdio']);
        [, $lsp, $mode] = $this->launched;
        $this->assertSame('my-ls --stdio', $lsp);
        $this->assertSame(LspMode::Enabled, $mode);
    }

    public function testNoLspDisablesTheLanguageServer(): void
    {
        $project = new TempProject(['a.php' => '']);
        $tester = new CommandTester($this->command());

        $tester->execute(['path' => [$project->dir], '--no-lsp' => true]);
        [, $lsp, $mode] = $this->launched;
        $this->assertNull($lsp);
        $this->assertSame(LspMode::Disabled, $mode);
    }

    public function testLspTogetherWithNoLspIsInvalid(): void
    {
        $project = new TempProject(['a.php' => '']);
        $tester = new CommandTester($this->command());

        $status = $tester->execute(['path' => [$project->dir], '--lsp' => 'my-ls', '--no-lsp' => true]);

        $this->assertSame(Command::INVALID, $status);
        $this->assertNull($this->launched, 'a contradictory invocation never launches');
        $this->assertStringContainsString('--lsp and --no-lsp contradict each other', $tester->getDisplay());
    }

    public function testANonNumericLineIsInvalid(): void
    {
        $project = new TempProject(['a.php' => '']);
        $tester = new CommandTester($this->command());

        $status = $tester->execute(['path' => [$project->path('a.php')], '--line' => 'abc']);

        $this->assertSame(Command::INVALID, $status);
        $this->assertNull($this->launched, 'the old cast silently opened line 1 instead');
        $this->assertStringContainsString('--line expects a line number, got "abc"', $tester->getDisplay());
    }

    public function testFailuresSpeakOnStderrWhenTheOutputHasOne(): void
    {
        $tester = new CommandTester($this->command());

        $status = $tester->execute(['path' => ['/does/not/exist']], ['capture_stderr_separately' => true]);

        $this->assertSame(Command::FAILURE, $status);
        $this->assertStringContainsString('no such file or directory', $tester->getErrorOutput());
        $this->assertSame('', $tester->getDisplay(), 'a piped stdout stays clean');
    }

    public function testOutputDecorationDrivesTheColorMode(): void
    {
        $project = new TempProject(['a.php' => '']);

        $tester = new CommandTester($this->command());
        $tester->execute(['path' => [$project->dir]], ['decorated' => false]);
        $this->assertSame(Ansi::Disabled, $this->launched[3], '--no-ansi (undecorated output) launches in monochrome');

        $tester = new CommandTester($this->command());
        $tester->execute(['path' => [$project->dir]], ['decorated' => true]);
        $this->assertSame(Ansi::Enabled, $this->launched[3], '--ansi (decorated output) launches in color');
    }

    public function testNonInteractiveTerminalRefusesToLaunch(): void
    {
        $project = new TempProject(['a.php' => '']);
        $tester = new CommandTester($this->command(interactive: Presence::Without));

        $this->assertSame(Command::FAILURE, $tester->execute(['path' => [$project->dir]]));
        $this->assertNull($this->launched, 'the IDE is never launched');
        $this->assertStringContainsString('an interactive terminal is required', $tester->getDisplay());
    }

    public function testMissingPathFails(): void
    {
        $tester = new CommandTester($this->command());

        $this->assertSame(Command::FAILURE, $tester->execute(['path' => ['/does/not/exist']]));
        $this->assertNull($this->launched);
        $this->assertStringContainsString('no such file or directory', $tester->getDisplay());
    }

    public function testACrashedLaunchReportsTheRemedyInsteadOfATrace(): void
    {
        $project = new TempProject(['a.php' => '']);
        $command = new PortaCommand(
            launch: static function (Workspace $workspace, ?string $lsp, LspMode $mode, Ansi $ansi, \Closure $onBooted): never {
                throw new \RuntimeException('You have requested a synthetic service ("renderer").');
            },
            isInteractive: static fn (): bool => true,
        );
        $tester = new CommandTester($command);

        $this->assertSame(Command::FAILURE, $tester->execute(['path' => [$project->dir]]));
        $this->assertStringContainsString('porta: fatal: You have requested a synthetic service', $tester->getDisplay());
        $this->assertStringContainsString('delete ~/.cache/porta', $tester->getDisplay(), 'the remedy is named, not just the failure');
        $this->assertStringNotContainsString('porta crashed', $tester->getDisplay(), 'a boot failure never falls through to the mid-session arm');
    }

    public function testACrashAfterBootBlamesTheSessionNotTheCache(): void
    {
        $project = new TempProject(['a.php' => '']);
        $command = new PortaCommand(
            launch: static function (Workspace $workspace, ?string $lsp, LspMode $mode, Ansi $ansi, \Closure $onBooted): never {
                $onBooted(); // the IDE constructed fine — the session died later
                throw new \RuntimeException('poll tick exploded');
            },
            isInteractive: static fn (): bool => true,
        );
        $tester = new CommandTester($command);

        $this->assertSame(Command::FAILURE, $tester->execute(['path' => [$project->dir]]));
        $this->assertStringContainsString('porta: fatal: poll tick exploded', $tester->getDisplay());
        $this->assertStringNotContainsString('delete ~/.cache/porta', $tester->getDisplay(), 'a mid-session crash must not send the user to delete a healthy cache');
        $this->assertStringContainsString('.porta/error.log', $tester->getDisplay());
        $this->assertStringContainsString('poll tick exploded', (string) \file_get_contents($project->dir.'/.porta/error.log'), 'the trace survives the crash');
    }

    public function testVerboseModeRethrowsForTheFullTrace(): void
    {
        $project = new TempProject(['a.php' => '']);
        $command = new PortaCommand(
            launch: static function (Workspace $workspace, ?string $lsp, LspMode $mode, Ansi $ansi, \Closure $onBooted): never {
                throw new \RuntimeException('boom');
            },
            isInteractive: static fn (): bool => true,
        );
        $tester = new CommandTester($command);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessageIsOrContains('boom');
        $tester->execute(['path' => [$project->dir]], ['verbosity' => OutputInterface::VERBOSITY_VERBOSE]);
    }

    public function testProductionDefaultsAreWiredWithoutBootingTheIde(): void
    {
        // Construct with the real defaults, then call only the interactivity
        // check — never execute(), so the real IDE launcher is not invoked.
        // Under a normal (non-TTY) test run both STDIN and STDOUT are
        // non-interactive, so the real `&&` check must return exactly false —
        // a plain assertIsBool() doesn't distinguish it from a mutated `||`
        // or a full negation, both of which would also return a bool, just
        // the wrong one.
        $command = new PortaCommand();
        $isInteractive = Probe::get($command, property: 'isInteractive');
        $this->assertFalse($isInteractive(), 'neither stream is a TTY under phpunit');
        $this->assertIsCallable(Probe::get($command, property: 'launch'));
    }

    public function testTheErrorMessageIsPrefixedWithPortaNotJustContainingTheReason(): void
    {
        $project = new TempProject(['a.php' => '']);
        $tester = new CommandTester($this->command());

        $status = $tester->execute(['path' => [$project->path('does-not-exist')]], ['capture_stderr_separately' => true]);

        $this->assertSame(Command::FAILURE, $status);
        $this->assertStringContainsString('porta: no such file or directory', $tester->getErrorOutput(), 'the prefix comes first, not appended after the reason');
    }

    public function testAZeroLineOptionClampsUpToLineOneNotZero(): void
    {
        $project = new TempProject(['a.php' => '']);
        $tester = new CommandTester($this->command());

        $tester->execute(['path' => [$project->dir], '--line' => '0']);

        $this->assertSame(1, $this->launched[0]->line, 'max(1, ...) floors at exactly 1, not 0 or 2');
    }

    /** Run $body with the working directory at $dir, as git runs its tools from the work-tree top. */
    private function inDirectory(string $dir, \Closure $body): mixed
    {
        $previous = (string) \getcwd();
        \chdir($dir);
        try {
            return $body();
        } finally {
            \chdir($previous);
        }
    }

    public function testDiffLaunchesAToolRootedWhereGitRunsIt(): void
    {
        $project = new TempProject(['composer.json' => '{}', 'a.php' => '']);
        $tester = new CommandTester($this->command());

        $status = $this->inDirectory($project->dir, static fn (): int => $tester->execute(['path' => ['/tmp/x_LOCAL_1.php', 'a.php'], '--diff' => true]));

        $this->assertSame(Command::SUCCESS, $status);
        [$workspace] = $this->launched;
        $this->assertSame(\realpath($project->dir), $workspace->rootDir, 'the work-tree top, never the temp blob\'s folder');
        $this->assertNull($workspace->initialFile);
        $this->assertSame(ToolMode::Diff, $workspace->tool?->mode);
        $this->assertSame('/tmp/x_LOCAL_1.php', $workspace->tool->paths[0], 'an absolute path is kept as it is');
        $this->assertSame(\realpath($project->dir).'/a.php', \realpath($workspace->tool->paths[1]), 'a relative one is taken from where git ran');
    }

    public function testMergeHandsGitsFourFilesOverInOrder(): void
    {
        $project = new TempProject(['m.php' => '']);
        $tester = new CommandTester($this->command());

        $this->inDirectory($project->dir, static fn (): int => $tester->execute(['path' => ['l', 'r', 'b', 'm.php'], '--merge' => true]));

        [$workspace] = $this->launched;
        $root = (string) \realpath($project->dir);
        $this->assertSame(ToolMode::Merge, $workspace->tool?->mode);
        $this->assertSame([$root.'/l', $root.'/r', $root.'/b', $root.'/m.php'], $workspace->tool->paths);
        $this->assertSame($root.'/m.php', $workspace->tool->editable());
    }

    public function testTheIdesExitCodeIsTheCommands(): void
    {
        // A merge left unresolved exits 1, which is what trustExitCode reads.
        $project = new TempProject(['m.php' => '']);
        $tester = new CommandTester($this->command());
        $this->exitCode = 1;

        $status = $this->inDirectory($project->dir, static fn (): int => $tester->execute(['path' => ['l', 'r', 'b', 'm.php'], '--merge' => true]));

        $this->assertSame(1, $status);
    }

    /** @return iterable<string, array{array<string, mixed>, string}> */
    public static function invalidLines(): iterable
    {
        yield 'diff with one file' => [['path' => ['a'], '--diff' => true], '--diff compares two files'];
        yield 'merge with three' => [['path' => ['a', 'b', 'c'], '--merge' => true], '--merge takes four files'];
        yield 'two paths to edit' => [['path' => ['a', 'b']], 'one file or directory at a time'];
        yield 'two modes' => [['path' => ['a', 'b'], '--diff' => true, '--merge' => true], '--diff, --merge, --git-setup and --self-update are separate modes'];
        yield 'setup and update at once' => [['--git-setup' => true, '--self-update' => true], '--diff, --merge, --git-setup and --self-update are separate modes'];
        yield 'an update with a path' => [['path' => ['a'], '--self-update' => true], '--git-setup and --self-update take no path'];
        yield 'setup with a path' => [['path' => ['a'], '--git-setup' => true], '--git-setup and --self-update take no path'];
        yield 'a dry run of nothing' => [['--dry-run' => true], '--dry-run only goes with --git-setup or --self-update'];
        yield 'a line in a diff' => [['path' => ['a', 'b'], '--diff' => true, '--line' => '3'], '--line opens a file for editing'];
    }

    /** @param array<string, mixed> $line */
    #[DataProvider('invalidLines')]
    public function testAnImpossibleCommandLineIsRefused(array $line, string $says): void
    {
        $tester = new CommandTester($this->command());

        $this->assertSame(Command::INVALID, $tester->execute($line));
        $this->assertNull($this->launched, 'nothing was launched');
        $this->assertStringContainsString('porta: '.$says, \preg_replace('/\s+/', replacement: ' ', subject: $tester->getDisplay()) ?? '');
    }

    public function testGitSetupDryRunPrintsTheConfigNamingThisBinary(): void
    {
        $ran = [];
        $tester = new CommandTester(new PortaCommand(git: static function (array $args) use (&$ran): array {
            $ran[] = $args;

            return [0, ''];
        }, self: '/opt/my porta/bin/porta'));

        $this->assertSame(Command::SUCCESS, $tester->execute(['--git-setup' => true, '--dry-run' => true]));

        $this->assertSame([], $ran, 'a dry run writes nothing');
        $this->assertStringContainsString("git config --global difftool.porta.cmd ''\\''/opt/my porta/bin/porta'\\'' --diff \"\$LOCAL\" \"\$REMOTE\"'", $tester->getDisplay());
        $this->assertStringContainsString("git config --global mergetool.porta.trustExitCode 'true'", $tester->getDisplay());
    }

    public function testGitSetupWritesTheGlobalConfig(): void
    {
        $ran = [];
        $tester = new CommandTester(new PortaCommand(git: static function (array $args) use (&$ran): array {
            $ran[] = $args;

            return [0, ''];
        }, self: '/usr/local/bin/porta'));

        $this->assertSame(Command::SUCCESS, $tester->execute(['--git-setup' => true]));

        $this->assertSame(
            [
                ['config', '--global', 'difftool.porta.cmd',            "'/usr/local/bin/porta' --diff \"\$LOCAL\" \"\$REMOTE\""],
                ['config', '--global', 'mergetool.porta.cmd',           "'/usr/local/bin/porta' --merge \"\$LOCAL\" \"\$REMOTE\" \"\$BASE\" \"\$MERGED\""],
                ['config', '--global', 'mergetool.porta.trustExitCode', 'true'],
                ['config', '--global', 'diff.tool',                     'porta'],
                ['config', '--global', 'merge.tool',                    'porta'],
            ],
            $ran,
        );
        $this->assertStringContainsString('git difftool', $tester->getDisplay());
    }

    public function testGitSetupStopsAtTheFirstWriteThatFails(): void
    {
        $ran = 0;
        $tester = new CommandTester(new PortaCommand(git: static function (array $args) use (&$ran): array {
            ++$ran;

            return [1 === $ran ? 0 : 255, ''];
        }));

        $this->assertSame(Command::FAILURE, $tester->execute(['--git-setup' => true]));
        $this->assertSame(2, $ran, 'nothing after the failed key is tried');
        $this->assertStringContainsString('could not write mergetool.porta.cmd', $tester->getDisplay());
    }

    /**
     * A command whose --self-update talks to a scripted `curl`: the API says
     * $latest, and serves the two assets it lists. It runs as the phar $phar,
     * or as $installation says; brew and composer are $manager, which answers
     * an exit code (they are not run when there is none).
     *
     * @param (\Closure(list<string>): int)|null $manager
     */
    private function updater(string $version, string $latest, ?string $phar, int $newPharRuns = 0, ?Installation $installation = null, ?\Closure $manager = null): PortaCommand
    {
        return new PortaCommand(
            process: static function (array $command, ?string $stdin = null) use ($latest, $newPharRuns, $manager): array {
                if (\in_array($command[0], ['brew', 'composer'], strict: true)) {
                    return [null === $manager ? 127 : $manager($command), ''];
                }
                $url = (string) \end($command);
                $out = 'curl' === $command[0] ? \array_search('-o', $command, strict: true) : false;
                if (false !== $out && \str_starts_with($command[$out + 1], '/')) {
                    $file = $command[$out + 1];
                    \file_put_contents($file, \str_ends_with($file, '.sha256') ? \hash('sha256', data: 'NEW')."  porta.phar\n" : 'NEW');
                }

                return match (true) {
                    \str_ends_with($url, '/releases/latest') => [0, (string) \json_encode(['tag_name' => $latest], \JSON_THROW_ON_ERROR)],
                    \str_contains($url, '/releases/tags/') => [
                        0,
                        (string) \json_encode(['assets' => [['name' => 'porta.phar', 'url' => 'https://api/1'], ['name' => 'porta.phar.sha256', 'url' => 'https://api/2']]], \JSON_THROW_ON_ERROR),
                    ],
                    'curl' === $command[0] => [0, ''],
                    default => [$newPharRuns, ''],
                };
            },
            version: $version,
            phar: $phar ?? '',
            installation: $installation,
        );
    }

    public function testSelfUpdateReplacesTheRunningPharWithANewerRelease(): void
    {
        $dir = new TempProject(['porta.phar' => 'OLD']);
        $tester = new CommandTester($this->updater('v1.2.0', latest: 'v1.3.0', phar: $dir->path('porta.phar')));

        $this->assertSame(Command::SUCCESS, $tester->execute(['--self-update' => true]));

        $this->assertStringContainsString('porta updated: v1.2.0 → v1.3.0', $tester->getDisplay());
        $this->assertSame('NEW', \file_get_contents($dir->path('porta.phar')));
    }

    public function testAPharReachedThroughALinkIsReplacedWhereItLivesAndTheLinkKept(): void
    {
        $dir = new TempProject(['Downloads/porta.phar' => 'OLD']);
        \mkdir($dir->path('bin'));
        \symlink($dir->path('Downloads/porta.phar'), $dir->path('bin/porta'));
        $tester = new CommandTester($this->updater('v1.2.0', latest: 'v1.3.0', phar: $dir->path('bin/porta')));

        $this->assertSame(Command::SUCCESS, $tester->execute(['--self-update' => true]));

        $this->assertTrue(\is_link($dir->path('bin/porta')), 'the link is still a link');
        $this->assertSame('NEW', \file_get_contents($dir->path('Downloads/porta.phar')));
    }

    public function testSelfUpdateDryRunOnlySaysWhatIsThere(): void
    {
        $dir = new TempProject(['porta.phar' => 'OLD']);
        $tester = new CommandTester($this->updater('v1.2.0', latest: 'v1.3.0', phar: $dir->path('porta.phar')));

        $this->assertSame(Command::SUCCESS, $tester->execute(['--self-update' => true, '--dry-run' => true]));

        $this->assertStringContainsString('porta v1.2.0 can be updated to v1.3.0', $tester->getDisplay());
        $this->assertSame('OLD', \file_get_contents($dir->path('porta.phar')));
    }

    public function testSelfUpdateOfTheLatestReleaseChangesNothing(): void
    {
        $dir = new TempProject(['porta.phar' => 'OLD']);
        $tester = new CommandTester($this->updater('v1.3.0', latest: 'v1.3.0', phar: $dir->path('porta.phar')));

        $this->assertSame(Command::SUCCESS, $tester->execute(['--self-update' => true]));

        $this->assertStringContainsString('porta v1.3.0 is up to date', $tester->getDisplay());
        $this->assertSame('OLD', \file_get_contents($dir->path('porta.phar')));
    }

    public function testAFailedSelfUpdateSaysWhyAndFails(): void
    {
        $dir = new TempProject(['porta.phar' => 'OLD']);
        $tester = new CommandTester($this->updater('v1.2.0', latest: 'v1.3.0', phar: $dir->path('porta.phar'), newPharRuns: 1));

        $this->assertSame(Command::FAILURE, $tester->execute(['--self-update' => true]));

        $this->assertStringContainsString('porta: self-update: the downloaded phar does not run here', \preg_replace('/\s+/', replacement: ' ', subject: $tester->getDisplay()) ?? '');
        $this->assertSame('OLD', \file_get_contents($dir->path('porta.phar')));
    }

    /** A Homebrew install: the Cellar's 1.2.0 phar behind brew's `bin/porta` link. */
    private static function cellar(): TempProject
    {
        $brew = new TempProject(['Cellar/porta/1.2.0/bin/porta' => 'OLD', 'Cellar/porta/1.3.0/bin/porta' => 'NEW']);
        \mkdir($brew->path('bin'));
        \symlink($brew->path('Cellar/porta/1.2.0/bin/porta'), $brew->path('bin/porta'));

        return $brew;
    }

    public function testAHomebrewPharIsUpgradedByBrewNeverSwappedBehindItsBack(): void
    {
        $brew = self::cellar();
        $ran = [];
        $tester = new CommandTester($this->updater('v1.2.0', latest: 'v1.3.0', phar: $brew->path('bin/porta'), manager: static function (array $command) use ($brew, &$ran): int {
            $ran[] = \implode(' ', $command);
            \unlink($brew->path('bin/porta'));
            \symlink($brew->path('Cellar/porta/1.3.0/bin/porta'), $brew->path('bin/porta'));

            return 0;
        }));

        $this->assertSame(Command::SUCCESS, $tester->execute(['--self-update' => true]));

        $this->assertSame(['brew upgrade janalis/tap/porta'], $ran);
        $this->assertStringContainsString('porta updated: v1.2.0 → v1.3.0', $tester->getDisplay());
        $this->assertSame('OLD', \file_get_contents($brew->path('Cellar/porta/1.2.0/bin/porta')), 'the file is brew\'s, left alone');
        $this->assertTrue(\is_link($brew->path('bin/porta')));
    }

    public function testABrewUpgradeThatChangedNothingIsNotReportedAsAnUpdate(): void
    {
        $brew = self::cellar();
        $tester = new CommandTester($this->updater('v1.2.0', latest: 'v1.3.0', phar: $brew->path('bin/porta'), manager: static fn (): int => 0));

        $this->assertSame(Command::FAILURE, $tester->execute(['--self-update' => true]));

        $said = \preg_replace('/\s+/', replacement: ' ', subject: $tester->getDisplay()) ?? '';
        $this->assertStringContainsString('`brew upgrade janalis/tap/porta` left porta as it was, though v1.3.0 is out — it may not have reached the Homebrew tap yet', $said);
        $this->assertStringNotContainsString('porta updated', $said);
    }

    public function testADryRunOfAHomebrewInstallRunsNothing(): void
    {
        $brew = self::cellar();
        $tester = new CommandTester($this->updater('v1.2.0', latest: 'v1.3.0', phar: $brew->path('bin/porta'), manager: function (): int {
            $this->fail('brew ran on a dry run');
        }));

        $this->assertSame(Command::SUCCESS, $tester->execute(['--self-update' => true, '--dry-run' => true]));
        $this->assertStringContainsString('porta v1.2.0 can be updated to v1.3.0', $tester->getDisplay());
    }

    public function testAGlobalComposerInstallIsUpdatedByComposer(): void
    {
        $home = new TempProject(['vendor/composer/installed.php' => '<?php return [1];']);
        $ran = [];
        $tester = new CommandTester($this->updater(
            'v1.2.0',
            latest: 'v1.3.0',
            phar: null,
            installation: new Installation(InstallMethod::ComposerGlobal, $home->dir),
            manager: static function (array $command) use ($home, &$ran): int {
                $ran[] = \implode(' ', $command);
                $home->write('vendor/composer/installed.php', content: '<?php return [2];');

                return 0;
            },
        ));

        $this->assertSame(Command::SUCCESS, $tester->execute(['--self-update' => true]));

        $this->assertSame(['composer global update janalis/porta --no-interaction'], $ran);
        $this->assertStringContainsString('porta updated: v1.2.0 → v1.3.0', $tester->getDisplay());
    }

    public function testAFailedComposerUpdateSaysWhatFailed(): void
    {
        $tester = new CommandTester($this->updater('v1.2.0', latest: 'v1.3.0', phar: null, installation: new Installation(InstallMethod::ComposerGlobal, '/nowhere'), manager: static fn (): int => 2));

        $this->assertSame(Command::FAILURE, $tester->execute(['--self-update' => true]));

        $this->assertStringContainsString(
            'porta: self-update: `composer global update janalis/porta --no-interaction` failed (exit 2); run it yourself to see why.',
            \preg_replace('/\s+/', replacement: ' ', subject: $tester->getDisplay()) ?? '',
        );
    }

    public function testACheckoutIsToldHowAndNothingRuns(): void
    {
        // No phar and no installation handed in: this very checkout is read.
        $tester = new CommandTester($this->updater('0.1.0', latest: 'v1.3.0', phar: null, manager: function (): int {
            $this->fail('a checkout is never updated for its user');
        }));

        $this->assertSame(Command::FAILURE, $tester->execute(['--self-update' => true]));

        $checkout = (string) \realpath(\dirname(__DIR__, levels: 3));
        $said = \preg_replace('/\s+/', replacement: ' ', subject: $tester->getDisplay()) ?? '';
        $this->assertStringContainsString('porta 0.1.0 can be updated to v1.3.0.', $said);
        $this->assertStringContainsString(\sprintf('This porta is the git checkout at %1$s: update it with `git -C %1$s pull --ff-only && composer install --working-dir=%1$s`.', $checkout), $said);
    }

    public function testAProjectsDependencyIsToldHowOnADryRunWithoutFailing(): void
    {
        $tester = new CommandTester($this->updater('0.1.0', latest: 'v1.3.0', phar: null, installation: new Installation(InstallMethod::ComposerProject, '/work/app')));

        $this->assertSame(Command::SUCCESS, $tester->execute(['--self-update' => true, '--dry-run' => true]));
        $this->assertStringContainsString('This porta is a dependency of the project at /work/app: update it with `composer update janalis/porta --working-dir=/work/app`.', $tester->getDisplay());
    }

    public function testACurrentCheckoutHasNothingToBeToldAbout(): void
    {
        $tester = new CommandTester($this->updater('v1.3.0', latest: 'v1.3.0', phar: null, installation: new Installation(InstallMethod::Checkout, '/work/porta')));

        $this->assertSame(Command::SUCCESS, $tester->execute(['--self-update' => true]));
        $this->assertStringContainsString('porta v1.3.0 is up to date', $tester->getDisplay());
        $this->assertStringNotContainsString('update it with', $tester->getDisplay());
    }

    /** @return iterable<string, array{string, bool}> */
    public static function trustAnswers(): iterable
    {
        yield 'yes' => ['y', true];
        yield 'a stray Enter' => ['', false];
        yield 'no' => ['n', false];
    }

    /**
     * A project never answered for is asked about before the IDE takes the
     * terminal — and the answer is kept either way.
     */
    #[DataProvider('trustAnswers')]
    public function testAProjectNeverAnsweredForIsAskedAboutBeforeLaunch(string $answer, bool $trusted): void
    {
        $home = new TempProject();
        $trust = new WorkspaceTrust($home->dir);
        $project = new TempProject(['.porta.json' => '{}']);
        $tester = new CommandTester($this->command(trust: $trust));
        $tester->setInputs([$answer]);

        $this->assertSame(Command::SUCCESS, $tester->execute(['path' => [$project->dir]]));
        $this->assertStringContainsString('Trust this project?', $tester->getDisplay());
        $this->assertStringContainsString('can run code of its own', $tester->getDisplay(), 'what is being asked, said first');
        $this->assertStringContainsString('opens restricted', $tester->getDisplay());
        $this->assertNotNull($this->launched, 'launched either way');
        $this->assertSame($trusted, $trust->isTrusted($project->dir));
        $this->assertFalse($trust->shouldAsk($project->dir), 'answered: not asked again');
    }

    public function testAnAnswerThatCannotBeKeptSaysSoAndStillLaunches(): void
    {
        $project = new TempProject(['.porta.json' => '{}']);
        $tester = new CommandTester($this->command(trust: new WorkspaceTrust('/dev/null')));
        $tester->setInputs(['y']);

        $tester->execute(['path' => [$project->dir]]);

        $this->assertStringContainsString('could not save the answer', $tester->getDisplay());
        $this->assertNotNull($this->launched);
    }

    public function testAGitToolLaunchNeverAsks(): void
    {
        $project = new TempProject(['.porta.json' => '{}', 'a.php' => '']);
        $home = new TempProject();
        $tester = new CommandTester($this->command(trust: new WorkspaceTrust($home->dir)));

        $this->inDirectory($project->dir, static fn (): int => $tester->execute(['path' => ['/tmp/x_LOCAL_1.php', 'a.php'], '--diff' => true]));

        $this->assertStringNotContainsString('Trust this project?', $tester->getDisplay());
        $this->assertNotNull($this->launched);
    }

    /** A remote project's cache: no language server and no tool runs there, trusted or not. */
    public function testARemoteProjectsCacheIsNotAskedAbout(): void
    {
        $cache = new TempProject(['.porta/remote.json' => '{"url": "ftp://me@example.org/site"}', 'a.php' => '']);
        $home = new TempProject();
        $trust = new WorkspaceTrust($home->dir);
        $tester = new CommandTester($this->command(trust: $trust));

        $tester->execute(['path' => [$cache->dir]]);

        $this->assertStringNotContainsString('Trust this project?', $tester->getDisplay());
        $this->assertNotNull($this->launched);
        $this->assertTrue($trust->shouldAsk($cache->dir), 'nothing answered on its behalf either');
    }

    /** @param (\Closure(): ?string) $pick */
    private function desktopCommand(\Closure $pick, bool $interactive = true): PortaCommand
    {
        return new PortaCommand(
            launch: function (Workspace $workspace, ?string $lsp, LspMode $noLsp, Ansi $ansi, \Closure $onBooted): int {
                $onBooted();
                $this->launched = [$workspace, $lsp, $noLsp, $ansi];

                return 0;
            },
            isInteractive: static fn (): bool => $interactive,
            env: ['PORTA_DESKTOP' => '1', 'PORTA_DESKTOP_TOKEN' => \str_repeat('a', times: 32)],
            pickProject: $pick,
        );
    }

    public function testAnIconClickOpensWhatThePickerChose(): void
    {
        $project = new TempProject(['a.php' => '']);
        $this->launched = null;

        $tester = new CommandTester($this->desktopCommand(static fn (): string => $project->dir));

        $this->assertSame(Command::SUCCESS, $tester->execute([]));
        $this->assertSame(\realpath($project->dir), $this->launched[0]->rootDir ?? null);
    }

    public function testLeavingThePickerOpensNothing(): void
    {
        $this->launched = null;

        $tester = new CommandTester($this->desktopCommand(static fn (): ?string => null));

        $this->assertSame(Command::SUCCESS, $tester->execute([]));
        $this->assertNull($this->launched);
    }

    public function testAPathGivenToTheDesktopApplicationIsNotAskedAbout(): void
    {
        $project = new TempProject(['a.php' => '']);
        $asked = false;
        $command = $this->desktopCommand(static function () use (&$asked): ?string {
            $asked = true;

            return null;
        });

        new CommandTester($command)->execute(['path' => [$project->dir]]);

        $this->assertFalse($asked);
    }

    public function testATerminalLaunchIsNeverAskedWhatToOpen(): void
    {
        $project = new TempProject(['a.php' => '']);
        $cwd = (string) \getcwd();
        \chdir($project->dir);
        $asked = false;
        try {
            $command = new PortaCommand(
                launch: static fn (): int => 0,
                isInteractive: static fn (): bool => true,
                pickProject: static function () use (&$asked): ?string {
                    $asked = true;

                    return null;
                },
            );
            new CommandTester($command)->execute([]);
        } finally {
            \chdir($cwd);
        }

        $this->assertFalse($asked);
    }

    public function testTheDesktopApplicationUpdatesThroughItsPackage(): void
    {
        $bundle = new TempProject(['runtime/porta.phar' => 'OLD', 'runtime/desktop-package' => "porta-desktop-linux-x86_64.tar.gz\n"]);
        $tester = new CommandTester($this->updater('v1.2.0', latest: 'v1.3.0', phar: null, installation: new Installation(InstallMethod::Desktop, $bundle->path('runtime/porta.phar'))));

        $this->assertSame(Command::FAILURE, $tester->execute(['--self-update' => true]));
        $this->assertStringContainsString('has no porta-desktop-linux-x86_64.tar.gz', $tester->getDisplay(), 'the package it came as is what it asks for');
        $this->assertSame('OLD', \file_get_contents($bundle->path('runtime/porta.phar')));
    }

    public function testADesktopBuildThatNamesNoPackageIsSentToTheReleases(): void
    {
        $bundle = new TempProject(['runtime/porta.phar' => 'OLD']);
        $tester = new CommandTester($this->updater('v1.2.0', latest: 'v1.3.0', phar: null, installation: new Installation(InstallMethod::Desktop, $bundle->path('runtime/porta.phar'))));

        $this->assertSame(Command::FAILURE, $tester->execute(['--self-update' => true]));
        $this->assertStringContainsString('download the new version from '.Installation::RELEASES, $tester->getDisplay());
    }

    public function testTheDesktopApplicationCanBeUpdated(): void
    {
        $tester = new CommandTester($this->updater('v1.2.0', latest: 'v1.3.0', phar: null, installation: new Installation(InstallMethod::Desktop, '/Applications/Porta.app/porta.phar')));

        $this->assertSame(Command::SUCCESS, $tester->execute(['--self-update' => true, '--dry-run' => true]));
        $this->assertStringContainsString('porta v1.2.0 can be updated to v1.3.0.', $tester->getDisplay());
    }
}
