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
        yield 'failed, nothing said' => [2, '', '', true];
        yield 'no match, a file passed' => [2, '', "grep: ./var/cache: Permission denied\n", false];
        yield 'died at a PCRE limit' => [2, $line, "grep: ./src/B.php: exceeded PCRE's backtracking limit\n", true];
        yield 'an internal PCRE error' => [2, $line, "grep: ./src/B.php: internal PCRE error: -27\n", true];
        yield 'out of memory' => [2, $line, "grep: memory exhausted\n", true];
        yield 'a message not known' => [2, $line, "grep: stack overflow\n", true];
        yield 'a file it could not read, passed' => [2, $line, "grep: ./src/B.php: Permission denied\n", false];
        yield 'a folder macOS keeps from it, passed' => [2, $line, "grep: ./b: Operation not permitted\n", false];
        yield 'no match, a folder macOS keeps from it, passed' => [2, '', "grep: ./b: Operation not permitted\n", false];
        yield 'its walk died, as a passed file ends' => [2, $line, "grep: fts_read: Operation not permitted\n", true];
        yield 'its output died' => [2, $line, "grep: write error: Permission denied\n", true];
        yield 'its walk could not start' => [2, $line, "grep: fts_open: Operation not permitted\n", true];
        yield 'its walk died, named in full' => [2, $line, "/usr/bin/grep: fts_read: Operation not permitted\n", true];
        yield 'a passed path holding what dying says' => [2, $line, "grep: ./x: fts_read: Permission denied\n", false];
        yield 'passed, and warned' => [
            2,
            $line,
            "grep: warning: stray \\ before -\ngrep: ./d/up: warning: recursive directory loop\ngrep: ./x.sock: Operation not supported on socket\ngrep: ./out: input file is also the output\n",
            false,
        ];
        yield 'a socket named on its command line' => [2, $line, "grep: .porta/mcp.sock: No such device or address\n", false];
        yield 'warned of its options' => [2, $line, "grep: warning: GREP_OPTIONS is deprecated; please use an alias or script\n", false];
        yield 'warned of its colours' => [2, $line, "grep: warning: GREP_COLOR='1;32' is deprecated; use GREP_COLORS='mt=1;32'\n", false];
        yield 'passed, said with CRLF' => [2, $line, "grep: ./src/B.php: Permission denied\r\n", false];
        yield 'a file named warning' => [2, $line, "/usr/bin/grep: warning: exceeded PCRE's backtracking limit\n", true];
        yield 'a file it may not have passed' => [2, $line, "grep: ./var/cache/x: No such file or directory\n", true];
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

    public function testWhereTheBuiltInEngineTakesOver(): void
    {
        $died = "grep: ./B.php: exceeded PCRE's backtracking limit\n";
        $this->assertTrue(GrepExit::handsBack(true, 2, 'a:1:x', $died, hits: true), 'here, grep that stopped short');
        $this->assertFalse(GrepExit::handsBack(false, 2, 'a:1:x', $died, hits: true), "a server's lines stand");
        $this->assertFalse(GrepExit::handsBack(false, 255, 'a:1:x', '', hits: true), 'however it ended');
        $this->assertTrue(GrepExit::handsBack(false, 2, '', '', hits: false), 'a server that failed, nothing printed');
        $this->assertTrue(GrepExit::handsBack(false, -1, '', '', hits: false), 'or killed first');
        $this->assertFalse(GrepExit::handsBack(false, 1, '', '', hits: false), 'no match is an answer');
        $this->assertFalse(GrepExit::handsBack(false, 0, '', '', hits: false));
        $this->assertTrue(GrepExit::handsBack(false, 127, "Welcome\n", '', hits: false), 'no grep there, after a banner: no hit printed');
    }
}
