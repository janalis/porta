<?php

declare(strict_types=1);

namespace Porta\Tests\Unit\Support;

use PHPUnit\Framework\TestCase;
use Porta\Support\JsonFile;
use Porta\Tests\Support\TempProject;
use Symfony\Component\Filesystem\Filesystem;

final class JsonFileTest extends TestCase
{
    public function testReadsValidJsonObject(): void
    {
        $project = new TempProject(['data.json' => '{"a": 1, "b": [2, 3]}']);

        $this->assertSame(['a' => 1, 'b' => [2, 3]], JsonFile::read($project->dir.'/data.json'));
    }

    public function testMissingFileReturnsNull(): void
    {
        $this->assertNull(JsonFile::read('/no/such/file.json'));
    }

    public function testMalformedJsonReturnsNull(): void
    {
        $project = new TempProject(['bad.json' => '{not valid']);

        $this->assertNull(JsonFile::read($project->dir.'/bad.json'));
    }

    public function testAnEditableWriteKeepsNestedEmptyObjects(): void
    {
        $project = new TempProject(['c.json' => '{"a": {"b": {}, "c": []}, "d": [{}]}']);
        $path = $project->path('c.json');

        $this->assertTrue(JsonFile::writeEditable(new Filesystem(), $path, ['a' => ['b' => [], 'c' => []], 'd' => [[]], 'new' => []]));

        $this->assertSame('{"a":{"b":{},"c":[]},"d":[{}],"new":[]}', \json_encode(
            \json_decode((string) \file_get_contents($path), associative: false, flags: \JSON_THROW_ON_ERROR),
            \JSON_THROW_ON_ERROR,
        ));
        $this->assertStringStartsWith("{\n    \"a\"", (string) \file_get_contents($path), 'four spaces, the file had no indent of its own');
    }

    public function testAnEditableWriteOverMalformedJsonStillWrites(): void
    {
        $project = new TempProject(['c.json' => "{\n\t\"x\": oops"]);

        $this->assertTrue(JsonFile::writeEditable(new Filesystem(), $project->path('c.json'), ['x' => ['y' => 1]]));

        $this->assertSame("{\n\t\"x\": {\n\t\t\"y\": 1\n\t}\n}\n", \file_get_contents($project->path('c.json')), 'the tab indent read from what was there');
    }

    public function testScalarJsonIsNotAnArrayReturnsNull(): void
    {
        $project = new TempProject(['scalar.json' => '42']);

        $this->assertNull(JsonFile::read($project->dir.'/scalar.json'));
    }

    /**
     * A project folder moved or deleted while the IDE has it open is not made
     * again by the next save of a file of Porta's own: the layout written as a
     * pane was dragged left a folder holding only `.porta/layout.json` where
     * the project had been.
     */
    public function testAWriteInAProjectThatIsGoneMakesNothing(): void
    {
        $project = new TempProject();
        $root = $project->path('moved');
        \mkdir($root);
        $this->assertTrue(JsonFile::writeInProject(new Filesystem(), $root, $root.'/.porta/layout.json', ['a' => 1]), 'written while the project is there');
        new Filesystem()->remove($root);

        $this->assertFalse(JsonFile::writeInProject(new Filesystem(), $root, $root.'/.porta/layout.json', ['a' => 2]));
        $this->assertDirectoryDoesNotExist($root);
    }

    /**
     * A file saved with a UTF-8 byte-order mark — some Windows editors add one —
     * read as invalid JSON: every setting in a `.porta.json` ignored, and Porta's
     * own editor hides the mark, so the file looked valid and could not be fixed
     * there. The mark is not part of the JSON.
     */
    public function testAByteOrderMarkIsNotPartOfTheJson(): void
    {
        $project = new TempProject(['marked.json' => "\u{FEFF}{\"theme\": \"tempest\"}"]);

        $this->assertSame(['theme' => 'tempest'], JsonFile::read($project->path('marked.json')));
    }

    /**
     * Lines added, a line at a time, and written whole — never through a
     * link in the project, which would write where it points; nor into a
     * project that is gone. Read back, a line that does not decode is none.
     */
    public function testLinesAreAddedAndWrittenInTheProjectOnly(): void
    {
        $project = new TempProject();
        $outside = new TempProject();
        $fs = new Filesystem();
        $file = $project->path('.porta/log.json');

        $this->assertTrue(JsonFile::appendInProject($fs, $project->dir, $file, [['a' => 1]]));
        $this->assertTrue(JsonFile::appendInProject($fs, $project->dir, $file, [['b' => 'x/y']]));
        \file_put_contents($file, data: "cut sho\n", flags: \FILE_APPEND);
        $this->assertSame([['a' => 1], ['b' => 'x/y']], JsonFile::readLines($file));
        $this->assertTrue(JsonFile::writeLinesInProject($fs, $project->dir, $file, [['c' => 2]]));
        $this->assertSame([['c' => 2]], JsonFile::readLines($file));
        $this->assertFalse(JsonFile::appendInProject($fs, $project->dir, $file, [['bad' => "caf\xe9"]]), 'what JSON cannot hold');
        $this->assertTrue(JsonFile::writeLinesInProject($fs, $project->dir, $file, []));
        $this->assertFileDoesNotExist($file, 'none: no file');

        \mkdir($file);
        $this->assertFalse(JsonFile::appendInProject($fs, $project->dir, $file, [['a' => 1]]), 'refused: false, and no warning');
        \file_put_contents($project->path('.porta/locked.json'), data: '{"a": 1}');
        \chmod($project->path('.porta/locked.json'), permissions: 0o000);
        $this->assertSame([], JsonFile::readLines($project->path('.porta/locked.json')), 'unreadable: none, and no warning');
        $fs->remove($project->path('.porta'));
        \symlink($outside->dir, $project->path('.porta'));
        $this->assertFalse(JsonFile::appendInProject($fs, $project->dir, $file, [['a' => 1]]));
        $this->assertFalse(JsonFile::writeLinesInProject($fs, $project->dir, $file, [['a' => 1]]));
        $this->assertSame([], \array_values(\array_diff((array) \scandir($outside->dir), ['.', '..'])), 'nothing written where the link points');
        $this->assertFalse(JsonFile::appendInProject($fs, $project->path('gone'), $project->path('gone/.porta/log.json'), [['a' => 1]]));
        $this->assertDirectoryDoesNotExist($project->path('gone'));
    }
}
