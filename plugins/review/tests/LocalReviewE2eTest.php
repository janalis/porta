<?php

declare(strict_types=1);

namespace Porta\ReviewPlugin\Tests;

use PHPUnit\Framework\TestCase;
use Porta\Config\CommandRegistry;
use Porta\Config\ConfigScope;
use Porta\Editor\BufferService;
use Porta\Editor\OpenFocus;
use Porta\Event\WorkingTreeChanged;
use Porta\Ide;
use Porta\Layout\ViewRegions;
use Porta\Overlay\Presenter\ViewWindowPresenter;
use Porta\Overlay\Region\ModalBox;
use Porta\Plugin\Lifecycle\PluginLifecycle;
use Porta\ReviewPlugin\Model\Target;
use Porta\ReviewPlugin\Model\TargetKind;
use Porta\ReviewPlugin\View\ReviewMouseRouter;
use Porta\ReviewPlugin\View\ReviewViewController;
use Porta\ReviewPlugin\Widget\ChangesetWidget;
use Porta\ReviewPlugin\Widget\ReplyBoxWidget;
use Porta\ReviewPlugin\Widget\ReviewListWidget;
use Porta\Settings\SettingsScope;
use Porta\Tests\Support\ClearsPortaLsp;
use Porta\Tests\Support\GitBinary;
use Porta\Tests\Support\Paint;
use Porta\Tests\Support\PreservesPath;
use Porta\Tests\Support\Probe;
use Porta\Tests\Support\RunsIde;
use Porta\Tests\Support\ScreenReads;
use Porta\Tests\Support\Services;
use Porta\Tests\Support\TempProject;
use Porta\Tests\Support\Toasts;
use Porta\Tests\Support\UsesBundledPlugins;
use Porta\Tests\Support\Widgets;
use Porta\Ui\Glyphs;
use Porta\Workbench\View\ViewRegistry;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Tui\Ansi\AnsiUtils;
use Symfony\Component\Tui\Render\RenderContext;
use Symfony\Component\Tui\Render\Renderer;
use Symfony\Component\Tui\Terminal\VirtualTerminal;
use Symfony\Component\Tui\Tui;

/**
 * A local review, the way an agent leaves one: files under `.porta/reviews/`,
 * read by a real IDE and answered from it — the reply lands as a new file
 * beside the agent's, never as an edit of one.
 */
final class LocalReviewE2eTest extends TestCase
{
    use ClearsPortaLsp;
    use GitBinary;
    use PreservesPath;
    use RunsIde;
    use ScreenReads;
    use UsesBundledPlugins;

    private const string CONFIG = '{"enabledPlugins":["diff","git","review"],"plugins":{"review":{"provider":"local"}}}';

    private static function project(): TempProject
    {
        return new TempProject([
            'src/A.php' => "<?php\n\$total = 0;\nforeach (\$items as \$item) {\n    \$total += \$item;\n}\n",
            '.porta.json' => self::CONFIG,
            '.porta/reviews/agent/review.json' => '{"title":"Tidy the loop"}',
            '.porta/reviews/agent/t1/thread.json' => '{"path":"src/A.php","line":4,"lineText":"    $total += $item;"}',
            '.porta/reviews/agent/t1/20260929T100000Z--claude.md' => "Use array_sum here.\n",
        ]);
    }

    private function awaitToast(Ide $ide, string $message): void
    {
        $this->await(static fn (): bool => \in_array($message, Toasts::all($ide), strict: true), what: $message);
    }

    public function testAnAgentsThreadIsShownAnsweredAndResolvedFromTheView(): void
    {
        \putenv('PATH=/nonexistent');
        $project = self::project();
        $thread = $project->path('.porta/reviews/agent/t1');

        $this->runIde(
            $project,
            $project->path('src/A.php'),
            [
                200 => function (Tui $tui, VirtualTerminal $terminal, Ide $ide): void {
                    // The editor marks the thread's line — the 4th — in the gutter.
                    $this->await(static fn (): bool => [] !== Widgets::editor($tui)->decorations->commentMarks, what: 'the gutter mark');
                    $this->assertSame([3 => 'claude: Use array_sum here.'], Widgets::editor($tui)->decorations->commentMarks);

                    Services::resolve($ide, CommandRegistry::class)->run('review:open');
                    $this->awaitPainted($tui, $terminal, needle: 'Tidy the loop');
                    $screen = AnsiUtils::stripAnsiCodes($terminal->getOutput());
                    $this->assertStringContainsString(Glyphs::COMMENT.' 1', $screen, 'the file has a thread, though nothing in it changed');
                    $this->assertStringContainsString('Review (1 open)', $screen);
                },
                300 => function (Tui $tui, VirtualTerminal $terminal): void {
                    $tui->handleInput("\x1b[B"); // down: from the conversation to the file
                    $this->awaitPainted($tui, $terminal, needle: '$total += $item;');
                    $tui->handleInput('r'); // on a file: its first open thread
                    $this->awaitPainted($tui, $terminal, needle: 'Reply to claude on src/A.php:4');
                    $tui->handleInput('Done, thanks');
                    $tui->handleInput("\x1b[13;5u"); // ctrl+enter
                },
                400 => function (Tui $tui, VirtualTerminal $terminal) use ($thread): void {
                    $this->await(static fn (): bool => 2 === \count((array) \glob($thread.'/*.md')), what: 'the reply file');
                    $files = (array) \glob($thread.'/*.md');
                    \sort($files);
                    $this->assertSame('Done, thanks', \file_get_contents((string) $files[1]), 'the reply is its own file, the agent\'s untouched');
                    $this->assertSame("Use array_sum here.\n", \file_get_contents((string) $files[0]));
                    $this->awaitPainted($tui, $terminal, needle: 'Done, thanks');
                },
                500 => function (Tui $tui, VirtualTerminal $terminal) use ($thread): void {
                    // Sent: the box is gone, and the keys are back where it was opened from.
                    $this->await(static fn (): bool => $tui->getById('review-files') === $tui->getFocus(), what: 'the list');
                    $tui->handleInput('x');
                    $this->await(static fn (): bool => \file_exists($thread.'/resolved'), what: 'the resolved marker');
                    $this->awaitPainted($tui, $terminal, needle: 'Review (0 open)');
                },
            ],
        );
    }

    /** The review pane follows core's soft wrap: built wrapped when it is on, and live after. */
    public function testThePaneFollowsTheSoftWrapSetting(): void
    {
        \putenv('PATH=/nonexistent');
        $project = self::project();
        \file_put_contents($project->path('.porta.json'), data: '{"enabledPlugins":["diff","git","review"],"plugins":{"review":{"provider":"local"}},"settings":{"softWrap":true}}');

        $this->runIde(
            $project,
            $project->path('src/A.php'),
            [
                200 => function (Tui $tui, VirtualTerminal $terminal, Ide $ide): void {
                    // Into the project, never the committed fixture home.
                    Services::resolve($ide, SettingsScope::class)->set(ConfigScope::Project);
                    $commands = Services::resolve($ide, CommandRegistry::class);
                    $commands->run('review:open');
                    $this->awaitPainted($tui, $terminal, needle: 'Tidy the loop');
                    $content = $tui->getById('review-diff');
                    $this->assertInstanceOf(ChangesetWidget::class, $content);
                    $this->assertTrue(Probe::get($content, property: 'wrap'), 'built wrapped: the setting was on when the view opened');

                    $commands->run('toggle_soft_wrap');
                    $this->assertFalse(Probe::get($content, property: 'wrap'), 'Alt+Z unwraps it with the editor');
                    $commands->run('toggle_soft_wrap');
                    $this->assertTrue(Probe::get($content, property: 'wrap'));
                },
            ],
        );
    }

    public function testCommentOnThisLineStartsAThreadWithTheLinesText(): void
    {
        \putenv('PATH=/nonexistent');
        $project = self::project();

        $this->runIde(
            $project,
            $project->path('src/A.php'),
            [
                200 => function (Tui $tui, VirtualTerminal $terminal, Ide $ide): void {
                    $this->await(static fn (): bool => [] !== Widgets::editor($tui)->decorations->commentMarks, what: 'the review loaded');
                    Widgets::editor($tui)->jumpTo(1, utf16Col: 0);
                    Services::resolve($ide, CommandRegistry::class)->run('review:comment_line');
                    $this->awaitPainted($tui, $terminal, needle: 'New comment on src/A.php:2');
                    $this->assertTrue(Services::resolve($ide, ViewRegistry::class)->find('review')?->isOpen());
                    $tui->handleInput('Start at 1?');
                    $tui->handleInput("\x1b[13;5u");
                },
                300 => function (Tui $tui, VirtualTerminal $terminal) use ($project): void {
                    $meta = (array) \glob($project->path('.porta/reviews/agent/t2*/thread.json'));
                    $this->await(static function () use ($project, &$meta): bool {
                        $meta = (array) \glob($project->path('.porta/reviews/agent/t2*/thread.json'));

                        return 1 === \count($meta);
                    }, what: 'the new thread');
                    $this->assertSame(
                        ['path' => 'src/A.php', 'line' => 2, 'side' => 'new', 'lineText' => '$total = 0;'],
                        \json_decode((string) \file_get_contents((string) $meta[0]), associative: true, flags: \JSON_THROW_ON_ERROR),
                    );
                    $this->awaitPainted($tui, $terminal, needle: 'Start at 1?');
                },
            ],
        );
    }

    public function testTheConversationEntryHasNoThreadToActOnAndTheAgentCanTakeThingsAway(): void
    {
        \putenv('PATH=/nonexistent');
        $project = self::project();
        $project->write('.porta/reviews/agent/t0/thread.json', content: '{"path":"src/A.php","line":2}');
        $project->write('.porta/reviews/agent/t0/1--claude.md', content: 'Start at 1?');

        $this->runIde(
            $project,
            $project->path('src/A.php'),
            [
                200 => function (Tui $tui, VirtualTerminal $terminal, Ide $ide): void {
                    $view = Services::resolve($ide, ViewRegistry::class)->find('review');
                    Services::resolve($ide, CommandRegistry::class)->run('review:open');
                    $this->awaitPainted($tui, $terminal, needle: 'Review (2 open)');
                    $this->assertSame($tui->getById('review-files'), $view?->focusTarget());
                    $this->assertInstanceOf(ReviewMouseRouter::class, $view?->pointer());
                    $this->assertNull($view?->contextMenus());

                    // The conversation is selected: none of the thread verbs has a thread.
                    foreach (['r', 'x', 'o'] as $key) {
                        $tui->handleInput($key);
                    }
                    $this->assertSame($tui->getById('review-files'), $tui->getFocus(), 'nothing took the keys away');
                    $this->assertTrue($view?->isOpen());
                    $view?->open(); // already open: nothing to do

                    // The focus ring, both ways round — and into it from outside, at its start.
                    $tui->setFocus(Widgets::editor($tui));
                    $this->assertTrue($view?->cycleFocus(1));
                    $this->assertSame($tui->getById('review-files'), $tui->getFocus());
                    $this->assertTrue($view?->cycleFocus(-1));
                    $this->assertSame($tui->getById('review-diff'), $tui->getFocus(), 'no box to write in yet: two panes');
                    $tui->handleInput('c');
                    $this->assertSame($tui->getById('review-reply'), $tui->getFocus());
                    $view?->cycleFocus(1);
                    $this->assertSame($tui->getById('review-diff'), $tui->getFocus());
                    $view?->cycleFocus(1);
                    $tui->handleInput("\t");
                    $this->assertSame($tui->getById('review-reply'), $tui->getFocus());

                    // Esc keeps a draft and its box; with nothing written it takes the box away.
                    $tui->handleInput('d');
                    $tui->handleInput("\x1b");
                    $this->assertSame($tui->getById('review-diff'), $tui->getFocus(), 'where it was opened from');
                    $view?->cycleFocus(-1);
                    $this->assertSame($tui->getById('review-reply'), $tui->getFocus());
                    $tui->handleInput("\x7f");
                    $tui->handleInput("\x1b");
                    $view?->cycleFocus(-1);
                    $this->assertSame($tui->getById('review-files'), $tui->getFocus());

                    Services::resolve($ide, CommandRegistry::class)->run('review:copy_link');
                    $this->awaitToast($ide, message: 'This review has no link');
                    $this->assertSame('This review has no link', Toasts::last($ide), 'and nothing after it: no copy of no link');
                },
                300 => function (Tui $tui, VirtualTerminal $terminal) use ($project): void {
                    // Aim the box at a thread, then the agent deletes that thread: the box lets go.
                    $tui->setFocus($tui->getById('review-files'));
                    $tui->handleInput("\x1b[B");
                    $tui->handleInput('r');
                    $this->awaitPainted($tui, $terminal, needle: 'Reply to claude on src/A.php:2');
                    new Filesystem()->remove($project->path('.porta/reviews/agent/t0'));
                    $this->await(static fn (): bool => $tui->getById('review-files') === $tui->getFocus(), what: 'the box to go');
                    $this->assertSame('', Probe::get(Widgets::byId($tui, id: 'review-reply', class: ReplyBoxWidget::class), property: 'target'));
                },
                400 => function (Tui $tui, VirtualTerminal $terminal, Ide $ide) use ($project): void {
                    // The whole review goes: the pane empties, and no diff takes its place outside a repository.
                    new Filesystem()->remove($project->path('.porta/reviews'));
                    $this->awaitPainted($tui, $terminal, needle: 'This project is not a git repository');
                    $this->assertNull(Widgets::byId($tui, id: 'review-diff', class: ChangesetWidget::class)->currentPath(), 'the pane let go of the file it showed');
                    $tui->handleInput('c');
                    $this->awaitToast($ide, message: 'A comment needs a review, or changes that are not committed');
                    $this->assertSame('', Probe::get(Widgets::byId($tui, id: 'review-reply', class: ReplyBoxWidget::class), property: 'target'), 'nothing to write to');

                    $view = Services::resolve($ide, ViewRegistry::class)->find('review');
                    $view?->close();
                    $view?->close(); // already closed
                },
            ],
        );
    }

    public function testChoosingAReviewAndFilesOutsideTheProject(): void
    {
        \putenv('PATH=/nonexistent');
        $project = self::project();
        $project->write('.porta/reviews/other/t9/thread.json', content: '{"path":"src/A.php","line":1}');
        $project->write('.porta/reviews/other/t9/1--bot.md', content: 'Header?');
        $project->write('.porta/reviews/other/t8/thread.json', content: '{"path":"src/A.php","line":1,"lineText":"foreach ($items as $item) {"}');
        $project->write('.porta/reviews/other/t8/1--bot.md', content: 'Loop?');
        foreach (['t8/1--bot.md', 't8/thread.json', 't8'] as $name) {
            \touch($project->path('.porta/reviews/other/'.$name), \time() - 1000);
        }
        \touch($project->path('.porta/reviews/other/t9/1--bot.md'), \time() - 1000);
        \touch($project->path('.porta/reviews/other/t9'), \time() - 1000);
        \touch($project->path('.porta/reviews/other/t9/thread.json'), \time() - 1000);
        \touch($project->path('.porta/reviews/other'), \time() - 1000);
        $outside = new TempProject(['elsewhere.php' => "<?php\n"]);

        $this->runIde(
            $project,
            $project->path('src/A.php'),
            [
                200 => function (Tui $tui, VirtualTerminal $terminal, Ide $ide): void {
                    $marks = static fn (): array => Widgets::editor($tui)->decorations->commentMarks;
                    $this->await(static fn (): bool => [3 => 'claude: Use array_sum here.'] === $marks(), what: 'the newest review');
                    Services::resolve($ide, CommandRegistry::class)->run('review:choose');
                    $this->awaitPainted($tui, $terminal, needle: 'Local review: other');
                    $tui->handleInput("\x1b[B");
                    $tui->handleInput("\x1b[B");
                    $tui->handleInput("\x1b[B");
                    $tui->handleInput("\r");
                    $this->await(static fn (): bool => [0 => 'bot: Header?', 2 => 'bot: Loop?'] === $marks(), what: 'the one picked, each thread on its line — t8 found by its text');
                },
                300 => function (Tui $tui, $terminal, Ide $ide) use ($outside, $project): void {
                    // A file outside the project: no review is about it, and there is no line to comment on.
                    Services::resolve($ide, BufferService::class)->openFile($outside->path('elsewhere.php'), OpenFocus::Editor);
                    $this->await(static fn (): bool => [] === Widgets::editor($tui)->decorations->commentMarks, what: 'the other file, unmarked');
                    Services::resolve($ide, CommandRegistry::class)->run('review:comment_line');
                    $this->awaitToast($ide, message: 'Open a project file to comment on');
                    $this->assertSame('Open a project file to comment on', Toasts::last($ide), 'and nothing after it: no thread on no line');
                    Services::resolve($ide, BufferService::class)->openFile($project->path('src/A.php'), OpenFocus::Editor);
                    $this->await(static fn (): bool => [] !== Widgets::editor($tui)->decorations->commentMarks, what: 'back, marked again');
                },
            ],
        );
    }

    /** A settings edit acts at once: the display repaints, the poll re-arms, anything else re-reads the review. */
    public function testASettingsEditTakesEffectWithoutARestart(): void
    {
        \putenv('PATH=/nonexistent');
        $project = self::project();

        $this->runIde(
            $project,
            $project->path('src/A.php'),
            [
                200 => function (Tui $tui, $terminal, Ide $ide) use ($project): void {
                    $decorations = Widgets::editor($tui)->decorations;
                    $this->await(static fn (): bool => [] !== $decorations->commentMarks, what: 'the review loaded');
                    $lifecycle = Services::resolve($ide, PluginLifecycle::class);

                    // A thread lands on disk meanwhile: a display edit repaints what was read, it reads nothing.
                    $project->write('.porta/reviews/agent/t8/thread.json', content: '{"path":"src/A.php","line":2}');
                    $project->write('.porta/reviews/agent/t8/1--claude.md', content: 'Unread?');
                    $decorations->setCommentMarks([]);
                    $lifecycle->onPluginSettingChanged('review', key: 'editorDisplay', value: 'gutter');
                    $this->assertSame([3 => 'claude: Use array_sum here.'], $decorations->commentMarks, 'republished at once, and only that');

                    $lifecycle->onPluginSettingChanged('review', key: 'refreshSeconds', value: 0);

                    $project->write('.porta/reviews/agent/t9/thread.json', content: '{"path":"src/A.php","line":1}');
                    $project->write('.porta/reviews/agent/t9/1--claude.md', content: 'Header?');
                    $lifecycle->onPluginSettingChanged('review', key: 'provider', value: 'local'); // where reviews come from: re-read
                    $this->await(static fn (): bool => \array_key_exists(0, $decorations->commentMarks), what: 'the re-read');

                    $project->write('.porta/reviews/agent/t7/thread.json', content: '{"path":"src/A.php","line":3}');
                    $project->write('.porta/reviews/agent/t7/1--claude.md', content: 'Unread too?');
                    $decorations->setCommentMarks([]);
                    $lifecycle->onPluginSettingChanged('review', key: 'showResolved', value: true); // what is shown: repainted, not re-read
                    $this->assertArrayHasKey(0, $decorations->commentMarks, 'republished at once');
                    $this->assertArrayNotHasKey(2, $decorations->commentMarks, 'not re-read');
                },
            ],
        );
    }

    /**
     * An agent answers while the thread is on screen: the poll notices, and the
     * open pane shows the new comment without a key pressed — after the user's
     * own reply and a resolve, the sequence a real session had once missed.
     */
    public function testAnAgentsAnswerAppearsInTheOpenThread(): void
    {
        \putenv('PATH=/nonexistent');
        $project = self::project();
        $thread = $project->path('.porta/reviews/agent/t1');

        $this->runIde(
            $project,
            $project->path('src/A.php'),
            [
                200 => function (Tui $tui, VirtualTerminal $terminal, Ide $ide) use ($thread): void {
                    Services::resolve($ide, CommandRegistry::class)->run('review:open');
                    $this->awaitPainted($tui, $terminal, needle: 'Tidy the loop');
                    $tui->handleInput("\x1b[B");
                    $this->awaitPainted($tui, $terminal, needle: '$total += $item;');
                    $tui->handleInput('r');
                    $tui->handleInput('Done');
                    $tui->handleInput("\x1b[13;5u");
                    $this->await(static fn (): bool => 2 === \count((array) \glob($thread.'/*.md')), what: 'the reply');
                    $tui->handleInput('x');
                    $this->await(static fn (): bool => \file_exists($thread.'/resolved'), what: 'the resolve');
                    $this->awaitPainted($tui, $terminal, needle: 'Review (0 open)');

                    \file_put_contents($thread.'/20260929T100500Z--claude.md', data: "Thanks, resolved on my side too.\n");
                    $this->awaitPainted($tui, $terminal, needle: 'Thanks, resolved on my side too.');
                },
            ],
        );
    }

    /**
     * The view's panes host the floating layers: a menu dropdown opened over
     * the view is painted INTO them. Without it the app menu's dropdown showed
     * only its top edge — the panes painted over the rest.
     */
    /** The app menu floats over the Review window: its dropdown paints above the window's panes. */
    public function testAMenuDropdownPaintsOverTheViewsWindow(): void
    {
        \putenv('PATH=/nonexistent');
        $project = self::project();

        $this->runIde(
            $project,
            $project->path('src/A.php'),
            [
                200 => function (Tui $tui, VirtualTerminal $terminal, Ide $ide): void {
                    Services::resolve($ide, CommandRegistry::class)->run('review:open');
                    $this->awaitPainted($tui, $terminal, needle: 'Tidy the loop');
                    $tui->handleInput("\x1b[21~"); // F10, then ↓: the File dropdown
                    $tui->handleInput("\x1b[B");
                    $this->frame($tui);

                    $screen = $this->screenGrid($tui, $terminal);
                    $quitRow = $this->rowOf($screen, needle: 'Quit');
                    $this->assertNotNull($quitRow, 'the dropdown is on screen');
                    $window = Services::resolve($ide, ViewWindowPresenter::class)->box();
                    $this->assertInstanceOf(ModalBox::class, $window);
                    $this->assertTrue($window->contains($quitRow, $window->col + 1), 'it hangs down over the window, painted above it');
                    $this->assertTrue(Services::resolve($ide, ViewRegistry::class)->isOpen('review'), 'opening the menu leaves the window');
                    $tui->handleInput("\x1b");
                },
            ],
        );
    }

    /** The view's left column resizes as one: a drag on the separator widens the list and the reply box alike. */
    public function testTheSidebarResizesByItsSeparator(): void
    {
        \putenv('PATH=/nonexistent');
        $project = self::project();

        $this->runIde(
            $project,
            $project->path('src/A.php'),
            [
                200 => function (Tui $tui, VirtualTerminal $terminal, Ide $ide): void {
                    Services::resolve($ide, CommandRegistry::class)->run('review:open');
                    $this->awaitPainted($tui, $terminal, needle: 'Tidy the loop');
                    $this->frame($tui);
                    $separator = Services::resolve($ide, ViewRegions::class)->find('review')?->separator();
                    \assert(null !== $separator, description: 'the view minted its region');
                    $rect = Services::resolve($ide, Renderer::class)->getWidgetRect($separator);
                    \assert(null !== $rect, description: 'the separator was painted');
                    $list = Widgets::byId($tui, id: 'review-files', class: ReviewListWidget::class);
                    $before = $list->width();

                    $row = $rect->row + 3;
                    $tui->handleInput(\sprintf("\x1b[<35;%d;%dM", $rect->col + 1, $row)); // a bare move onto it first
                    $tui->handleInput(\sprintf("\x1b[<0;%d;%dM", $rect->col + 1, $row));
                    $tui->handleInput(\sprintf("\x1b[<32;%d;%dM", $rect->col + 11, $row));
                    $tui->handleInput(\sprintf("\x1b[<0;%d;%dm", $rect->col + 11, $row));
                    $this->frame($tui);

                    // Like every other divider, it thickens under the pointer before the drag
                    // — from its second row: the first is the inset beside the flush diff toolbar.
                    $this->assertStringContainsString(Glyphs::PANE_DIVIDER_ACTIVE, Paint::lines($separator, new RenderContext(1, 5))[1], 'heavy under the pointer, as the others are');
                    $this->assertSame($before + 10, $list->width(), 'the list follows the drag');
                    $this->assertSame($list->width(), Widgets::byId($tui, id: 'review-reply', class: ReplyBoxWidget::class)->width(), 'and the reply box with it');
                },
            ],
        );
    }

    /**
     * The view by mouse: a click on a file shows it, a click on Send sends,
     * and the toolbar's show-resolved toggle — a click, or `t` — brings the
     * resolved threads back, and persists; `s` lays the diff out side by side.
     */
    public function testTheViewAnswersTheMouseAndTheShowResolvedToggle(): void
    {
        \putenv('PATH=/nonexistent');
        $project = self::project();
        $project->write('.porta/reviews/agent/t0/thread.json', content: '{"path":"src/A.php","line":2}');
        $project->write('.porta/reviews/agent/t0/1--claude.md', content: 'Settled already.');
        $project->write('.porta/reviews/agent/t0/resolved', content: '');

        $this->runIde(
            $project,
            $project->path('src/A.php'),
            [
                200 => function (Tui $tui, VirtualTerminal $terminal, Ide $ide) use ($project): void {
                    Services::resolve($ide, CommandRegistry::class)->run('review:open');
                    $this->awaitPainted($tui, $terminal, needle: 'Review (1 open)');
                    $this->frame($tui);
                    $renderer = Services::resolve($ide, Renderer::class);
                    $click = static function (int $row, int $col) use ($tui): void {
                        $tui->handleInput(\sprintf("\x1b[<0;%d;%dM", $col, $row));
                        $tui->handleInput(\sprintf("\x1b[<0;%d;%dm", $col, $row));
                    };
                    $list = Widgets::byId($tui, id: 'review-files', class: ReviewListWidget::class);
                    $content = Widgets::byId($tui, id: 'review-diff', class: ChangesetWidget::class);
                    $shown = static fn (): string => \implode("\n", Paint::lines($content, new RenderContext(80, 60)));
                    $this->assertStringNotContainsString('Settled already.', $shown(), 'resolved: hidden to begin with');

                    // The list's fourth row is the file (title, status, conversation, the folder).
                    $at = $renderer->getWidgetRect($list);
                    \assert(null !== $at, description: 'the list was painted');
                    $click($at->row + 1, $at->col + 3); // the list's title: no entry, nothing happens
                    $click($at->row + 4, $at->col + 3); // the folder: none either
                    $this->assertSame('', $list->selectedPath());
                    $tui->setFocus($content);
                    $tui->handleInput(\sprintf("\x1b[<35;%d;%dM", $at->col + 3, $at->row + 5));
                    $this->assertSame(
                        4,
                        \array_search(true, \array_map(static fn (int $row): bool => $row === (Probe::get($list, property: 'hoveredIndex') + 2), \range(start: 0, end: 9)), strict: true),
                        'the entry under the pointer tints',
                    );
                    $click($at->row + 5, $at->col + 3);
                    $this->assertSame('src/A.php', $list->selectedPath());
                    $this->assertSame('src/A.php', $content->currentPath(), 'and the pane is on it');
                    $this->assertSame($list, $tui->getFocus(), 'a click focuses the pane it lands on');

                    $reply = Widgets::byId($tui, id: 'review-reply', class: ReplyBoxWidget::class);
                    $tui->handleInput('r');
                    $tui->handleInput('Clicked');
                    $this->frame($tui);
                    $box = $renderer->getWidgetRect($reply);
                    \assert(null !== $box, description: 'the reply box was painted');
                    $tui->handleInput(\sprintf("\x1b[<35;%d;%dM", $box->col + 5, $box->row + $reply->buttonRow() + 1)); // the pointer on the button
                    $this->frame($tui);
                    $this->assertSame($reply->buttonRow(), Probe::get($reply, property: 'hoveredIndex'), 'a ready button tints under the pointer');
                    $tui->setFocus($list);
                    $click($box->row + $reply->buttonRow() + 1, $box->col + 5); // its first row, boxed or compact
                    $this->await(static fn (): bool => 2 === \count((array) \glob($project->path('.porta/reviews/agent/t1/*.md'))), what: 'the click to send');
                    $this->assertSame($list, $tui->getFocus(), 'sent: the box is gone');

                    // The tag on the pane's title row.
                    $pane = $renderer->getWidgetRect($content);
                    \assert(null !== $pane, description: 'the pane was painted');
                    $window = Services::resolve($ide, ViewWindowPresenter::class)->box();
                    $this->assertInstanceOf(ModalBox::class, $window);
                    $this->assertSame($window->startRow + 1, $pane->row, 'the toolbar is flush under the title bar');
                    $this->assertSame($window->startRow + 2, $at->row, 'the list keeps the top row as its inset');
                    $title = AnsiUtils::stripAnsiCodes(Paint::lines($content, new RenderContext($pane->columns, $pane->rows))[0]);
                    $col = (int) \mb_strpos($title, needle: 'T show-resolved');
                    $this->assertGreaterThan(0, $col, 'the tag is drawn');
                    $tui->handleInput(\sprintf("\x1b[<35;%d;%dM", $pane->col + $col + 2, $pane->row + 1));
                    $click($pane->row + 1, $pane->col + $col + 2);
                    $this->frame($tui);
                    $this->assertSame($content, $tui->getFocus());
                    $this->assertStringContainsString('Settled already.', $shown(), 'shown now');
                    $this->assertTrue(
                        (bool) \json_decode((string) \file_get_contents($project->path('.porta.json')), associative: true, flags: \JSON_THROW_ON_ERROR)['plugins']['review']['showResolved'],
                        'and persisted, as the git toggles are',
                    );

                    $tui->setFocus($list);
                    $tui->handleInput('t');
                    $this->frame($tui);
                    $this->assertStringNotContainsString('Settled already.', $shown(), '`t` hides them again');
                    $tui->handleInput('s');
                    $this->frame($tui);
                    $this->assertStringContainsString('[S split]', $shown(), '`s` is the layout, and it persists too');
                    $this->assertTrue(
                        (bool) \json_decode((string) \file_get_contents($project->path('.porta.json')), associative: true, flags: \JSON_THROW_ON_ERROR)['plugins']['review']['diffSplit'],
                    );
                    $click($at->row + 3, $at->col + 3); // the first entry, right under the header: the conversation
                    $this->assertSame('', $list->selectedPath());

                    // The wheel: over the list it is the arrow keys, over the pane it scrolls the files, sideways only there.
                    $wheel = static fn (int $button, int $row, int $col) => $tui->handleInput(\sprintf("\x1b[<%d;%d;%dM", $button, $col, $row));
                    $wheel(65, $at->row + 5, $at->col + 3);
                    $this->assertSame('src/A.php', $list->selectedPath());
                    $wheel(66, $at->row + 5, $at->col + 3);
                    $this->assertSame('src/A.php', $list->selectedPath(), 'sideways is not up');
                    $wheel(64, $at->row + 5, $at->col + 3);
                    $this->assertSame('', $list->selectedPath());
                    $before = Probe::get(Probe::get($content, property: 'scroll'), property: 'list')->scroll();
                    $wheel(65, $pane->row + 5, $pane->col + 3);
                    $this->assertGreaterThanOrEqual($before, Probe::get(Probe::get($content, property: 'scroll'), property: 'list')->scroll());
                    $wheel(67, $pane->row + 5, $pane->col + 3);

                    $click(row: 40, col: 200); // off every pane of the view's: the pointer passes it on
                    $wheel(65, row: 1, col: 200);
                },
            ],
        );
    }

    /**
     * A repository with no review: what is not committed is what there is to
     * read, a comment on it starts a review, and once it is all committed the
     * last commit takes its place — where a comment has nowhere to go.
     */
    public function testWithoutAReviewTheLocalChangesAreShownAndACommentStartsOne(): void
    {
        $this->skipWithoutGit();
        \putenv('PATH='.\PORTA_TEST_PRISTINE_PATH);
        $project = new TempProject(['src/A.php' => "<?php\n\$a = 1;\n", '.porta.json' => self::CONFIG, '.gitignore' => ".porta/\n.porta.json\n"]);
        $project->initGit();
        $project->git('config', 'user.name', 'Ada Lovelace');
        $project->commitAll('first');
        $project->write('src/A.php', content: "<?php\n\$a = 2;\n");
        $project->write('src/New.php', content: "<?php\n");

        $this->runIde(
            $project,
            $project->path('src/A.php'),
            [
                200 => function (Tui $tui, VirtualTerminal $terminal, Ide $ide) use ($project): void {
                    Services::resolve($ide, CommandRegistry::class)->run('review:open');
                    $this->awaitPainted($tui, $terminal, needle: 'Local changes');
                    $list = Widgets::byId($tui, id: 'review-files', class: ReviewListWidget::class);
                    $content = Widgets::byId($tui, id: 'review-diff', class: ChangesetWidget::class);
                    $this->assertSame('src/A.php', $content->currentPath());

                    // Saved from outside: the view follows the working copy.
                    $project->write('src/Later.php', content: "<?php\n");
                    Services::resolve($ide, EventDispatcherInterface::class)->dispatch(new WorkingTreeChanged());
                    $this->await(static fn (): bool => $list->selectPath('src/Later.php'), what: 'the new file');
                    $list->selectPath('src/A.php');

                    $tui->handleInput('v'); // viewed: folded, and on to the next
                    $this->assertSame('src/Later.php', $list->selectedPath(), 'the list follows the pane');
                    $this->assertStringContainsString('src/A.php', (string) \file_get_contents($project->path('.porta/review-viewed.json')));
                    $tui->handleInput('p');
                    $tui->handleInput('v');

                    $tui->setFocus($content);
                    $tui->handleInput(']');
                    $tui->handleInput("\x1b[B"); // past the deleted line, to the added one
                    $tui->handleInput('c');
                    $this->awaitPainted($tui, $terminal, needle: 'New comment on src/A.php:2');
                    $tui->handleInput('Why two?');
                    $tui->handleInput("\x1b[13;5u");
                    $this->awaitPainted($tui, $terminal, needle: 'Review (1 open)');
                    $this->assertSame($content, $tui->getFocus());
                    $thread = (string) \json_encode(
                        \array_map(static fn (string $f): string => (string) \file_get_contents($f), (array) \glob($project->path('.porta/reviews/Ada-Lovelace/*/thread.json'))),
                        \JSON_THROW_ON_ERROR,
                    );
                    $this->assertStringContainsString('$a = 2;', $thread, 'under a name a directory can have');
                },
                300 => function (Tui $tui, VirtualTerminal $terminal, Ide $ide) use ($project): void {
                    new Filesystem()->remove($project->path('.porta/reviews'));
                    $project->commitAll('all of it');
                    Services::resolve($ide, CommandRegistry::class)->run('review:refresh');
                    $this->awaitPainted($tui, $terminal, needle: 'all of it');
                    $tui->handleInput('c');
                    $this->awaitToast($ide, message: 'A comment needs a review, or changes that are not committed');
                    $this->assertSame('', Probe::get(Widgets::byId($tui, id: 'review-reply', class: ReplyBoxWidget::class), property: 'target'));
                    $tui->handleInput('o');
                    $this->await(static fn (): bool => !Services::resolve($ide, ViewRegistry::class)->isOpen('review'), what: 'a file with no line under the caret to open too');
                },
            ],
        );
    }

    /** A mark that cannot be written is not shown as if it had been. */
    public function testAViewedMarkThatCannotBeKeptIsSaid(): void
    {
        $this->skipWithoutGit();
        \putenv('PATH='.\PORTA_TEST_PRISTINE_PATH);
        $elsewhere = new TempProject(['kept' => 'mine']);
        $project = new TempProject(['src/A.php' => "<?php\n", '.porta.json' => self::CONFIG, '.gitignore' => ".porta/\n.porta.json\n"]);
        $project->initGit();
        $project->commitAll('first');
        new Filesystem()->mkdir($project->path('.porta'));
        \symlink($elsewhere->path('kept'), $project->path('.porta/review-viewed.json'));

        $this->runIde(
            $project,
            $project->path('src/A.php'),
            [
                200 => function (Tui $tui, VirtualTerminal $terminal, Ide $ide): void {
                    Services::resolve($ide, CommandRegistry::class)->run('review:open');
                    $this->awaitPainted($tui, $terminal, needle: '0/2 viewed');
                    $list = Widgets::byId($tui, id: 'review-files', class: ReviewListWidget::class);
                    $this->await(static fn (): bool => 'src/A.php' === $list->selectedPath(), what: 'the file');
                    $tui->handleInput('v');
                    $this->awaitToast($ide, message: 'Could not remember what you have viewed');
                    $this->assertStringContainsString('0/2 viewed', AnsiUtils::stripAnsiCodes($terminal->getOutput()));
                },
            ],
        );
        $this->assertSame('mine', \file_get_contents($elsewhere->path('kept')));
    }

    /** Opened on a range, the view shows that range and no review — until a review is asked for again. */
    public function testARangeAskedForIsShownWithoutTheReview(): void
    {
        $this->skipWithoutGit();
        \putenv('PATH='.\PORTA_TEST_PRISTINE_PATH);
        $project = self::project();
        $project->write('.gitignore', content: ".porta/\n.porta.json\n");
        $project->initGit('main');
        $project->commitAll('first');
        $project->write('src/B.php', content: "<?php\n");
        $project->commitAll('second');

        $this->runIde(
            $project,
            $project->path('src/A.php'),
            [
                200 => function (Tui $tui, VirtualTerminal $terminal, Ide $ide): void {
                    $this->await(static fn (): bool => [] !== Widgets::editor($tui)->decorations->commentMarks, what: 'the review loaded');
                    $view = Services::resolve($ide, ViewRegistry::class)->find('review');
                    $this->assertInstanceOf(ReviewViewController::class, $view);
                    $view->openOn(new Target(TargetKind::Commit, 'HEAD'));
                    $list = Widgets::byId($tui, id: 'review-files', class: ReviewListWidget::class);
                    $this->awaitPainted($tui, $terminal, needle: 'second');
                    $this->await(static fn (): bool => 'src/B.php' === $list->selectedPath(), what: 'the commit\'s file');
                    $this->assertFalse($list->selectPath(ReviewListWidget::CONVERSATION), 'no review is of it');
                    $tui->handleInput('c');
                    $this->awaitToast($ide, message: 'A comment needs a review, or changes that are not committed');

                    $view->openOn(new Target(TargetKind::Commit, 'nowhere'));
                    $this->awaitPainted($tui, $terminal, needle: 'git could not read nowhere');
                    $view->openOn(new Target(TargetKind::Commit, 'nowhere')); // the same: nothing to do

                    // Closed before the changes were read: the next opening is not for it.
                    $view->showThread('t1');
                    $this->assertSame('t1', Probe::get($view, property: 'wantedThread'), 'not read yet');
                    $view->close();
                    $this->assertNull(Probe::get($view, property: 'wantedThread'));

                    $view->showThread('t1');
                    $this->awaitPainted($tui, $terminal, needle: 'Use array_sum here.');
                    $this->await(static fn (): bool => 'src/A.php' === $list->selectedPath(), what: 'the thread\'s file');
                },
            ],
        );
    }

    /** What `porta review` hands over: the view is there once the IDE is, on that range, and nothing started from here inherits it. */
    public function testTheIdeOpensOnWhatTheCommandNamed(): void
    {
        $this->skipWithoutGit();
        \putenv('PATH='.\PORTA_TEST_PRISTINE_PATH);
        $project = self::project();
        $project->write('.gitignore', content: ".porta/\n.porta.json\n");
        $project->initGit('main');
        $project->commitAll('first');
        $project->git('checkout', '-q', '-b', 'topic');
        $project->write('src/B.php', content: "<?php\n");
        $project->commitAll('second');
        \putenv(Target::VARIABLE.'=branch:main');

        try {
            $this->runIde(
                $project,
                $project->path('src/A.php'),
                [
                    200 => function (Tui $tui, VirtualTerminal $terminal, Ide $ide): void {
                        $this->assertFalse(\getenv(Target::VARIABLE), 'read once');
                        $this->awaitPainted($tui, $terminal, needle: 'This branch against main');
                        $list = Widgets::byId($tui, id: 'review-files', class: ReviewListWidget::class);
                        $this->await(static fn (): bool => 'src/B.php' === $list->selectedPath(), what: 'the branch\'s file');
                        $this->assertSame($list, $tui->getFocus());
                        $tui->handleInput("\x1b");
                        $this->assertFalse(Services::resolve($ide, ViewRegistry::class)->isOpen('review'), 'Esc is the IDE');
                    },
                ],
            );
        } finally {
            \putenv(Target::VARIABLE);
        }
    }

    /** A comment meant for a review of one's own does not go to one that turned up while it was written. */
    public function testACommentIsNotSentToAReviewThatAppearedMeanwhile(): void
    {
        $this->skipWithoutGit();
        \putenv('PATH='.\PORTA_TEST_PRISTINE_PATH);
        $project = new TempProject(['src/A.php' => "<?php\n\$a = 1;\n", '.porta.json' => self::CONFIG, '.gitignore' => ".porta/\n.porta.json\n"]);
        $project->initGit();
        $project->commitAll('first');
        $project->write('src/A.php', content: "<?php\n\$a = 2;\n");

        $this->runIde(
            $project,
            $project->path('src/A.php'),
            [
                200 => function (Tui $tui, VirtualTerminal $terminal, Ide $ide) use ($project): void {
                    Services::resolve($ide, CommandRegistry::class)->run('review:open');
                    $this->awaitPainted($tui, $terminal, needle: 'Local changes');
                    $list = Widgets::byId($tui, id: 'review-files', class: ReviewListWidget::class);
                    $this->await(static fn (): bool => 'src/A.php' === $list->selectedPath(), what: 'the file');
                    $tui->handleInput('c');
                    $tui->handleInput('Note to self');

                    $project->write('.porta/reviews/agent/review.json', content: '{"title":"Theirs"}');
                    Services::resolve($ide, CommandRegistry::class)->run('review:refresh');
                    $this->awaitPainted($tui, $terminal, needle: 'Theirs');
                    $sent = static fn (): array => (array) \glob($project->path('.porta/reviews/*/conversation/*.md'));

                    $tui->handleInput("\x1b[13;5u");
                    $this->awaitToast($ide, message: 'This would go to agent now — send it again to do that');
                    $this->assertSame([], $sent(), 'nothing written');
                    $tui->handleInput("\x1b[13;5u"); // the draft is still there, and now it is meant
                    $this->await(static fn (): bool => [] !== $sent(), what: 'the comment');
                    $this->assertStringContainsString('/agent/', (string) $sent()[0]);
                },
            ],
        );
    }

    /** F5 reads a branch again after a commit; a deleted file has nothing to open; a file opened by itself keeps its caret. */
    public function testABranchIsReadAgainAndOpeningAFileLeavesTheOthersAlone(): void
    {
        $this->skipWithoutGit();
        \putenv('PATH='.\PORTA_TEST_PRISTINE_PATH);
        $project = new TempProject(['src/A.php' => "<?php\n\n\n\$a = 1;\n", 'src/Old.php' => "<?php\n", '.porta.json' => self::CONFIG, '.gitignore' => ".porta/\n.porta.json\n"]);
        $project->initGit('main');
        $project->commitAll('first');
        $project->git('checkout', '-q', '-b', 'topic');
        \unlink($project->path('src/Old.php'));
        $project->write('src/A.php', content: "<?php\n\n\n\$a = 2;\n");
        $project->commitAll('second');

        $this->runIde(
            $project,
            $project->path('src/A.php'),
            [
                200 => function (Tui $tui, VirtualTerminal $terminal, Ide $ide) use ($project): void {
                    Widgets::editor($tui)->jumpTo(2, utf16Col: 0);
                    $view = Services::resolve($ide, ViewRegistry::class)->find('review');
                    $this->assertInstanceOf(ReviewViewController::class, $view);
                    $view->openOn(new Target(TargetKind::Branch, 'main'));
                    $list = Widgets::byId($tui, id: 'review-files', class: ReviewListWidget::class);
                    $content = Widgets::byId($tui, id: 'review-diff', class: ChangesetWidget::class);
                    $this->await(static fn (): bool => $content->showSection('src/Old.php'), what: 'the files');
                    $tui->handleInput('o');
                    $this->awaitToast($ide, message: 'This file is not in the project');
                    $this->assertTrue($view->isOpen());

                    $project->write('src/New.php', content: "<?php\n");
                    $project->commitAll('third');
                    $tui->handleInput('R');
                    $this->await(static fn (): bool => $list->selectPath('src/New.php'), what: 'the new commit\'s file');

                    $project->write('src/Newer.php', content: "<?php\n");
                    $project->commitAll('fourth');
                    $view->workingTreeChanged();
                    $this->await(static fn (): bool => $list->selectPath('src/Newer.php'), what: 'and by itself, when git moves');

                    $content->showSection('src/A.php');
                    $tui->handleInput('o');
                    $this->await(static fn (): bool => !$view->isOpen(), what: 'the view to close');
                    $this->assertSame(2, Widgets::editor($tui)->getDocument()->cursorLine, 'where it was');
                },
            ],
        );
    }

    /** The local changes, chosen though a review is there: a comment on them starts one of its own. */
    public function testTheLocalChangesAreChosenBesideAReview(): void
    {
        $this->skipWithoutGit();
        \putenv('PATH='.\PORTA_TEST_PRISTINE_PATH);
        $project = self::project();
        $project->write('.gitignore', content: ".porta/\n.porta.json\n");
        $project->initGit();
        $project->git('config', 'user.name', 'Ada');
        $project->commitAll('first');
        $project->write('src/B.php', content: "<?php\n");

        $this->runIde(
            $project,
            $project->path('src/A.php'),
            [
                200 => function (Tui $tui, VirtualTerminal $terminal, Ide $ide) use ($project): void {
                    $this->await(static fn (): bool => [] !== Widgets::editor($tui)->decorations->commentMarks, what: 'the review loaded');
                    Services::resolve($ide, CommandRegistry::class)->run('review:choose');
                    $this->awaitPainted($tui, $terminal, needle: 'Local review: agent');
                    $tui->handleInput("\x1b[B");
                    $tui->handleInput("\r");
                    $list = Widgets::byId($tui, id: 'review-files', class: ReviewListWidget::class);
                    $this->await(static fn (): bool => 'src/B.php' === $list->selectedPath(), what: 'the file not committed');
                    $this->assertFalse($list->selectPath(ReviewListWidget::CONVERSATION), 'none of the review\'s conversation');

                    // Still what is shown when the working copy moves, and read again.
                    $project->write('src/C.php', content: "<?php\n");
                    Services::resolve($ide, EventDispatcherInterface::class)->dispatch(new WorkingTreeChanged());
                    $this->await(static fn (): bool => $list->selectPath('src/C.php'), what: 'the new file');

                    $tui->handleInput('c');
                    $this->awaitPainted($tui, $terminal, needle: 'Comment on Local changes');
                    $tui->handleInput('Both new');
                    $tui->handleInput("\x1b[13;5u");
                    $this->await(static fn (): bool => [] !== (array) \glob($project->path('.porta/reviews/Ada/conversation/*.md')), what: 'a review of its own');
                    $this->assertSame([], (array) \glob($project->path('.porta/reviews/agent/conversation/*.md')), 'and not a word in the agent\'s');
                },
            ],
        );
    }

    /** At 80 columns there is room for one pane: the one with the keys has it. */
    public function testOnANarrowTerminalThePaneWithTheKeysHasTheWindow(): void
    {
        \putenv('PATH=/nonexistent');
        $project = self::project();

        $this->runIde(
            $project,
            $project->path('src/A.php'),
            [
                200 => function (Tui $tui, VirtualTerminal $terminal, Ide $ide): void {
                    Services::resolve($ide, CommandRegistry::class)->run('review:open');
                    $list = Widgets::byId($tui, id: 'review-files', class: ReviewListWidget::class);
                    $content = Widgets::byId($tui, id: 'review-diff', class: ChangesetWidget::class);
                    $this->awaitPainted($tui, $terminal, needle: 'Tidy the loop');
                    $renderer = Services::resolve($ide, Renderer::class);
                    $columns = static fn (): ?int => $renderer->getWidgetRect($content)?->columns;
                    $whole = $renderer->getWidgetRect($list)?->columns;
                    $this->assertNotNull($whole);
                    $this->assertNull($columns(), 'the list has it');

                    $tui->handleInput("\t");
                    $this->awaitPainted($tui, $terminal, needle: '‹ Files');
                    $this->assertSame($content, $tui->getFocus());
                    $this->assertNull($renderer->getWidgetRect($list), 'not there to be clicked either');
                    $this->assertSame($whole, $columns(), 'the whole window, as the list had');

                    // The pointer's way back, where the title row says so.
                    $rect = $renderer->getWidgetRect($content);
                    \assert(null !== $rect, description: 'drawn');
                    $tui->handleInput(\sprintf("\x1b[<0;%d;%dM", $rect->col + 3, $rect->row + 1));
                    $this->await(static fn (): bool => $list === $tui->getFocus() && null === $columns(), what: 'the list again');

                    // What is asked of the list and is in the diffs goes there.
                    $there = function (string $what) use ($tui, $list, $content, $columns): void {
                        $this->await(static fn (): bool => $content === $tui->getFocus() && null !== $columns(), what: $what);
                        $tui->setFocus($list);
                        $this->await(static fn (): bool => null === $columns(), what: 'the list after '.$what);
                    };
                    $list->selectPath('src/A.php');
                    $tui->handleInput('v');
                    $this->frame($tui);
                    $this->assertSame($list, $tui->getFocus(), 'a mark is the list\'s to show');
                    $tui->handleInput('v');
                    $tui->handleInput("\r");
                    $there('the file picked');
                    $tui->handleInput('N');
                    $there('the next conversation');
                    $tui->handleInput('t');
                    $tui->handleInput('s');
                    $this->frame($tui);
                    $this->assertSame($list, $tui->getFocus(), 'a switch lays the rows out anew, and goes nowhere');

                    // The menu gives the keys back to the pane that is there.
                    $tui->setFocus($content);
                    $this->await(static fn (): bool => null !== $columns(), what: 'the diffs');
                    $view = Services::resolve($ide, ViewRegistry::class)->find('review');
                    $this->assertInstanceOf(ReviewViewController::class, $view);
                    $this->assertSame($content, $view->focusTarget());
                    $view->close();
                    $view->showThread('t1');
                    $this->awaitPainted($tui, $terminal, needle: 'Use array_sum here.');
                    $this->assertSame($content, $tui->getFocus(), 'a conversation asked for is on screen');

                    // Reached while a menu has the keys, it is there when the menu closes.
                    $tui->setFocus($list);
                    $this->await(static fn (): bool => null === $columns(), what: 'the list');
                    $tui->setFocus(Widgets::editor($tui));
                    $view->showThread('t1');
                    $this->assertSame($content, $view->focusTarget());
                    $tui->setFocus($list);
                    $this->await(static fn (): bool => null === $columns(), what: 'the list once more');
                    $tui->setFocus(Widgets::editor($tui));
                    $this->assertSame($list, $view->focusTarget(), 'the next menu is another matter');
                },
            ],
            columns: 80,
        );
    }
}
