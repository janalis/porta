<?php

declare(strict_types=1);

namespace Porta\Tests\Unit\Console;

use PHPUnit\Framework\TestCase;
use Porta\Console\CoveragePluginsCommand;
use Porta\Tests\Support\Probe;
use Porta\Tests\Support\TempProject;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Process\Process;

/**
 * The sharded plugin coverage pass: which shards it derives, that it really
 * runs them concurrently, and what it does with one that fails or hangs.
 *
 * The shards are driven through the injected process FACTORY, so the pool —
 * the part that is new — runs for real against `php -r` stand-ins rather than
 * being mocked away.
 */
final class CoveragePluginsCommandTest extends TestCase
{
    /** A tree with two plugins: loose tests, a subdirectory, and a directory of doubles. */
    private function project(): TempProject
    {
        return new TempProject([
            'plugins/alpha/tests/FooTest.php' => "<?php\n",
            'plugins/alpha/tests/Sub/BarTest.php' => "<?php\n",
            'plugins/beta/tests/BazTest.php' => "<?php\n",
            // No *Test.php: a shard here would be an empty suite, and
            // failOnEmptyTestSuite turns that into a red gate.
            'plugins/beta/tests/Doubles/Helper.php' => "<?php\n",
        ]);
    }

    /**
     * A factory whose processes exit with $exit, recording the paths each shard
     * was given.
     *
     * @param array<string, list<string>> $seen shard report path => paths, by reference
     */
    private function spawning(array &$seen, int $exit = 0, string $script = ''): \Closure
    {
        return static function (array $paths, string $cloverPath) use (&$seen, $exit, $script): Process {
            $seen[\basename($cloverPath)] = $paths;

            return new Process([\PHP_BINARY, '-r', $script.' exit('.$exit.');']);
        };
    }

    private function tester(TempProject $project, \Closure $spawn): CommandTester
    {
        return new CommandTester(new CoveragePluginsCommand($spawn, $project->path()));
    }

    public function testItDerivesOneShardPerSubdirectoryPlusTheLooseFiles(): void
    {
        $project = $this->project();
        $seen = [];
        $tester = $this->tester($project, $this->spawning($seen));

        $status = $tester->execute(['--output-dir' => $project->path('out')]);
        $display = $tester->getDisplay();

        $this->assertSame(Command::SUCCESS, $status, $display);
        $this->assertSame(['alpha-foo.xml', 'alpha-sub-bar.xml', 'beta-baz.xml'], \array_keys($seen), 'one shard per test file, named from its path inside tests/');
        $this->assertSame([$project->path('plugins/alpha/tests/FooTest.php')], $seen['alpha-foo.xml'], 'a shard is one file, so the pass is only as slow as its slowest FILE');
        $this->assertSame([$project->path('plugins/alpha/tests/Sub/BarTest.php')], $seen['alpha-sub-bar.xml']);
        $this->assertArrayNotHasKey('beta-doubles.xml', $seen, 'a file that is not a *Test.php is not a shard');
        $this->assertStringContainsString('3 shards', $display);
        $this->assertStringContainsString('coverage:plugins: OK', $display);
    }

    public function testEveryShardWritesItsOwnReportBesideTheOthers(): void
    {
        $project = $this->project();
        $seen = [];
        $spawn = static function (array $paths, string $cloverPath) use (&$seen): Process {
            $seen[\basename($cloverPath)] = $paths;

            return new Process([\PHP_BINARY, '-r', 'file_put_contents($argv[1], "<coverage/>"); exit(0);', $cloverPath]);
        };

        $tester = $this->tester($project, $spawn);
        $tester->execute(['--output-dir' => $project->path('out')]);

        $written = \glob($project->path('out').'/*.xml');
        $this->assertSame(
            ['alpha-foo.xml', 'alpha-sub-bar.xml', 'beta-baz.xml'],
            \array_map(basename(...), \is_array($written) ? $written : []),
            'one report per shard, in one directory — which is what coverage:check grades as a union',
        );
    }

    public function testAReportLeftByAnEarlierRunIsRemovedFirst(): void
    {
        $project = $this->project();
        $project->write('out/gone.xml', content: '<coverage/>');
        $seen = [];

        $this->tester($project, $this->spawning($seen))->execute(['--output-dir' => $project->path('out')]);

        $this->assertFileDoesNotExist($project->path('out/gone.xml'), 'a shard that has been renamed away would otherwise keep voting in the union');
    }

    public function testAFailingShardFailsThePassAndIsNamed(): void
    {
        $project = $this->project();
        $seen = [];
        $tester = $this->tester($project, $this->spawning($seen, exit: 2));

        $status = $tester->execute(['--output-dir' => $project->path('out')]);
        $display = $tester->getDisplay();

        $this->assertSame(Command::FAILURE, $status);
        $this->assertStringContainsString('coverage:plugins: FAILED', $display);
        $this->assertStringContainsString('alpha-foo (exit 2)', $display, 'the shard is named, or nobody knows which file to run by hand');
    }

    /**
     * A failed shard says why under its name: its phpunit report, from the
     * first failure on, without the progress dots or the colours. A flake on
     * CI was otherwise a name and an exit code, and nothing to go on.
     */
    public function testAFailingShardSaysWhyUnderItsName(): void
    {
        $project = $this->project();
        $seen = [];
        $report = '"....F..\n\nThere was 1 failure:\n\n1) A\\BTest::testC\nFailed asserting that false is true.\n<info>said</info>\n\e[37;41mFAILURES!\e[0m\n"';
        $tester = $this->tester($project, $this->spawning($seen, exit: 1, script: 'echo '.$report.';'));

        $tester->execute(['--output-dir' => $project->path('out')]);
        $display = $tester->getDisplay();

        $this->assertStringContainsString("alpha-foo (exit 1)\n    There was 1 failure:\n    \n    1) A\\BTest::testC\n    Failed asserting that false is true.", $display);
        $this->assertStringContainsString("    FAILURES!\n", $display, 'its colours gone');
        $this->assertStringContainsString('    <info>said</info>', $display, 'as printed, not read as a style');
        $this->assertStringNotContainsString('....F..', $display, 'the dots say nothing');
    }

    /** A shard that failed on deprecations alone says them from their heading on, however many lines follow. */
    public function testAShardFailedOnDeprecationsSaysThemFromTheirHeading(): void
    {
        $project = $this->project();
        $seen = [];
        $script = 'echo "....D\n\n2 tests triggered 3 deprecations:\n\n1) A\\\\BTest::testC\n"; for ($i = 1; $i <= 40; $i++) { echo "trace $i\n"; }';
        $tester = $this->tester($project, $this->spawning($seen, exit: 1, script: $script));

        $tester->execute(['--output-dir' => $project->path('out')]);
        $display = $tester->getDisplay();

        $this->assertStringContainsString("alpha-foo (exit 1)\n    2 tests triggered 3 deprecations:\n    \n    1) A\\BTest::testC\n    trace 1\n", $display);
        $this->assertStringNotContainsString('....D', $display);
    }

    /** A shard that died before any report says its last lines: a fatal error is at the end of what it printed. */
    public function testAShardThatDiedWithNoReportSaysItsLastLines(): void
    {
        $project = $this->project();
        $seen = [];
        $script = 'for ($i = 1; $i <= 40; $i++) { echo "line $i\n"; } fwrite(STDERR, "PHP Fatal error: boom\n");';
        $tester = $this->tester($project, $this->spawning($seen, exit: 255, script: $script));

        $tester->execute(['--output-dir' => $project->path('out')]);
        $display = $tester->getDisplay();

        $this->assertStringContainsString("    line 40\n    PHP Fatal error: boom\n", $display);
        $this->assertStringContainsString('    line 12', $display, 'the last thirty lines');
        $this->assertStringNotContainsString('line 11', $display);
    }

    public function testAShardThatOutlivesItsBudgetIsKilledAndReportedAsWedged(): void
    {
        $project = $this->project();
        $seen = [];
        $tester = $this->tester($project, $this->spawning($seen, script: 'usleep(5000000);'));

        $status = $tester->execute(['--output-dir' => $project->path('out'), '--timeout' => 1]);
        $display = $tester->getDisplay();

        $this->assertSame(Command::FAILURE, $status);
        $this->assertStringContainsString(', wedged', $display, 'a hung shard holds a slot forever otherwise');
        $this->assertStringContainsString('exit '.CoveragePluginsCommand::WEDGED, $display);
    }

    public function testTheConcurrencyLimitIsReal(): void
    {
        // Each stand-in marks its own start and end in one file, so the marks
        // interleave exactly when two shards were running at once. `--processes=1`
        // must produce none of that, and the default must produce some — an
        // assertion no amount of pool bookkeeping can fake.
        $project = $this->project();
        $log = $project->path('marks.txt');
        $spawn = static fn (array $paths, string $cloverPath): Process => new Process([
            \PHP_BINARY,
            '-r',
            'file_put_contents($argv[1], "+", FILE_APPEND); usleep(200000); file_put_contents($argv[1], "-", FILE_APPEND); exit(0);',
            $log,
        ]);

        $this->tester($project, $spawn)->execute(['--output-dir' => $project->path('out'), '--processes' => 1]);
        $this->assertSame('+-+-+-', \file_get_contents($log), 'at one process the shards must not overlap');

        \unlink($log);
        // Overlapping by construction, not by a 200 ms window a loaded runner
        // can let one shard finish inside: each waits, after its start, for a
        // second start — at once when the pool runs them side by side, and
        // only past a 10 s deadline, still unpaired, when it does not.
        $paired = static fn (array $paths, string $cloverPath): Process => new Process([
            \PHP_BINARY,
            '-r',
            'file_put_contents($argv[1], "+", FILE_APPEND); for ($d = microtime(true) + 10; substr_count((string) file_get_contents($argv[1]), "+") < 2 && microtime(true) < $d;) { usleep(10000); } file_put_contents($argv[1], "-", FILE_APPEND); exit(0);',
            $log,
        ]);
        $this->tester($project, $paired)->execute(['--output-dir' => $project->path('out'), '--processes' => 3]);
        $this->assertStringContainsString('++', (string) \file_get_contents($log), 'at three processes they must');
    }

    public function testATreeWithNoPluginTestsIsInvalidInput(): void
    {
        $project = new TempProject(['plugins/alpha/src/Thing.php' => "<?php\n"]);
        $seen = [];
        $tester = $this->tester($project, $this->spawning($seen));

        $status = $tester->execute(['--output-dir' => $project->path('out')]);

        $this->assertSame(Command::INVALID, $status);
        $this->assertStringContainsString('no plugin tests found', $tester->getDisplay(), 'a pass that runs nothing must not report OK');
    }

    public function testAnUncreatableOutputDirectoryIsInvalidInput(): void
    {
        $project = $this->project();
        $seen = [];
        $tester = $this->tester($project, $this->spawning($seen));

        // A file where the directory should be: mkdir cannot win this.
        $project->write('blocked', content: '');
        $status = $tester->execute(['--output-dir' => $project->path('blocked/out')]);

        $this->assertSame(Command::INVALID, $status);
        $this->assertStringContainsString('could not create', $tester->getDisplay());
    }

    public function testTheSlowestShardIsNamedBecauseItIsTheFloor(): void
    {
        $project = $this->project();
        // beta outlives the others by construction: `sleep 2` lives two
        // seconds however loaded the machine, and `true` exits at once. PHP
        // shards could not promise it — on CI one that only touched a file
        // and exited took 3.2 s to start and stop.
        $spawn = static fn (array $paths, string $cloverPath): Process => new Process(\str_contains($cloverPath, 'beta') ? ['sleep', '2'] : ['true']);

        $tester = $this->tester($project, $spawn);
        $tester->execute(['--output-dir' => $project->path('out'), '--processes' => 3]);
        $display = $tester->getDisplay();

        $this->assertStringContainsString('the slowest was beta-baz at', $display, 'a fan-out is only as fast as its longest shard, so the report says which one that is');
    }

    public function testTheRealShardRunsPhpunitUnderPcovWithTheContainerCacheOn(): void
    {
        // The default factory is the one thing the pool never exercises, and it
        // carries three decisions: pcov's flags do not cross a process
        // boundary, the filter is the whole plugins tree (a per-plugin filter
        // would drop files no plugin's own tests load), and the container cache
        // stays on because a shard neither merges nor grades src.
        $command = new CoveragePluginsCommand();
        $spawn = Probe::get($command, property: 'spawn');
        $this->assertInstanceOf(\Closure::class, $spawn);
        $clover = 'coverage/plugins/git.xml';
        $process = $spawn(['plugins/git/tests'], $clover);
        $this->assertInstanceOf(Process::class, $process);

        $line = $process->getCommandLine();
        $this->assertStringContainsString('pcov.enabled=1', $line);
        $this->assertStringContainsString("'pcov.directory=plugins'", $line, 'pcov instruments only what the pass grades');
        $this->assertStringContainsString('vendor/bin/phpunit', $line);
        $this->assertStringContainsString("'--coverage-filter' 'plugins'", $line);
        $this->assertStringContainsString('plugins/git/tests', $line);
        $this->assertStringContainsString($clover, $line);
        $this->assertSame('on', $process->getEnv()['PORTA_CONTAINER_CACHE'] ?? null);
    }

    public function testTheLastRunsTimingsStartTheLongestShardFirst(): void
    {
        // A pool is only as fast as its tail: name order started the longest
        // shards last. A shard the last run never timed goes first, since it
        // may be the longest of all.
        $project = $this->project();
        $project->write('out/'.CoveragePluginsCommand::TIMINGS, \json_encode(['alpha-foo' => 1.0, 'beta-baz' => 30.0], flags: \JSON_THROW_ON_ERROR));
        $seen = [];

        $this->tester($project, $this->spawning($seen))->execute(['--output-dir' => $project->path('out'), '--processes' => 1]);

        $this->assertSame(['alpha-sub-bar.xml', 'beta-baz.xml', 'alpha-foo.xml'], \array_keys($seen));
    }

    public function testEveryRunLeavesItsShardTimingsForTheNext(): void
    {
        $project = $this->project();
        $project->write('out/'.CoveragePluginsCommand::TIMINGS, content: 'not json');
        $seen = [];

        $status = $this->tester($project, $this->spawning($seen))->execute(['--output-dir' => $project->path('out')]);

        $this->assertSame(Command::SUCCESS, $status, 'unreadable timings are no timings, not a failure');
        $this->assertSame(['alpha-foo.xml', 'alpha-sub-bar.xml', 'beta-baz.xml'], \array_keys($seen), 'with no timings, the order is the names\'');
        $timings = \json_decode((string) \file_get_contents($project->path('out/'.CoveragePluginsCommand::TIMINGS)), associative: true, flags: \JSON_THROW_ON_ERROR);
        $this->assertIsArray($timings);
        $this->assertEqualsCanonicalizing(['alpha-foo', 'alpha-sub-bar', 'beta-baz'], \array_keys($timings));
        $this->assertContainsOnlyFloat($timings);
    }

    public function testTwoTestFilesWithTheSameNameGetTwoShards(): void
    {
        // The shard name comes from the path inside tests/, not the basename:
        // two FooTest.php would otherwise share a report, and the second run
        // would overwrite the first while its tests quietly stopped counting.
        $project = new TempProject([
            'plugins/alpha/tests/View/FooTest.php' => "<?php\n",
            'plugins/alpha/tests/Widget/FooTest.php' => "<?php\n",
        ]);
        $seen = [];

        $this->tester($project, $this->spawning($seen))->execute(['--output-dir' => $project->path('out')]);

        $this->assertSame(['alpha-view-foo.xml', 'alpha-widget-foo.xml'], \array_keys($seen));
    }
}
