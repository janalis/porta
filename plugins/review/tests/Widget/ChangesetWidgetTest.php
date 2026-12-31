<?php

declare(strict_types=1);

namespace Porta\ReviewPlugin\Tests\Widget;

use PHPUnit\Framework\TestCase;
use Porta\DiffPlugin\DiffDocument;
use Porta\I18n\Translator;
use Porta\Layout\DiffLayout;
use Porta\ReviewPlugin\Model\Anchor;
use Porta\ReviewPlugin\Model\ChangedFile;
use Porta\ReviewPlugin\Model\Comment;
use Porta\ReviewPlugin\Model\Side;
use Porta\ReviewPlugin\Model\Thread;
use Porta\ReviewPlugin\Widget\ChangesetWidget;
use Porta\ReviewPlugin\Widget\ReviewSection;
use Porta\Tests\Support\AttachedStyles;
use Porta\Tests\Support\Probe;
use Porta\Tests\Support\RendersWidget;
use Porta\Ui\Role;
use Porta\Ui\Theme\Styles;
use Symfony\Component\Tui\Ansi\AnsiUtils;
use Symfony\Component\Tui\Render\RenderContext;

/** Every changed file in one scroll: what each row is, and what each key and click does on it. */
final class ChangesetWidgetTest extends TestCase
{
    use RendersWidget;

    private const string DOWN = "\x1b[B";

    /** @var list<string> */
    private array $acted = [];

    /** @var list<string> */
    private array $moved = [];

    private bool $marksKept = true;

    private function widget(): ChangesetWidget
    {
        $widget = new ChangesetWidget(new Translator('en'), Styles::dark());
        foreach (['reply', 'resolve', 'comment', 'open', 'refresh'] as $verb) {
            $widget->bind($verb, function (string $path, ?Anchor $anchor, ?Thread $thread) use ($verb): void {
                $this->acted[] = $verb.' '.$path.' '.(null === $anchor ? '-' : $anchor->line.':'.$anchor->side->value.':'.$anchor->lineText).' '.($thread->id ?? '-');
            });
        }
        $widget->onSection(function (string $path): void {
            $this->moved[] = $path;
        });
        $widget->onViewed(function (string $path, bool $viewed): bool { // @mago-expect lint:no-boolean-flag-parameter -- the listener's own signature
            $this->acted[] = ($viewed ? 'viewed ' : 'unviewed ').$path;

            return $this->marksKept;
        });
        foreach (['toggle_split', 'toggle_resolved'] as $toggle) {
            $widget->onToggle($toggle, function () use ($toggle): void {
                $this->acted[] = $toggle;
            });
        }
        AttachedStyles::attach($widget);
        $widget->setFocused(true);

        return $widget;
    }

    private static function thread(string $id, string $path, int $line, Side $side = Side::New, bool $resolved = false, bool $outdated = false, ?string $text = null): Thread
    {
        return new Thread($id, new Anchor($path, $line, $side, $text), [new Comment('alice', 'About '.$id.'.')], $resolved, $outdated);
    }

    /** @param list<string> $lines */
    private static function file(string $path, array $lines, string $status = 'M'): ChangedFile
    {
        return new ChangedFile($path, $status, DiffDocument::parse(\implode("\n", $lines)."\n"));
    }

    private const array TWO_HUNKS = [
        '@@ -1,3 +1,3 @@ class A',
        ' <?php',
        '-$a = 1;',
        '+$a = 2;',
        ' $b;',
        '@@ -20,2 +20,3 @@ function b()',
        ' $c;',
        '+$d = 4;',
        ' $e;',
    ];

    /** @return list<ReviewSection> the conversation, a.php with two hunks and two threads, b.php with one line, c.png */
    private static function sections(): array
    {
        return [
            new ReviewSection(null, conversation: [new Comment('carol', 'Hi there')]),
            new ReviewSection(self::file('src/a.php', self::TWO_HUNKS), [self::thread('done', 'src/a.php', 1, resolved: true), self::thread('t1', 'src/a.php', 2)]),
            new ReviewSection(self::file('src/b.php', ['@@ -0,0 +1 @@', '+one'], status: 'A')),
            new ReviewSection(new ChangedFile('c.png', 'M', DiffDocument::parse('Binary files a/c.png and b/c.png differ'))),
        ];
    }

    /** @return list<string> */
    private function screen(ChangesetWidget $widget, int $columns = 80, int $rows = 40): array
    {
        return \array_map(rtrim(...), $this->rows($widget->render(new RenderContext($columns, $rows))));
    }

    /** The row the caret is on, as drawn: the one that is another without the focus. */
    private function caretRow(ChangesetWidget $widget, int $columns = 80, int $rows = 40): string
    {
        $context = new RenderContext($columns, $rows);
        $focused = $widget->render($context);
        $widget->setFocused(false);
        $resting = $widget->render($context);
        $widget->setFocused(true);
        $lines = \array_values(\array_diff_assoc($focused, $resting));
        $this->assertCount(1, $lines, 'one caret');

        return \rtrim($this->plain($lines));
    }

    public function testEveryFileInOneScrollWithItsThreadsUnderTheirLines(): void
    {
        $widget = $this->widget();
        $widget->show('PR #12 · Tidy', self::sections(), message: '', showResolved: true);

        $screen = $this->screen($widget);

        $this->assertSame(' PR #12 · Tidy                           0/3 viewed  [T show-resolved] S split', $screen[0]);
        $this->assertSame(
            [
                ' ▾ Conversation (1)',
                ' carol',
                ' Hi there',
                '',
                ' ▾ src/a.php                                                  +2 -1  [ ] Viewed',
                '   1    1 │ <?php',
                '    ✎ L1  resolved',
                '    ┃ alice',
                '    ┃ About done.',
                '',
                '   2      │-$a = 1;',
                '        2 │+$a = 2;',
                '    ✎ L2',
                '    ┃ alice',
                '    ┃ About t1.',
                '',
                '   3    3 │ $b;',
                ' ⋯ 16 unmodified lines  function b()',
                '  20   20 │ $c;',
                '       21 │+$d = 4;',
                '  21   22 │ $e;',
                '',
                ' ▾ src/b.php                                                  +1 -0  [ ] Viewed',
                '        1 │+one',
                '',
                ' ▾ c.png                                                      +0 -0  [ ] Viewed',
                ' Binary file',
                '',
            ],
            \array_slice($screen, offset: 1, length: 28),
            'no row for a first hunk nothing is left out before',
        );
        $this->assertSame(' N file  ] hunk  C comment  R reply  X resolve  V viewed  Z collapse  O open', $screen[39]);
        $this->assertCount(40, $screen);
        $this->assertStringNotContainsString('N file', $this->screen($widget, rows: 13)[12], 'no row to spare for the keys');
        $this->assertTrue($widget->isVerticallyExpanded());
    }

    public function testSideBySideTheOldTextIsBesideTheNewAndAThreadFillsTheRow(): void
    {
        $widget = $this->widget();
        $widget->useLayout(DiffLayout::Split);
        $widget->show('x', self::sections(), message: '', showResolved: false);

        $screen = $this->screen($widget);

        $this->assertStringContainsString('[S split]', $screen[0]);
        $this->assertSame('   2 -$a = 1;                          │   2 +$a = 2;', $screen[11]);
        $this->assertSame('    ✎ L2', $screen[12]);
        $this->assertSame('                                       │  21 +$d = 4;', $screen[19]);
    }

    public function testAThreadFollowsItsTextAndOneOffTheDiffStandsAtTheEnd(): void
    {
        $widget = $this->widget();
        $widget->show('x', [new ReviewSection(self::file('a.php', [...self::TWO_HUNKS, '+$d = 4;']), [
            self::thread('moved', 'a.php', 20, text: '  $d = 4;'),
            self::thread('old', 'a.php', 2, Side::Old, text: '$a = 1;'),
            self::thread('edited', 'a.php', 3, text: 'was something else'),
            self::thread('outdated', 'a.php', 1, outdated: true),
            self::thread('far', 'a.php', 400),
            self::thread('brace', 'a.php', 401, text: '$b;'),
        ])], message: '', showResolved: false);

        $screen = $this->screen($widget, rows: 60);
        $under = static fn (string $id): string => $screen[(int) \array_search('    ┃ About '.$id.'.', $screen, strict: true) - 3];

        $this->assertSame('       21 │+$d = 4;', $under('moved'), 'the nearest line with its text, of the two');
        $this->assertSame('   2      │-$a = 1;', $under('old'), 'on the old side');
        $this->assertSame('   3    3 │ $b;', $under('edited'), 'its text is gone: its number still says where');
        $this->assertGreaterThan(\array_search('       23 │+$d = 4;', $screen, strict: true), \array_search('    ✎ L1  outdated', $screen, strict: true));
        $this->assertGreaterThan(\array_search('       23 │+$d = 4;', $screen, strict: true), \array_search('    ✎ L400', $screen, strict: true));
        $this->assertGreaterThan(\array_search('    ✎ L400', $screen, strict: true), \array_search('    ✎ L401', $screen, strict: true), 'another line with the same text is another line');
    }

    public function testAFileWithNoLinesSaysWhy(): void
    {
        $none = DiffDocument::parse('');
        $files = [
            'Too large to show here' => new ChangedFile('a', 'A', $none, omitted: true),
            'The lines of this file are not here' => new ChangedFile('b', ChangedFile::UNCHANGED, $none),
            'Moved, not edited' => new ChangedFile('c', 'R', $none, oldPath: 'was'),
            'Only its mode changed' => new ChangedFile('d', 'M', $none),
            'Empty file' => new ChangedFile('e', 'A', $none),
        ];
        $widget = $this->widget();
        $widget->show('x', \array_map(static fn (ChangedFile $file): ReviewSection => new ReviewSection($file), \array_values($files)), message: '', showResolved: false);

        $screen = $this->screen($widget);

        foreach (\array_keys($files) as $i => $says) {
            $this->assertSame(' '.$says, $screen[2 + (3 * $i)]);
        }
        $this->assertSame(' ▾ b', $screen[4], 'shown for its threads: nothing changed to count, or to have viewed');
        $this->assertStringStartsWith(' ▾ c ← was ', $screen[7]);
        $this->assertStringContainsString('0/4 viewed', $screen[0]);
    }

    public function testWithNothingToShowItSaysWhyAndNoKeyDoesAnything(): void
    {
        $widget = $this->widget();
        $widget->show('Review', [], message: 'Nothing has changed', showResolved: false);
        $this->assertSame([' Review', ' Nothing has changed', ''], [\substr($this->screen($widget)[0], offset: 0, length: 7), ...\array_slice($this->screen($widget), offset: 1, length: 2)]);
        $this->assertNull($widget->currentPath());

        foreach (['n', 'p', ']', '[', 'v', 'z', self::DOWN, "\x1b[C"] as $key) {
            $widget->handleInput($key);
        }
        $widget->handleClick(1, 1);
        $widget->scrollBy(3);
        $this->assertFalse($widget->showSection('a'));
        $this->assertFalse($widget->showThread('a'));
        $this->assertSame([[], []], [$this->acted, $this->moved]);
        $widget->handleInput('c');
        $this->assertSame(['comment  - -'], $this->acted, 'but a review with no file can be commented on');
    }

    public function testWhatAKeyActsOnIsTheRowTheCaretIsOn(): void
    {
        $widget = $this->widget();
        $widget->show('x', self::sections(), message: '', showResolved: true);
        $this->screen($widget);
        $widget->handleInput('c');
        $widget->showSection('src/a.php');
        $widget->handleInput('r'); // the header: its first open thread, not the resolved one above it
        $widget->handleInput(self::DOWN);
        $widget->handleInput('c');
        $widget->showThread('t1');
        $widget->handleInput('x');
        $widget->handleInput("\x1b[A");
        $widget->handleInput("\r");
        $widget->handleInput("\x1b[A");
        $widget->handleInput('o');
        $widget->handleInput("\x1b[15~");
        $widget->showSection('src/b.php');
        $widget->handleInput('r');

        // The same keys from the list beside are about the file, wherever the caret is in it.
        $widget->showThread('done');
        $widget->handleFileKey('x');
        $widget->showSection('src/a.php');
        $widget->handleInput(self::DOWN);
        foreach (['r', 'c', 'o', 'n'] as $key) {
            $widget->handleFileKey($key);
        }
        $this->assertSame('src/b.php', $widget->currentPath(), 'any other key is the pane\'s');

        $this->assertSame(
            [
                'comment  - -',
                'reply src/a.php - t1',
                'comment src/a.php 1:new:<?php -',
                'resolve src/a.php - t1',
                'open src/a.php 2:new:$a = 2; -',
                'open src/a.php 2:old:$a = 1; -',
                'refresh src/a.php 2:old:$a = 1; -',
                'reply src/b.php - -',
                'resolve src/a.php - done',
                'reply src/a.php - t1',
                'comment src/a.php - -',
                'open src/a.php - -',
            ],
            $this->acted,
        );
    }

    public function testFilesAndHunksAreSteppedThroughAndTheListIsTold(): void
    {
        $widget = $this->widget();
        $widget->show('x', self::sections(), message: '', showResolved: false);
        $this->screen($widget, rows: 12);

        $widget->handleInput('p');
        $this->assertSame([], $this->moved, 'nothing before the first');
        $widget->handleInput('n');
        $this->assertSame('src/a.php', $widget->currentPath());
        $this->assertStringStartsWith(' ▾ src/a.php', $this->screen($widget, rows: 12)[1], 'its header at the top');
        $widget->handleInput(']');
        $this->assertSame('   2      │-$a = 1;', $this->caretRow($widget, rows: 12), 'the first line that changed');
        $widget->handleInput('J');
        $this->assertSame('       21 │+$d = 4;', $this->caretRow($widget, rows: 12));
        $widget->handleInput('J');
        $this->assertSame('        1 │+one', $this->caretRow($widget, rows: 12), 'on into the next file');
        $widget->handleInput('J');
        $this->assertSame('        1 │+one', $this->caretRow($widget, rows: 12), 'and no further');
        $widget->handleInput('K');
        $widget->handleInput('[');
        $this->assertSame('   2      │-$a = 1;', $this->caretRow($widget, rows: 12));
        $widget->handleInput('K');
        $this->assertSame('   2      │-$a = 1;', $this->caretRow($widget, rows: 12), 'none before it');
        $widget->handleInput('n');
        $widget->handleInput('n');
        $widget->handleInput('n');
        $this->assertSame('c.png', $widget->currentPath());
        $widget->handleInput('p');

        $this->assertSame(['src/a.php', 'src/b.php', 'src/a.php', 'src/b.php', 'c.png', 'src/b.php'], $this->moved);
    }

    public function testAViewedFileFoldsAndTheNextUnviewedOneComesUp(): void
    {
        $widget = $this->widget();
        $widget->show('x', self::sections(), message: '', showResolved: false);
        $this->screen($widget);
        $widget->handleInput('v');
        $this->assertSame([], $this->acted, 'the conversation is not a file');

        $widget->showSection('src/b.php');
        $widget->handleInput(self::DOWN);
        $widget->handleInput('v');
        $this->assertSame('c.png', $widget->currentPath());
        $screen = $this->screen($widget);
        $this->assertStringContainsString('1/3 viewed', $screen[0]);
        $this->assertContains(' ▸ src/b.php                                                  +1 -0  [✓] Viewed', $screen);
        $widget->handleInput('v');
        $this->assertSame('src/a.php', $widget->currentPath(), 'round to the one before');
        $widget->handleInput('v');
        $this->assertSame('src/a.php', $widget->currentPath(), 'none left: it stays');
        $this->assertStringContainsString('3/3 viewed', $this->screen($widget)[0]);
        $widget->handleInput('v');
        $this->assertSame('src/a.php', $widget->currentPath());
        $this->assertContains('   3    3 │ $b;', $this->screen($widget), 'to be read again: open again');
        $this->assertSame(['viewed src/b.php', 'viewed c.png', 'viewed src/a.php', 'unviewed src/a.php'], $this->acted);

        $this->marksKept = false;
        $widget->handleInput('v');
        $this->assertStringContainsString('2/3 viewed', $this->screen($widget)[0], 'a mark that was not kept is not shown');
    }

    public function testAReloadKeepsWhatWasFoldedUnlessItsMarkChanged(): void
    {
        $widget = $this->widget();
        $sections = self::sections();
        $sections[2] = $sections[2]->mark(true);
        $widget->show('x', $sections, message: '', showResolved: false);
        $this->screen($widget);
        $widget->showSection('src/a.php');
        $widget->handleInput('z');
        $widget->showSection('src/b.php');
        $widget->handleInput('z');
        $folded = fn (): string => \implode(
            ' ',
            \array_filter(\array_map(static fn (string $row): string => 1 === \preg_match('/^ ([▸▾]) (\S+)/u', $row, $m) ? $m[1].$m[2] : '', $this->screen($widget))),
        );
        $this->assertSame('▾Conversation ▸src/a.php ▾src/b.php ▾c.png', $folded(), 'a viewed file arrives folded, and opens on request');

        $widget->show('x', $sections, message: '', showResolved: false);
        $this->assertSame('▾Conversation ▸src/a.php ▾src/b.php ▾c.png', $folded());
        $sections[3] = $sections[3]->mark(true);
        $widget->show('x', $sections, message: '', showResolved: false);
        $this->assertSame('▾Conversation ▸src/a.php ▾src/b.php ▸c.png', $folded());

        $this->assertTrue($widget->showThread('t1'), 'a thread asked for opens its file');
        $this->assertSame('▾Conversation ▾src/a.php ▾src/b.php ▸c.png', $folded());
        $this->assertSame('    ✎ L2', $this->caretRow($widget));
    }

    public function testTheCaretStaysOnWhatItWasOnWhateverTheRowsBecome(): void
    {
        $widget = $this->widget();
        $sections = self::sections();
        $widget->show('x', $sections, message: '', showResolved: false);
        $this->screen($widget, rows: 13);
        $widget->handleInput(']');
        $widget->handleInput(']');
        $at = fn (): int => (int) \array_search('       21 │+$d = 4;', $this->screen($widget, rows: 13), strict: true);
        $before = $at();
        $this->assertGreaterThan(0, $before);

        // Three comments more above it, all at once.
        $sections[0] = new ReviewSection(null, conversation: \array_fill(0, count: 4, value: new Comment('carol', 'Hi there')));
        $widget->show('x', $sections, message: '', showResolved: false);
        $this->assertSame('       21 │+$d = 4;', $this->caretRow($widget, rows: 13));
        $this->assertSame($before, $at(), 'and where it was on the screen');

        $widget->useLayout(DiffLayout::Split);
        $this->assertStringContainsString('│  21 +$d = 4;', $this->caretRow($widget, rows: 13), 'side by side');
        $widget->useLayout(DiffLayout::Unified);

        $widget->showThread('t1');
        $widget->handleInput(self::DOWN);
        $widget->handleInput(self::DOWN);
        $widget->useSoftWrap();
        $this->assertSame('    ┃ About t1.', $this->caretRow($widget, rows: 13), 'the same row of the thread');
        $this->assertSame('    ┃ About t1.', $this->caretRow($widget, columns: 60, rows: 13));

        // The thread is gone, then the file.
        $sections[1] = new ReviewSection($sections[1]->file);
        $widget->show('x', $sections, message: '', showResolved: false);
        $this->assertSame('src/a.php', $widget->currentPath());
        $widget->show('x', [$sections[3]], message: '', showResolved: false);
        $this->assertSame('c.png', $widget->currentPath());
    }

    public function testUnderSoftWrapALongLineContinuesAndEveryRowIsItsLine(): void
    {
        $widget = $this->widget();
        $long = '$x = "'.\str_repeat('abcdefghi ', times: 10).'";';
        $sections = [new ReviewSection(self::file('a.php', ['@@ -1 +1,2 @@', ' a', '+'.$long]))];
        $widget->show('x', $sections, message: '', showResolved: false);
        $this->assertCount(1, \array_filter($this->screen($widget, columns: 60), static fn (string $row): bool => \str_contains($row, 'abcdefghi')));

        $widget->useSoftWrap();
        $widget->useSoftWrap();
        $screen = $this->screen($widget, columns: 60);
        $this->assertCount(3, \array_filter($screen, static fn (string $row): bool => \str_contains($row, 'abcdef')));
        $widget->handleClick(5, 20);
        $widget->handleInput('c');
        $this->assertSame(['comment a.php 2:new:'.$long.' -'], $this->acted, 'its third row is still the line');
        $widget->scrollHBy(8);
        $this->assertSame($screen, $this->screen($widget, columns: 60), 'nothing to the side');
        $widget->useOneRowPerLine();
        $widget->useOneRowPerLine();
        $this->assertStringContainsString('│+$x', $this->caretRow($widget, columns: 60), 'and the caret is on its one row');
    }

    public function testTheCodeScrollsSidewaysAsFarAsItsLongestLine(): void
    {
        $widget = $this->widget();
        $widget->show('x', [new ReviewSection(self::file('a.php', ['@@ -1 +1,2 @@', ' a', '+'.\str_repeat('0123456789', times: 6)]))], message: '', showResolved: false);
        $this->screen($widget, columns: 60);
        $widget->handleInput("\x1b[C");
        $this->assertStringContainsString('+…89012', $this->screen($widget, columns: 60)[3]);
        $this->assertStringStartsWith(' x  →8', $this->screen($widget, columns: 60)[0]);
        $widget->scrollHBy(500);
        $this->assertStringStartsWith(' x  →40', $this->screen($widget, columns: 60)[0]);
        $widget->scrollHBy(-32);
        $widget->handleInput("\x1b[D");
        $this->assertStringContainsString('+0123456', $this->screen($widget, columns: 60)[3]);
    }

    public function testAClickPicksTheRowTheFoldTheBoxAndTheSide(): void
    {
        $widget = $this->widget();
        $widget->show('x', self::sections(), message: '', showResolved: false);
        $this->screen($widget);
        $widget->handleClick(11, 20);
        $this->assertSame('   2      │-$a = 1;', $this->caretRow($widget));
        $this->assertSame(['src/a.php'], $this->moved);
        $widget->handleClick(5, 70); // the Viewed box: marked, and the reader stays where they are
        $this->assertSame(['viewed src/a.php'], $this->acted);
        $this->assertStringStartsWith(' ▸ src/a.php', $this->caretRow($widget));
        $widget->handleClick(5, 1); // the fold mark
        $this->assertStringStartsWith(' ▾ src/a.php', $this->caretRow($widget));
        $widget->handleClick(5, 20); // the name: only the caret
        $this->assertStringStartsWith(' ▾ src/a.php', $this->caretRow($widget));
        $widget->handleClick(35, 20); // under the last row
        $widget->handleClick(39, 20); // the keys
        $this->assertStringStartsWith(' ▾ src/a.php', $this->caretRow($widget));

        $this->acted = [];
        $widget->useLayout(DiffLayout::Split);
        $this->screen($widget);
        $widget->handleClick(11, 10);
        $widget->handleInput('c');
        $widget->handleClick(11, 60);
        $widget->handleInput('c');
        $widget->handleClick(11, 10);
        $widget->handleInput("\x1b[A");
        $widget->handleInput(self::DOWN);
        $widget->handleInput('c');
        $this->assertSame(
            ['comment src/a.php 2:old:$a = 1; -', 'comment src/a.php 2:new:$a = 2; -', 'comment src/a.php 2:new:$a = 2; -'],
            $this->acted,
            'the side clicked; the keys go back to the new one',
        );
        $widget->handleClick(19, 10); // the added line's empty half
        $widget->handleInput('c');
        $this->assertSame('comment src/a.php 21:new:$d = 4; -', \array_last($this->acted), 'the side that has a line');
    }

    public function testSideBySideOnlyTheHalfPickedIsShaded(): void
    {
        $widget = $this->widget();
        $widget->useLayout(DiffLayout::Split);
        $widget->show('x', self::sections(), message: '', showResolved: false);
        $this->screen($widget);
        $shade = Styles::dark()->of(Role::SelectedRow)->apply('x');
        $open = \substr($shade, offset: 0, length: (int) \strpos($shade, needle: 'x'));
        $row = static fn (): string => $widget->render(new RenderContext(80, 40))[11];
        $before = static fn (string $line): string => \substr($line, offset: 0, length: (int) \strpos($line, needle: '│'));

        $widget->handleClick(11, 10);
        $this->assertStringContainsString($open, $before($row()));
        $this->assertStringNotContainsString($open, \substr($row(), \strlen($before($row()))));
        $plain = $this->plain([$row()]);
        $widget->handleClick(11, 60);
        $this->assertStringNotContainsString($open, $before($row()));
        $this->assertStringContainsString($open, $row());
        $this->assertSame($plain, $this->plain([$row()]), 'the same text whichever half');
        $widget->setFocused(false);
        $this->assertStringNotContainsString($open, $row());
        $this->assertSame($plain, $this->plain([$row()]));
    }

    public function testTheTagsAnswerTheirKeysAClickAndThePointer(): void
    {
        $widget = $this->widget();
        $widget->show('x', self::sections(), message: '', showResolved: true);
        $title = $this->screen($widget)[0];
        $split = (int) \mb_strpos($title, needle: 'S split');
        $resolved = (int) \mb_strpos($title, needle: 'T show');
        $widget->handleInput('s');
        $widget->handleInput('t');
        $widget->handleClick(0, $split);
        $widget->handleClick(0, $resolved);
        $widget->handleClick(0, 2);
        $this->assertSame(['toggle_split', 'toggle_resolved', 'toggle_split', 'toggle_resolved'], $this->acted);

        $this->assertTrue($widget->hoverHeader(0, $split));
        $this->assertFalse($widget->hoverHeader(0, $split + 1));
        $this->assertTrue($widget->clearHeaderHover());
        $this->assertFalse($widget->hoverHeader(3, $split), 'a row is no tag');

        $this->assertSame('Old and new side by side · off', $widget->tooltipAt(0, $split)?->text);
        $this->assertSame('Show resolved conversations · on', $widget->tooltipAt(0, $resolved)?->text);
        $this->assertNull($widget->tooltipAt(0, 2));
        $this->assertNull($widget->tooltipAt(1, $split));

        $this->assertStringNotContainsString('show-resolved', $this->screen($widget, columns: 36)[0]);
        $this->assertStringContainsString('S split', $this->screen($widget, columns: 36)[0]);
        $this->assertSame(' x', $this->screen($widget, columns: 18)[0]);
        $this->assertStringNotContainsString('Viewed', \implode("\n", $this->screen($widget, columns: 24)), 'no room for the box');
    }

    public function testTheWheelScrollsTheRowsAndTakesTheCaretAlong(): void
    {
        $widget = $this->widget();
        $widget->show('x', self::sections(), message: '', showResolved: false);
        $this->screen($widget, rows: 11);
        $widget->scrollBy(3);
        $this->assertSame('', $this->screen($widget, rows: 11)[1]);
        $widget->scrollBy(3);
        $this->assertSame('src/a.php', $widget->currentPath());
        $widget->scrollBy(500);
        $this->assertStringContainsString('Binary file', $this->screen($widget, rows: 11)[9], 'the end, and no blank page after it');
        $widget->handleInput("\x1b[5~");
        $widget->handleInput("\x1b[5~");
        $widget->handleInput("\x1b[5~");
        $this->assertStringContainsString('Conversation', $this->caretRow($widget, rows: 11));
        $widget->handleInput("\x1b[6~");
        $this->assertSame(['src/a.php', '', 'src/a.php'], $this->moved);
    }

    public function testAThemeSwitchRecoloursAndTabAndEscapeLeave(): void
    {
        $calls = [];
        $widget = $this->widget();
        $widget->onFocusNext(static function () use (&$calls): void {
            $calls[] = 'next';
        })->onExit(static function () use (&$calls): void {
            $calls[] = 'exit';
        });
        $widget->show('x', self::sections(), message: '', showResolved: false);
        $widget->handleInput(']');
        $before = $widget->render(new RenderContext(80, 40));
        $widget->refreshTheme();
        $this->assertSame($before, $widget->render(new RenderContext(80, 40)), 'the same theme: the same colours, the caret where it was');
        $widget->handleInput("\t");
        $widget->handleInput("\x1b");
        $this->assertSame(['next', 'exit'], $calls);
    }

    public function testAFileFarDownIsReachedAndOnlyWhatIsShownIsColoured(): void
    {
        $sections = [];
        for ($i = 0; $i < 200; ++$i) {
            $sections[] = new ReviewSection(self::file(\sprintf('f%03d.php', $i), self::TWO_HUNKS));
        }
        $widget = $this->widget();
        $widget->show('x', $sections, message: '', showResolved: false);
        $this->screen($widget, rows: 12);
        $widget->showSection('f150.php');
        $this->assertStringStartsWith(' ▾ f150.php', $this->screen($widget, rows: 12)[1]);
        for ($i = 0; $i < 60; ++$i) {
            $widget->handleInput('n');
            $this->screen($widget, rows: 12);
        }
        $this->assertSame('f199.php', $widget->currentPath());
        $this->assertLessThanOrEqual(32, \count(Probe::get(Probe::get($widget, property: 'scroll'), property: 'rows')), 'a file long gone by is let go');
        $this->assertStringContainsString('$d = 4;', \implode("\n", $this->screen($widget, rows: 12)));
    }

    /** A reload with a file grown measures it again: what is under it stands where it now ends. */
    public function testAFileThatGrewPushesTheNextOneDown(): void
    {
        $widget = $this->widget();
        $next = new ReviewSection(self::file('b.php', ['@@ -0,0 +1 @@', '+$b = 1;']));
        $widget->show('x', [new ReviewSection(self::file('a.php', ['@@ -0,0 +1 @@', '+$a = 1;'])), $next], message: '', showResolved: false);
        $widget->show('x', [new ReviewSection(self::file('a.php', ['@@ -0,0 +1,3 @@', '+$a = 1;', '+$a = 2;', '+$a = 3;'])), $next], message: '', showResolved: false);
        $this->assertStringStartsWith(' ▾ b.php', $this->screen($widget, rows: 12)[6], 'under the title: a header, three lines, a blank row');
    }

    /** The keys along the bottom are not a row of the files. */
    public function testAClickOnTheKeysMovesNothing(): void
    {
        $widget = $this->widget();
        $widget->show('x', [new ReviewSection(self::file('a.php', self::TWO_HUNKS)), new ReviewSection(self::file('b.php', self::TWO_HUNKS))], message: '', showResolved: false);
        $this->screen($widget, rows: 14);
        $caret = static fn (): int => Probe::get(Probe::get($widget, property: 'scroll'), property: 'list')->selected();
        $widget->handleClick(12, 20);
        $at = $caret();
        $this->assertSame(11, $at, 'the last row of the files is one');
        $widget->handleClick(13, 20);
        $this->assertSame($at, $caret());
    }

    /** From one conversation to the next, over the files between, a folded one opened for it. */
    public function testShiftNAndShiftPGoFromConversationToConversation(): void
    {
        $widget = $this->widget();
        $widget->handleInput('N');
        $this->assertSame([], $this->moved, 'nothing loaded, nowhere to go');
        $gone = self::thread('gone', 'src/b.php', 9, Side::Old);
        $widget->show(
            'x',
            [...self::sections(), new ReviewSection(self::file('src/d.php', ['@@ -0,0 +1 @@', '+one'], status: 'A'), [self::thread('last', 'src/d.php', 1), $gone], collapsed: false)],
            message: '',
            showResolved: true,
        );
        $this->screen($widget);
        $widget->showSection('src/d.php');
        $widget->handleInput('z');
        $widget->showSection(''); // the conversation of the review: none of these
        $at = function (string $key) use ($widget): string {
            $widget->handleInput($key);
            $this->acted = [];
            $widget->handleInput('r');

            return (string) \strrchr($this->acted[0] ?? '', needle: ' ');
        };

        $this->moved = [];
        $this->assertSame([' done', ' t1', ' last', ' gone', ' gone'], [$at('N'), $at('N'), $at('N'), $at('N'), $at('N')], 'the last one is the end of it');
        $this->assertSame(['src/a.php', 'src/d.php'], $this->moved, 'and the list is told');
        $this->assertStringContainsString('✎ L9', $this->caretRow($widget), 'on its first row');
        $widget->handleInput(self::DOWN);
        $this->assertSame([' last', ' t1', ' done', ' done'], [$at('P'), $at('P'), $at('P'), $at('P')], 'from anywhere in one, to the one before');

        $widget->showSection('src/d.php');
        $widget->handleInput('z');
        $this->assertSame([' last', ' t1'], [$at('N'), $at('P')], 'a folded file\'s are after its header');
        $widget->showSection('src/a.php');
        $widget->handleInput('z');
        $widget->showSection('src/d.php');
        $this->assertSame(' t1', $at('P'), 'backwards, the last in a folded one');
    }

    /** A narrow window has room for one pane: this one then says where the files went. */
    public function testWithTheFilesFoldedAwayTheTitleRowLeadsBackToThem(): void
    {
        $folded = false;
        $widget = $this->widget()->onFiles(static function () use (&$folded): bool {
            return $folded;
        }, function (): void {
            $this->acted[] = 'files';
        });
        $widget->show('PR #12', self::sections(), message: '', showResolved: false);
        $this->assertStringStartsWith(' PR #12 ', $this->screen($widget)[0]);
        $widget->handleClick(0, 2);
        $this->assertSame([], $this->acted);

        $folded = true;
        $title = $this->screen($widget)[0];
        $this->assertStringContainsString('‹ Files', $title);
        $this->assertStringContainsString('PR #12', $title);
        $this->assertSame(80, AnsiUtils::visibleWidth($widget->render(new RenderContext(80, 40))[0]));
        $resting = $widget->render(new RenderContext(80, 40))[0];
        $this->assertTrue($widget->hoverHeader(0, 2));
        $this->assertNotSame($resting, $widget->render(new RenderContext(80, 40))[0], 'it lights up');
        $this->assertSame('Back to the files (Tab)', $widget->tooltipAt(0, 2)?->text);
        $widget->handleClick(0, 2);
        $this->assertSame(['files'], $this->acted);
    }

    /** Whether a key pressed in the list was for a place in the diffs, and there is one. */
    public function testAKeyOfTheListSaysWhetherItLedToAPlace(): void
    {
        $widget = $this->widget();
        foreach ([']', 'N'] as $key) {
            $this->assertFalse($widget->handleFileKey($key), $key.': nothing is shown yet');
        }
        $lines = \array_map(static fn (int $n): string => ' line '.$n, \range(1, end: 3));
        $file = self::file('a.php', ['@@ -1,3 +1,4 @@', ...$lines, '+added']);
        $widget->show('t', [new ReviewSection($file, [])], '', showResolved: false);
        $this->screen($widget);

        $this->assertFalse($widget->handleFileKey('N'), 'no conversation');
        $this->assertTrue($widget->handleFileKey(']'));
        $this->assertTrue($widget->handleFileKey(']'), 'the only hunk, and the caret on it');
        $this->assertFalse($widget->handleFileKey('N'), 'still none, wherever the caret is');
        $this->assertFalse($widget->handleFileKey('s'), 'a switch');

        $widget->show('t', [new ReviewSection($file, [self::thread('t1', 'a.php', 1)])], '', showResolved: false);
        $this->screen($widget);
        $this->assertTrue($widget->handleFileKey('P') || $widget->handleFileKey('N'));
        $this->assertTrue($widget->handleFileKey('N'), 'the only one, and the caret on it');
    }
}
