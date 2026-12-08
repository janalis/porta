<?php

declare(strict_types=1);

namespace Porta\Tests\Unit\Search;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Porta\Search\GrepExit;

/** What grep's exit says of the lines it printed. */
final class GrepExitTest extends TestCase
{
    /** @return iterable<string, array{int, string, string, bool}> */
    public static function exits(): iterable
    {
        $line = "./src/A.php:1:tok\n";

        yield 'no match' => [1, '', '', false];
        yield 'matched' => [0, $line, '', false];
        yield 'failed, nothing printed' => [2, '', 'grep: bad', true];
        yield 'died at a PCRE limit' => [2, $line, "grep: ./src/B.php: exceeded PCRE's backtracking limit\n", true];
        yield 'an internal PCRE error' => [2, $line, "grep: ./src/B.php: internal PCRE error: -27\n", true];
        yield 'out of memory' => [2, $line, "grep: memory exhausted\n", true];
        yield 'a message not known' => [2, $line, "grep: stack overflow\n", true];
        yield 'a file it could not read, passed' => [2, $line, "grep: ./src/B.php: Permission denied\n", false];
        yield 'passed, and warned' => [2, $line, "grep: warning: stray \\ before -\ngrep: ./src/B.php: Input/output error\ngrep: ./out: input file is also the output\n", false];
        yield 'a path naming what passes' => [2, $line, "grep: ./Permission denied: exceeded PCRE's heap limit\n", true];
        yield 'died after an unreadable file' => [2, $line, "grep: ./src/C.php: Permission denied\ngrep: ./src/D.php: exhausted PCRE JIT stack\n", true];
        yield 'killed' => [-1, $line, '', true];
        yield 'an ssh that dropped' => [255, $line, '', true];
        yield 'a binary that cannot run' => [126, '', '', true];
    }

    #[DataProvider('exits')]
    public function testWhatGrepsExitSaysOfItsLines(int $code, string $out, string $errors, bool $short): void
    {
        $this->assertSame($short, GrepExit::stoppedShort($code, $out, $errors));
    }

    public function testGrepDiedUnlessItSaysItPassedAFile(): void
    {
        $this->assertFalse(GrepExit::died(''));
        $this->assertFalse(GrepExit::died("\n"), 'nothing said');
        $this->assertTrue(GrepExit::died("grep: malloc: Cannot allocate memory\n"));
    }
}
