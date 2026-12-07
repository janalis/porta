<?php

declare(strict_types=1);

namespace Porta\Tests\Unit\Search;

use PHPUnit\Framework\TestCase;
use Porta\Search\ProjectSearch;
use Porta\Search\SearchOptions;

/** What a project replace writes: the matches the search listed, each rewritten where it stands. */
final class ProjectSearchReplaceTest extends TestCase
{
    /** A CRLF line's CR is its ending, not its text: `foo$` spans and replaces `foo`, and the CR stays. */
    public function testALineEndingIsNoText(): void
    {
        $search = new ProjectSearch('/tmp');
        $regex = new SearchOptions(regex: true, caseSensitive: true);
        $this->assertSame([['start' => 2, 'length' => 3]], $search->matchSpans("b foo\r", 'foo$', $regex));
        $this->assertSame("b X\r", $search->replaceSpans("b foo\r", [['start' => 2, 'length' => 3]], 'foo$', 'X', $regex, "\r\n"));
        $this->assertSame("b X\r", $search->applyReplacement("b foo\r", 'foo$', 'X', $regex, "\r\n"), 'a line is handed with its file\'s ending, its CR split off');
        $this->assertSame('X', $search->applyReplacement("x\nfoo\r", "x\nfoo\\r", 'X', $regex), 'a typed-break query is handed the whole file, whose last CR is text: even with no LF after it');
        $this->assertSame('X', $search->applyReplacement("a\rb\r", 'a\\rb\\r', 'X', $regex), 'a CR-only file, handed whole, keeps its last CR as text');
    }

    /** A multi-line replacement goes into a CRLF file with CRLF breaks, not mixed endings. */
    public function testAMultilineReplacementTakesTheFilesLineEnding(): void
    {
        $search = new ProjectSearch('/p');

        $this->assertSame("a\r\nX\r\nY\r\nc\r\n", $search->applyReplacement("a\r\nb\r\nc\r\n", query: "\nb\n", replacement: "\nX\nY\n", options: new SearchOptions()));
        $this->assertSame("a\nX\nY\nc\n", $search->applyReplacement("a\nb\nc\n", query: "\nb\n", replacement: "\nX\nY\n", options: new SearchOptions()), 'an LF file stays LF');
        $this->assertSame("a\rX\rY\rc\r", $search->applyReplacement("a\rb\rc\r", query: "\rb\r", replacement: "\nX\nY\n", options: new SearchOptions()), 'and a CR file, CR');
    }

    public function testApplyReplacement(): void
    {
        $search = new ProjectSearch('/tmp');

        // Fixed, literal replacement: $ and \ in the replacement stay literal.
        $this->assertSame(
            'take $5.00',
            $search->applyReplacement('take 5 bucks', query: '5 bucks', replacement: '$5.00', options: new SearchOptions()),
        );
        // Case-insensitive fixed: both casings are replaced.
        $this->assertSame('x x', $search->applyReplacement('ab AB', query: 'ab', replacement: 'x', options: new SearchOptions()));
        // Whole-word fixed: the standalone X is replaced, "Xy" is not.
        $this->assertSame('a Y b Xy', $search->applyReplacement('a X b Xy', query: 'X', replacement: 'Y', options: new SearchOptions(caseSensitive: true, wholeWord: true)));
        // Regex with a backreference.
        $this->assertSame('b=a', $search->applyReplacement('a=b', query: '(\w)=(\w)', replacement: '$2=$1', options: new SearchOptions(regex: true, caseSensitive: true)));
        // Bad regex leaves the content untouched.
        $this->assertSame('a=b', $search->applyReplacement('a=b', query: '(', replacement: 'X', options: new SearchOptions(regex: true)));
    }

    public function testApplyReplacementPreservesCase(): void
    {
        $search = new ProjectSearch('/tmp');
        $preserve = new SearchOptions(preserveCase: true);

        // Each occurrence's casing is mapped onto the replacement, overriding the
        // typed casing: lowercase→lower, Title→Title, UPPER→UPPER.
        $this->assertSame(
            'newname Newname NEWNAME',
            $search->applyReplacement('oldname Oldname OLDNAME', query: 'oldname', replacement: 'newName', options: $preserve),
        );
        // A mixed-case match keeps the replacement verbatim.
        $this->assertSame('newName', $search->applyReplacement('oLdNaMe', query: 'oldname', replacement: 'newName', options: $preserve));
        // A match without letters has no case to map: the replacement stays as typed.
        $this->assertSame(
            'newName v2 newName',
            $search->applyReplacement('2024 v2', query: '2024', replacement: 'newName', options: $preserve).' '.$search->applyReplacement('_', query: '_', replacement: 'newName', options: $preserve),
        );
        // An empty replacement deletes the match (nothing to recase).
        $this->assertSame('', $search->applyReplacement('oldname', query: 'oldname', replacement: '', options: $preserve));
        // Multibyte title-case (case-sensitive match; PCRE `i` is not UTF-8-aware here).
        $this->assertSame('Éclair', $search->applyReplacement('Ötür', query: 'Ötür', replacement: 'éclair', options: new SearchOptions(preserveCase: true, caseSensitive: true)));
        // Preserve-case is inert in regex mode (falls back to the plain replacement).
        $this->assertSame('newName', $search->applyReplacement('OLDNAME', query: 'oldname', replacement: 'newName', options: new SearchOptions(regex: true, preserveCase: true)));
    }
}
