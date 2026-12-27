<?php

declare(strict_types=1);

namespace Porta\ReviewPlugin\Tests\Source;

use PHPUnit\Framework\TestCase;
use Porta\DiffPlugin\DiffDocument;
use Porta\ReviewPlugin\Model\ChangedFile;
use Porta\ReviewPlugin\Model\Changeset;
use Porta\ReviewPlugin\Source\ViewedFiles;
use Porta\Tests\Support\TempProject;

final class ViewedFilesTest extends TestCase
{
    private static function file(string $path, string $fingerprint): ChangedFile
    {
        return new ChangedFile($path, 'M', DiffDocument::parse(''), $fingerprint);
    }

    public function testAMarkIsKeptUntilTheFileChangesAgain(): void
    {
        $project = new TempProject();
        $changeset = new Changeset('local', 'x', [self::file('a.php', fingerprint: '1'), self::file('9', fingerprint: '2')]);

        $this->assertTrue(new ViewedFiles($project->dir)->mark($changeset, $changeset->files[0], viewed: true));
        $this->assertTrue(new ViewedFiles($project->dir)->mark($changeset, $changeset->files[1], viewed: true));

        $viewed = new ViewedFiles($project->dir);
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
        $project = new TempProject();
        $viewed = new ViewedFiles($project->dir);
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
        $project = new TempProject([ViewedFiles::FILE => '{"local": "no", "review:x": {"a": 3}}']);
        $file = self::file('a', fingerprint: '1');
        $viewed = new ViewedFiles($project->dir);
        $this->assertSame([], $viewed->of(new Changeset('local', 'x', [$file])));
        $this->assertSame([], $viewed->of(new Changeset('review:x', 'x', [$file])));

        \unlink($project->path(ViewedFiles::FILE));
        \symlink($elsewhere->path('kept'), $project->path(ViewedFiles::FILE));
        $this->assertFalse($viewed->mark(new Changeset('local', 'x', [$file]), $file, viewed: true));
        $this->assertSame('mine', \file_get_contents($elsewhere->path('kept')));
    }
}
