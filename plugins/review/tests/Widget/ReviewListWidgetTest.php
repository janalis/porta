<?php

declare(strict_types=1);

namespace Porta\ReviewPlugin\Tests\Widget;

use PHPUnit\Framework\TestCase;
use Porta\DiffPlugin\DiffDocument;
use Porta\DiffPlugin\Widget\PaneButton;
use Porta\I18n\Translator;
use Porta\ReviewPlugin\Model\Anchor;
use Porta\ReviewPlugin\Model\ChangedFile;
use Porta\ReviewPlugin\Model\Changeset;
use Porta\ReviewPlugin\Model\Comment;
use Porta\ReviewPlugin\Model\Review;
use Porta\ReviewPlugin\Model\SourceKind;
use Porta\ReviewPlugin\Model\Thread;
use Porta\ReviewPlugin\Widget\ReplyBoxWidget;
use Porta\ReviewPlugin\Widget\ReviewListWidget;
use Porta\Tests\Support\Probe;
use Porta\Tests\Support\RendersWidget;
use Porta\Ui\Theme\Styles;
use Symfony\Component\Tui\Render\RenderContext;

final class ReviewListWidgetTest extends TestCase
{
    use RendersWidget;

    private const string DOWN = "\x1b[B";
    private const string UP = "\x1b[A";

    /** @var list<string> */
    private array $acted = [];

    private function list(): ReviewListWidget
    {
        return new ReviewListWidget(new Translator('en'), 40, Styles::dark())
            ->onSelect(function (string $path): void {
                $this->acted[] = 'select '.$path;
            })
            ->onKey(function (string $key): void {
                $this->acted[] = 'key '.$key;
            });
    }

    private static function file(string $path, string $status = 'M', ?string $oldPath = null): ChangedFile
    {
        return new ChangedFile($path, $status, DiffDocument::parse("@@ -1,2 +1,3 @@\n-a\n+b\n+c\n d\n"), oldPath: $oldPath);
    }

    private static function changeset(): Changeset
    {
        return new Changeset('k', 't', [
            self::file('src/a.php'),
            self::file('src/new.php', status: 'R', oldPath: 'lib/old.php'),
            self::file('tests/aTest.php'),
            self::file('9', status: 'A'),
            self::file('src/untouched.php', status: ChangedFile::UNCHANGED),
        ]);
    }

    private static function review(): Review
    {
        // @mago-expect lint:no-boolean-flag-parameter -- a test's builder: the flag is the fixture
        $thread = static fn (string $path, int $line, bool $resolved = false): Thread => new Thread($path.$line, new Anchor($path, $line), [new Comment('alice', 'x')], $resolved);

        return new Review(
            SourceKind::GitHub,
            '12',
            'Tidy',
            [$thread('src/a.php', line: 3), $thread('src/a.php', line: 9), $thread('src/a.php', line: 1, resolved: true), $thread('9', line: 1, resolved: true)],
            [new Comment('carol', 'hi')],
        );
    }

    /** @return list<string> */
    private function screen(ReviewListWidget $list, int $rows = 30): array
    {
        return \array_map(rtrim(...), $this->rows($list->render(new RenderContext(40, $rows))));
    }

    public function testTheChangedFilesUnderTheirFoldersWithTheirCounts(): void
    {
        $list = $this->list();
        $list->show(self::review(), self::changeset(), 'PR #12 Tidy', ['src/new.php']);

        $screen = $this->screen($list);

        $this->assertStringContainsString('Review (2 open)', $screen[0]);
        $this->assertSame(
            [
                ' PR #12 Tidy',
                '▎Conversation (1)',
                ' src/',
                '   a.php                        +2 -1 M',
                '     ✎ 2',
                ' ✓ new.php ← old.php            +2 -1 R',
                '   untouched.php',
                ' tests/',
                '   aTest.php                    +2 -1 M',
                ' ./',
                '   9                            +2 -1 A',
            ],
            \array_slice($screen, offset: 1, length: 11),
            'production, tests, the rest; open threads counted, the resolved ones not',
        );
        $this->assertSame(['', ' Production  +6 -3', ' Test code   +2 -1', ' Other       +2 -1', ' Total       +10 -5'], \array_slice($screen, -5));
        $this->assertCount(30, $screen);

        $this->assertStringNotContainsString('Total', \implode("\n", $this->screen($list, rows: 17)), 'a short column is the files\'');
        $list->markViewed(['src/a.php']);
        $this->assertStringStartsWith(' ✓ a.php', $this->screen($list)[4]);
        $this->assertStringStartsWith('   new.php', $this->screen($list)[6]);
    }

    public function testWithNoReviewThereIsNoConversationAndWithNoFilesNothingToPick(): void
    {
        $list = $this->list();
        $list->show(null, null, 'Looking…', []);
        $this->assertNull($list->selectedPath());
        $this->assertSame(['Review', ' Looking…', ''], [\trim(\str_replace('Esc', replace: '', subject: $this->screen($list)[0])), ...\array_slice($this->screen($list), offset: 1, length: 2)]);
        $list->handleInput("\r");
        $list->handleInput(self::DOWN);
        $list->handleClick(3);
        $this->assertSame([], $this->acted);

        $list->show(null, new Changeset('k', 't', []), '', []);
        $this->assertStringNotContainsString('Total', \implode("\n", $this->screen($list)));

        $list->show(null, self::changeset(), '', []);
        $this->assertSame('src/a.php', $list->selectedPath(), 'the first file, past its folder');
    }

    public function testTheSelectionStepsOverFoldersAndSurvivesAReload(): void
    {
        $list = $this->list();
        $list->show(self::review(), self::changeset(), '', []);
        $this->screen($list);
        $this->assertSame(ReviewListWidget::CONVERSATION, $list->selectedPath());

        $list->handleInput(self::DOWN);
        $this->assertSame('src/a.php', $list->selectedPath(), 'over the folder');
        $list->handleInput(self::DOWN);
        $this->assertSame('src/new.php', $list->selectedPath(), 'over the thread count');
        $list->handleInput(self::UP);
        $list->handleInput(self::UP);
        $list->handleInput(self::UP);
        $this->assertSame(ReviewListWidget::CONVERSATION, $list->selectedPath(), 'stays put at the top');
        $list->handleInput("\x1b[6~");
        $this->assertSame('9', $list->selectedPath(), 'a page to the last entry');
        $list->handleInput(self::DOWN);
        $this->assertSame(['select src/a.php', 'select src/new.php', 'select src/a.php', 'select ', 'select 9'], $this->acted, 'every move picks, the refused one does not');

        $list->show(self::review(), self::changeset(), '', []);
        $this->assertSame('9', $list->selectedPath(), 'a reload keeps the entry');
        $list->show(self::review(), new Changeset('k', 't', [self::file('z.php')]), '', []);
        $this->assertSame(ReviewListWidget::CONVERSATION, $list->selectedPath(), 'gone: the first');
        $this->assertFalse($list->selectPath('9'));
    }

    public function testAPageIsWhatTheColumnShowsAndTheFolderComesAlong(): void
    {
        $list = $this->list();
        $list->show(null, new Changeset('k', 't', \array_map(static fn (int $n): ChangedFile => self::file('src/f'.$n.'.php'), \range(start: 10, end: 39))), '', []);
        $this->screen($list, rows: 10);
        $list->handleInput("\x1b[6~");
        $this->assertSame('src/f17.php', $list->selectedPath(), 'eight rows of entries: seven on, the last still in sight');
        $this->assertStringContainsString('f10.php', $this->screen($list, rows: 10)[2], 'the folder scrolled off');
        $list->handleInput("\x1b[5~");
        $list->handleInput("\x1b[5~");
        $this->assertSame(' src/', $this->screen($list, rows: 10)[2], 'back on the first file, its folder is in sight too');
        $list->scrollBy(2);
        $this->assertSame('src/f12.php', $list->selectedPath(), 'the wheel is the arrow keys');
    }

    public function testAClickAndThePointerFindEntriesOnly(): void
    {
        $list = $this->list();
        $list->show(self::review(), self::changeset(), '', []);
        $this->screen($list);
        foreach ([0, 1, 3, 5, 27, 29] as $row) {
            $list->handleClick($row);
            $this->assertFalse($list->hoverRow($row), 'row '.$row.': the header, a folder, a count, the blank rows, the totals');
        }
        $this->assertSame([], $this->acted);
        $this->assertTrue($list->hoverRow(4));
        $this->assertTrue($list->clearHover());
        $list->onPick(function (): void {
            $this->acted[] = 'picked';
        });
        $list->handleClick(4);
        $this->assertSame(['select src/a.php', 'picked'], $this->acted);
        $list->handleInput("\r");
        $list->handleInput(self::DOWN);
        $this->assertSame(['select src/a.php', 'picked', 'select src/a.php', 'picked', 'select src/new.php'], $this->acted, 'an arrow passes over it');
    }

    public function testAKeyThatIsNotTheListsGoesToThePane(): void
    {
        $calls = [];
        $list = $this->list();
        $list->onFocusNext(static function () use (&$calls): void {
            $calls[] = 'next';
        })->onExit(static function () use (&$calls): void {
            $calls[] = 'exit';
        });
        $list->show(self::review(), self::changeset(), '', []);
        foreach (['r', "\r", "\t", "\x1b", 'v'] as $key) {
            $list->handleInput($key);
        }

        $this->assertSame(['key r', 'select ', 'key v'], $this->acted);
        $this->assertSame(['next', 'exit'], $calls);
        $this->assertTrue($list->isVerticallyExpanded());
        new ReviewListWidget(new Translator('en'))->handleInput('v'); // nobody to hand it to
    }

    public function testTheReplyBoxWritesOnlyToATargetAndClearsWhenItMoves(): void
    {
        $box = new ReplyBoxWidget(new Translator('en'), 40, Styles::dark());
        $sent = [];
        $calls = [];
        $box->onSubmit(static function (string $body) use (&$sent): void {
            $sent[] = $body;
        })->onFocusNext(static function () use (&$calls): void {
            $calls[] = 'next';
        })->onExit(static function () use (&$calls): void {
            $calls[] = 'exit';
        });
        $screen = fn (): string => $this->plain($box->render(new RenderContext(40, 10)));

        $this->assertSame([], $box->render(new RenderContext(40, 10)), 'no target, no box');

        $box->target('Reply to alice');
        $box->handleInput(' ');
        $box->handleInput("\x1b[13;5u");
        $this->assertSame([], $sent, 'blank text is not sent');
        $box->handleInput('o');
        $box->handleInput('k');
        $this->assertStringContainsString('Reply to alice', $screen());
        $box->target('Reply to alice');
        $this->assertSame(' ok', $box->text(), 'the same target keeps the draft');
        $box->handleInput("\x1b[13;5u");
        $this->assertSame(['ok'], $sent, 'trimmed');

        $box->target('Comment on PR #12');
        $this->assertSame('', $box->text(), 'another target starts afresh');
        $this->assertSame('Comment on PR #12', Probe::get($box, property: 'target'));
        $box->handleInput('y');
        $box->clearSent('another');
        $this->assertSame('y', $box->text(), 'a draft that is not what was sent stays');
        $box->clearSent('y');
        $this->assertSame('', $box->text());
        $box->handleInput("\x1b[15~"); // F5: not the box's
        $box->handleInput("\t");
        $box->handleInput("\x1b");
        $this->assertSame(['next', 'exit'], $calls);
        $this->assertSame('', $box->text());
    }

    public function testAButtonEndsTheTitleRow(): void
    {
        $went = 0;
        $list = $this->list();
        $list->seat(new PaneButton(static fn (): string => 'Diff', static function () use (&$went): void {
            ++$went;
        }));
        $title = $this->screen($list)[0];
        $at = (int) \mb_strpos($title, needle: 'Diff');

        $this->assertStringEndsWith('Diff ›', \rtrim($title));
        $this->assertTrue($list->hoverButton($at));
        $this->assertFalse($list->hoverButton($at));
        $list->handleClick(1, $at);
        $this->assertSame(0, $went, 'the row under it');
        $list->handleClick(0, $at);
        $this->assertSame(1, $went);
        $this->assertSame([], $this->acted, 'no entry was chosen');
    }
}
