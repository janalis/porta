<?php

declare(strict_types=1);

namespace Porta\GitPlugin\Tests\Process;

use PHPUnit\Framework\TestCase;
use Porta\GitPlugin\Process\GitProcessRunner;
use Porta\GitPlugin\Process\ProcessLane;
use Porta\Support\Outcome;
use Porta\Tests\Support\PumpsLoop;
use Porta\Tests\Support\TempProject;

/** A git that never answers, as on a mount that went away: ended, and said to have failed. */
final class GitProcessRunnerTimeoutTest extends TestCase
{
    use PumpsLoop;

    public function testAGitThatHangsIsAFailedRunAfterTheTimeout(): void
    {
        $project = new TempProject(['.git/HEAD' => '', 'hang' => "#!/bin/sh\nexec sleep 6\n"]);
        \chmod($project->path('hang'), permissions: 0o755);
        $lane = new ProcessLane();
        $git = new GitProcessRunner($project->dir, $project->path('hang'), $lane, timeout: 0.2);
        $answers = [];

        $git->runStatus(['rev-parse', 'HEAD'], static function (int $code, string $out) use (&$answers): void {
            $answers['read'] = [$code, $out];
        });
        $git->runCapturing(['status'], static function (Outcome $ok) use (&$answers): void {
            $answers['captured'] = $ok;
        });
        $this->await(
            static function () use (&$answers): bool {
                return 2 === \count($answers);
            },
            timeout: 3.0,
            what: 'both to be given up on',
        );

        $this->assertSame([-1, ''], $answers['read'] ?? null);
        $this->assertSame(Outcome::Failed, $answers['captured'] ?? null);
        $this->assertSame(0, $lane->inFlight(), 'nothing is left running');
    }
}
