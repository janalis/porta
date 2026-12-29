<?php

declare(strict_types=1);

namespace Porta\DiffPlugin\Tests;

use PHPUnit\Framework\TestCase;
use Porta\DiffPlugin\DiffDocument;
use Porta\DiffPlugin\DiffRowKind;

final class DiffDocumentTest extends TestCase
{
    private const string MODIFIED = <<<'DIFF'
        diff --git a/src/a.php b/src/a.php
        index 123..456 100644
        --- a/src/a.php
        +++ b/src/a.php
        @@ -3,4 +3,5 @@ function demo()
         context one
        -old line
        +new line
        +extra line
         context two
        @@ -20,2 +21,2 @@
         tail context
        -last old
        +last new

        DIFF;

    public function testParsesHunksWithLineNumbers(): void
    {
        $doc = DiffDocument::parse(self::MODIFIED);

        $this->assertFalse($doc->isEmpty());
        $this->assertCount(4, $doc->headerLines);
        $this->assertCount(2, $doc->hunks);

        $first = $doc->hunks[0];
        $this->assertSame([3, 4, 3, 5, 'function demo()'], [$first->oldStart, $first->oldCount, $first->newStart, $first->newCount, $first->heading]);
        $this->assertSame('@@ -3,4 +3,5 @@ function demo()', $first->header());

        [$ctx1, $del, $add1, $add2, $ctx2] = $first->lines;
        $this->assertSame([' ', 'context one', 3, 3], [$ctx1->origin, $ctx1->text, $ctx1->oldNo, $ctx1->newNo]);
        $this->assertSame(['-', 'old line', 4, null], [$del->origin, $del->text, $del->oldNo, $del->newNo]);
        $this->assertSame(['+', 'new line', null, 4], [$add1->origin, $add1->text, $add1->oldNo, $add1->newNo]);
        $this->assertSame(['+', 'extra line', null, 5], [$add2->origin, $add2->text, $add2->oldNo, $add2->newNo]);
        $this->assertSame([' ', 'context two', 5, 6], [$ctx2->origin, $ctx2->text, $ctx2->oldNo, $ctx2->newNo]);

        $second = $doc->hunks[1];
        $this->assertSame(20, $second->lines[0]->oldNo);
        $this->assertSame(21, $second->lines[0]->newNo);
    }

    public function testRowsFlattenHeadersAndBodyInOrder(): void
    {
        $rows = DiffDocument::parse(self::MODIFIED)->rows();

        $this->assertSame(['kind' => DiffRowKind::Hunk, 'hunk' => 0, 'line' => -1], $rows[0]);
        $this->assertSame(DiffRowKind::Line, $rows[1]['kind']);
        $this->assertCount(5 + 3 + 2, $rows, 'two hunk headers plus eight body lines');
        $this->assertSame(['kind' => DiffRowKind::Hunk, 'hunk' => 1, 'line' => -1], $rows[6]);
    }

    public function testSingleLineCountsAreImplicitOnes(): void
    {
        $doc = DiffDocument::parse("@@ -5 +6 @@\n-a\n+b\n");

        $hunk = $doc->hunks[0];
        $this->assertSame([5, 1, 6, 1], [$hunk->oldStart, $hunk->oldCount, $hunk->newStart, $hunk->newCount]);
        $this->assertSame('@@ -5,1 +6,1 @@', $hunk->header(), 'normalized explicit counts');
        $this->assertSame('', $hunk->heading);
    }

    public function testNewFileDiffNumbersOnlyTheNewSide(): void
    {
        $raw = "diff --git a/n.txt b/n.txt\nnew file mode 100644\n--- /dev/null\n+++ b/n.txt\n@@ -0,0 +1,2 @@\n+alpha\n+beta\n";
        $doc = DiffDocument::parse($raw);

        $this->assertSame([null, 1], [$doc->hunks[0]->lines[0]->oldNo, $doc->hunks[0]->lines[0]->newNo]);
        $this->assertSame([null, 2], [$doc->hunks[0]->lines[1]->oldNo, $doc->hunks[0]->lines[1]->newNo]);
    }

    public function testDeletedFileDiffNumbersOnlyTheOldSide(): void
    {
        $raw = "@@ -1,2 +0,0 @@\n-alpha\n-beta\n";
        $doc = DiffDocument::parse($raw);

        $this->assertSame([1, null], [$doc->hunks[0]->lines[0]->oldNo, $doc->hunks[0]->lines[0]->newNo]);
        $this->assertSame([2, null], [$doc->hunks[0]->lines[1]->oldNo, $doc->hunks[0]->lines[1]->newNo]);
    }

    public function testNoNewlineMarkerHasNoLineNumbers(): void
    {
        $doc = DiffDocument::parse("@@ -1 +1 @@\n-old\n\\ No newline at end of file\n+new\n");

        $marker = $doc->hunks[0]->lines[1];
        $this->assertSame('\\', $marker->origin);
        $this->assertSame(' No newline at end of file', $marker->text);
        $this->assertNull($marker->oldNo);
        $this->assertNull($marker->newNo);
    }

    public function testEmptyAndHeaderOnlyInputAreEmptyDocuments(): void
    {
        $this->assertTrue(DiffDocument::parse('')->isEmpty());
        $this->assertSame([], DiffDocument::parse('')->rows());

        $headerOnly = DiffDocument::parse("diff --git a/x b/x\nindex 1..2 100644\n");
        $this->assertTrue($headerOnly->isEmpty());
        $this->assertCount(2, $headerOnly->headerLines);
    }

    public function testABinaryChangeIsKnownForOne(): void
    {
        $binary = DiffDocument::parse("diff --git a/logo.png b/logo.png\nindex 1..2 100644\nBinary files a/logo.png and b/logo.png differ\n");

        $this->assertTrue($binary->isEmpty(), 'no hunk to show');
        $this->assertTrue($binary->isBinary(), 'and yet a change');
        $this->assertFalse(DiffDocument::parse("diff --git a/a b/a\n")->isBinary());
    }

    public function testRenameHeadersAreKeptAsMeta(): void
    {
        $raw = "diff --git a/old.php b/new.php\nsimilarity index 95%\nrename from old.php\nrename to new.php\n";
        $doc = DiffDocument::parse($raw);

        $this->assertTrue($doc->isEmpty());
        $this->assertContains('rename from old.php', $doc->headerLines);
    }

    public function testSplitRowsPairContextAndRuns(): void
    {
        // ctx, -a, +b, +c  → ctx pair, (a|b) pair, (blank|c) pair.
        $doc = DiffDocument::parse("@@ -1,2 +1,3 @@\n ctx\n-a\n+b\n+c\n");

        $this->assertSame(
            [
                ['kind' => DiffRowKind::Hunk, 'hunk' => 0, 'left' => -1, 'right' => -1],
                ['kind' => DiffRowKind::Pair, 'hunk' => 0, 'left' => 0, 'right' => 0],
                ['kind' => DiffRowKind::Pair, 'hunk' => 0, 'left' => 1, 'right' => 2],
                ['kind' => DiffRowKind::Pair, 'hunk' => 0, 'left' => -1, 'right' => 3],
            ],
            $doc->splitRows(),
        );
    }

    public function testSplitRowsSurplusDeletionsAndLoneAdditions(): void
    {
        // -a, -b, +c → (a|c), (b|blank); then a lone addition run +d.
        $doc = DiffDocument::parse("@@ -1,2 +1,1 @@\n-a\n-b\n+c\n@@ -9,1 +8,2 @@\n ctx\n+d\n");
        $rows = $doc->splitRows();

        $this->assertSame(['kind' => DiffRowKind::Pair, 'hunk' => 0, 'left' => 0, 'right' => 2], $rows[1]);
        $this->assertSame(['kind' => DiffRowKind::Pair, 'hunk' => 0, 'left' => 1, 'right' => -1], $rows[2]);
        $this->assertSame(['kind' => DiffRowKind::Pair, 'hunk' => 1, 'left' => -1, 'right' => 1], $rows[5], 'a run of additions with no deletions sits right-only');
    }

    public function testSplitRowsNoNewlineMarkerRidesItsSide(): void
    {
        // The marker after +new terminates the ADDITION → right side; after a
        // deletion (old side ends the file) it rides left.
        $doc = DiffDocument::parse("@@ -1,1 +1,1 @@\n-old\n+new\n\\ No newline at end of file\n");
        $rows = $doc->splitRows();
        $this->assertSame(['kind' => DiffRowKind::Pair, 'hunk' => 0, 'left' => -1, 'right' => 2], $rows[2]);

        $doc = DiffDocument::parse("@@ -1,1 +1,1 @@\n-old\n\\ No newline at end of file\n+new\n");
        $rows = $doc->splitRows();
        $this->assertSame(['kind' => DiffRowKind::Pair, 'hunk' => 0, 'left' => 1, 'right' => -1], $rows[2], 'after a deletion the marker rides the old side');
    }

    /** The last line changed in a file with no final newline: one pair, then both sides' markers on one row. */
    public function testALastLineChangedWithoutAFinalNewlineStillPairs(): void
    {
        $doc = DiffDocument::parse("@@ -1,1 +1,1 @@\n-old line\n\\ No newline at end of file\n+new line\n\\ No newline at end of file\n");

        $this->assertSame(
            [
                ['kind' => DiffRowKind::Hunk, 'hunk' => 0, 'left' => -1, 'right' => -1],
                ['kind' => DiffRowKind::Pair, 'hunk' => 0, 'left' => 0, 'right' => 2],
                ['kind' => DiffRowKind::Pair, 'hunk' => 0, 'left' => 1, 'right' => 3],
            ],
            $doc->splitRows(),
        );
        $this->assertNotNull($doc->hunks[0]->lines[0]->changedRange, 'the word-level change is found across the marker');
    }

    public function testHunkHeaderTextInsideABodyLineIsContent(): void
    {
        // Only a line that STARTS with @@ opens a hunk.
        $doc = DiffDocument::parse("@@ -1,2 +1,2 @@\n see @@ -40,2 +40,9 @@ below\n-a\n+b\n");

        $this->assertCount(1, $doc->hunks);
        $this->assertCount(3, $doc->hunks[0]->lines);
    }

    public function testANewCountIsReadFromItsOwnFieldWhateverTheHeading(): void
    {
        $bare = DiffDocument::parse("@@ -1,2 +1,3 @@\n a\n+b\n c\n")->hunks[0];
        $this->assertSame(3, $bare->newCount, 'an explicit count with no heading');

        $headed = DiffDocument::parse("@@ -1 +1 @@ function demo()\n-a\n+b\n")->hunks[0];
        $this->assertSame(1, $headed->newCount, 'a missing count is one even when a heading follows');
    }

    public function testEachPairedLineCarriesItsOwnSidesChangedRange(): void
    {
        // Two back-to-back ± runs: the second is paired too, and the old and
        // new ranges differ in length so a swap would show.
        $lines = DiffDocument::parse("@@ -1,2 +1,2 @@\n-abc\n+aXYc\n-one\n+onX\n")->hunks[0]->lines;

        $this->assertSame([1, 2], $lines[0]->changedRange);
        $this->assertSame([1, 3], $lines[1]->changedRange);
        $this->assertSame([2, 3], $lines[2]->changedRange);
        $this->assertSame([2, 3], $lines[3]->changedRange);
    }

    public function testSplitRowsGoOnPastALoneAdditionAndEndOnADeletion(): void
    {
        $rows = DiffDocument::parse("@@ -1,3 +1,3 @@\n a\n+b\n c\n-d\n")->splitRows();

        $this->assertSame(
            [
                ['kind' => DiffRowKind::Hunk, 'hunk' => 0, 'left' => -1, 'right' => -1],
                ['kind' => DiffRowKind::Pair, 'hunk' => 0, 'left' => 0, 'right' => 0],
                ['kind' => DiffRowKind::Pair, 'hunk' => 0, 'left' => -1, 'right' => 1],
                ['kind' => DiffRowKind::Pair, 'hunk' => 0, 'left' => 2, 'right' => 2],
                ['kind' => DiffRowKind::Pair, 'hunk' => 0, 'left' => 3, 'right' => -1],
            ],
            $rows,
        );
    }

    public function testSplitRowsOfAnEmptyDocument(): void
    {
        $this->assertSame([], DiffDocument::parse('')->splitRows());
    }

    /**
     * `git diff --unified=0` of: two lines inserted after line 2, line 5
     * rewritten, and lines 8–9 deleted.
     */
    private static function changes(): DiffDocument
    {
        return DiffDocument::parse(\implode("\n", [
            'diff --git a/a b/a',
            '@@ -2,0 +3,2 @@',
            '+new one',
            '+new two',
            '@@ -5 +7 @@',
            '-five',
            '+FIVE',
            '@@ -8,2 +9,0 @@',
            '-eight',
            '-nine',
        ])
            ."\n");
    }

    public function testALineNoHunkTouchedShiftsByWhatTheHunksAboveItChanged(): void
    {
        $diff = self::changes();

        $this->assertSame(1, $diff->lineNow(1));
        $this->assertSame(2, $diff->lineNow(2), 'the insertion is AFTER line 2');
        $this->assertSame(5, $diff->lineNow(3), 'below the insertion: two further down');
        $this->assertSame(8, $diff->lineNow(6), 'the rewrite kept the count');
        $this->assertSame(10, $diff->lineNow(10), 'the deletion takes back the two the insertion added');
        $this->assertSame(12, $diff->lineNow(12));
    }

    public function testALineAHunkRewroteOrDeletedHasNoPlace(): void
    {
        $diff = self::changes();

        $this->assertNull($diff->lineNow(5));
        $this->assertNull($diff->lineNow(8));
        $this->assertNull($diff->lineNow(9));
        $this->assertSame(4, DiffDocument::parse('')->lineNow(4), 'no diff: every line where it was');
    }

    /** Somewhere to put the caret all the same: the start of what replaced it. */
    public function testTheNearestLineToOneThatWasChanged(): void
    {
        $diff = self::changes();

        $this->assertSame(7, $diff->nearestLineNow(5), 'its rewrite');
        $this->assertSame(9, $diff->nearestLineNow(9), 'deleted: the line before it');
        $this->assertSame(10, $diff->nearestLineNow(10), 'one that is still there is itself');
        $this->assertSame(1, DiffDocument::parse("@@ -1,3 +0,0 @@\n-a\n-b\n-c\n")->nearestLineNow(2), 'an emptied file');
    }

    /** From the file as it is to the commit: the same map, read the other way. */
    public function testALineOfTheNewSideOnTheOld(): void
    {
        $diff = self::changes();

        $this->assertSame([1, 2, null, null, 3, 4, null, 6, 7, 10], \array_map($diff->lineBefore(...), [1, 2, 3, 4, 5, 6, 7, 8, 9, 10]));
    }
}
