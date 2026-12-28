<?php

declare(strict_types=1);

namespace Porta\ReviewPlugin\Tests\Source;

use PHPUnit\Framework\TestCase;
use Porta\DiffPlugin\DiffDocument;
use Porta\GitPlugin\Process\GitProcessRunner;
use Porta\ReviewPlugin\Model\ChangedFile;
use Porta\ReviewPlugin\Model\Changeset;
use Porta\ReviewPlugin\Source\ViewedFiles;
use Porta\Tests\Support\GitBinary;
use Porta\Tests\Support\PumpsLoop;
use Porta\Tests\Support\TempProject;

final class ViewedFilesTest extends TestCase
{
    use GitBinary;
    use PumpsLoop;

    /** @param array<string, string> $files */
    private function repository(array $files = []): TempProject
    {
        $this->skipWithoutGit();
        $project = new TempProject($files);
        $project->initGit();

        return $project;
    }

    private function viewed(TempProject $project): ViewedFiles
    {
        $viewed = new ViewedFiles($project->dir, new GitProcessRunner($project->dir));
        $checked = false;
        $viewed->check(static function () use (&$checked): void {
            $checked = true;
        });
        $this->await(static function () use (&$checked): bool {
            return $checked;
        }, what: 'git\'s answer');

        return $viewed;
    }

    private static function file(string $path, string $fingerprint): ChangedFile
    {
        return new ChangedFile($path, 'M', DiffDocument::parse(''), $fingerprint);
    }

    public function testAMarkIsKeptUntilTheFileChangesAgain(): void
    {
        $project = $this->repository();
        $changeset = new Changeset('local', 'x', [self::file('a.php', fingerprint: '1'), self::file('9', fingerprint: '2')]);

        $this->assertTrue($this->viewed($project)->mark($changeset, $changeset->files[0], viewed: true));
        $this->assertTrue($this->viewed($project)->mark($changeset, $changeset->files[1], viewed: true));

        $viewed = $this->viewed($project);
        $this->assertSame(['a.php', '9'], $viewed->of($changeset), 'read back by another run');
        $this->assertSame(['9'], $viewed->of(new Changeset('local', 'x', [self::file('a.php', fingerprint: 'other'), self::file('9', fingerprint: '2')])), 'changed again, unread again');
        $this->assertSame([], $viewed->of(new Changeset('commit:1', 'x', $changeset->files)), 'another changeset\'s marks are its own');

        $viewed->mark($changeset, $changeset->files[0], viewed: false);
        $this->assertSame(['9'], $viewed->of($changeset));
        $viewed->mark($changeset, $changeset->files[1], viewed: false);
        $this->assertSame('[]', \file_get_contents($project->path(ViewedFiles::FILE)), 'nothing marked, nothing kept');
    }

    public function testOnlyTheLatestChangesetsAreRemembered(): void
    {
        $project = $this->repository();
        $viewed = $this->viewed($project);
        $file = self::file('a', fingerprint: '1');
        for ($i = 0; $i < 51; ++$i) {
            $viewed->mark(new Changeset('commit:'.$i, 'x', [$file]), $file, viewed: true);
        }

        $this->assertSame([], $viewed->of(new Changeset('commit:0', 'x', [$file])), 'the first is forgotten');
        $this->assertSame(['a'], $viewed->of(new Changeset('commit:1', 'x', [$file])));
        $this->assertSame(['a'], $viewed->of(new Changeset('commit:50', 'x', [$file])));
    }

    public function testAFileThatIsNotOursToReadIsNoMarksAndALinkIsNotWrittenThrough(): void
    {
        $elsewhere = new TempProject(['kept' => 'mine']);
        $project = $this->repository([ViewedFiles::FILE => '{"local": "no", "review:x": {"a": 3}}']);
        $file = self::file('a', fingerprint: '1');
        $viewed = $this->viewed($project);
        $this->assertSame([], $viewed->of(new Changeset('local', 'x', [$file])));
        $this->assertSame([], $viewed->of(new Changeset('review:x', 'x', [$file])));

        \unlink($project->path(ViewedFiles::FILE));
        \symlink($elsewhere->path('kept'), $project->path(ViewedFiles::FILE));
        $this->assertFalse($viewed->mark(new Changeset('local', 'x', [$file]), $file, viewed: true));
        $this->assertSame('mine', \file_get_contents($elsewhere->path('kept')));
    }

    /** A branch that commits its own marks would pass its changes off as read. */
    public function testMarksTheRepositoryBringsAreNeitherBelievedNorWritten(): void
    {
        $file = self::file('a', fingerprint: '1');
        $changeset = new Changeset('local', 'x', [$file]);
        foreach ([ViewedFiles::FILE, '.porta/Review-Viewed.json'] as $committed) {
            $project = $this->repository([$committed => '{"local": {"a": "1"}}']);
            $this->assertSame([], new ViewedFiles($project->dir, new GitProcessRunner($project->dir))->of($changeset), 'nor before git was asked');
            $project->git('add', '--force', $committed); // whatever this machine ignores everywhere
            $project->commitAll('marked');

            $viewed = $this->viewed($project);
            $this->assertSame([], $viewed->of($changeset), $committed);
            $this->assertFalse($viewed->mark($changeset, $file, viewed: true));
            $this->assertSame('{"local": {"a": "1"}}', \file_get_contents($project->path($committed)));

            $project->git('rm', '-q', '--cached', $committed);
            $this->assertTrue($this->viewed($project)->mark($changeset, $file, viewed: true), 'the user\'s own again');
        }
    }

    /** Tracked under another name and reached through a link, the marks are the repository's all the same. */
    public function testMarksBehindACommittedLinkAreNotBelieved(): void
    {
        $file = self::file('a', fingerprint: '1');
        $project = $this->repository(['kept/review-viewed.json' => '{"local": {"a": "1"}}']);
        \symlink('kept', $project->path('.porta'));
        $project->commitAll('marked');

        $viewed = $this->viewed($project);

        $this->assertSame([], $viewed->of(new Changeset('local', 'x', [$file])));
        $this->assertFalse($viewed->mark(new Changeset('local', 'x', [$file]), $file, viewed: true));
    }
}
