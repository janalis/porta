<?php

declare(strict_types=1);

namespace Porta\Tests\Unit\Desktop;

use PHPUnit\Framework\Attributes\After;
use PHPUnit\Framework\TestCase;
use Porta\Desktop\DesktopProtocol;
use Porta\Desktop\DesktopSession;
use Porta\Desktop\SystemMenu;
use Porta\Editor\BufferManager;
use Porta\Event\RunFinished;
use Porta\Event\SettingsRowsStale;
use Porta\Event\ThemeChanged;
use Porta\Settings\SettingsController;
use Porta\Settings\SettingsRow;
use Porta\Settings\SettingsViewController;
use Porta\Tests\Support\BootsIde;
use Porta\Tests\Support\Probe;
use Porta\Tests\Support\PumpsLoop;
use Porta\Tests\Support\Services;
use Porta\Widget\FileTreeWidget;
use Porta\Widget\MenuBarWidget;
use Porta\Widget\Settings\SettingsFormWidget;
use Porta\Workbench\Menu\Menu;
use Porta\Workbench\Menu\MenuItem;
use Porta\Workbench\View\ViewRegistry;
use Porta\Workbench\WorkbenchActions;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\Tui\Event\InputEvent;
use Symfony\Component\Tui\Render\RenderContext;
use Symfony\Component\Tui\Tui;

/** The window's close button against a booted IDE, spoken as `desktop/contract/protocol.json` defines it. */
final class DesktopProtocolTest extends TestCase
{
    use BootsIde;
    use PumpsLoop;

    /** @var array{examples: array{token: string, root: string, close: string, ready: string, accepted: string, closing: string, open: string, openPath: string, appearance: string, state: string, notify: string, notifyText: string}} */
    private array $contract;

    #[\Override]
    protected function setUp(): void
    {
        /** @var array{examples: array{token: string, root: string, close: string, ready: string, accepted: string, closing: string, open: string, openPath: string, appearance: string, state: string, notify: string, notifyText: string}} $contract */
        $contract = \json_decode((string) \file_get_contents(\dirname(__DIR__, levels: 3).'/desktop/contract/protocol.json'), associative: true, flags: \JSON_THROW_ON_ERROR);
        $this->contract = $contract;
        $this->appearanceBefore = \getenv(DesktopSession::APPEARANCE);
    }

    /** What the environment held before: a report of the window's look rewrites it. */
    private string|false $appearanceBefore = false;

    #[After]
    protected function leaveDesktopMode(): void
    {
        if ($this->booted) {
            Services::resolve($this->ide, Tui::class)->stop();
        }
        \putenv(DesktopSession::FLAG);
        \putenv(DesktopSession::TOKEN);
        \putenv(DesktopSession::MENU);
        // A report of the window's look writes it for a Porta started from this one.
        \putenv(false === $this->appearanceBefore ? DesktopSession::APPEARANCE : DesktopSession::APPEARANCE.'='.$this->appearanceBefore);
    }

    private function bootSystemMenu(): DesktopProtocol
    {
        \putenv(DesktopSession::MENU.'=system');

        return $this->bootDesktop();
    }

    /** @return array{generation: string, menus: list<array{title: string, items: list<array{label: string, shortcut: string, separator: bool, enabled: bool, checked: ?bool}>}>} */
    private function sentMenus(): array
    {
        $this->assertSame(1, \preg_match('/;menu;([A-Za-z0-9+\/=]+)\x1b/', $this->terminal->getOutput(), $sent), 'the menus were sent');

        /** @var array{generation: string, menus: list<array{title: string, items: list<array{label: string, shortcut: string, separator: bool, enabled: bool, checked: ?bool}>}>} */
        return \json_decode((string) \base64_decode($sent[1], strict: true), associative: true, flags: \JSON_THROW_ON_ERROR);
    }

    private function bootDesktop(): DesktopProtocol
    {
        \putenv(DesktopSession::FLAG.'=1');
        \putenv(DesktopSession::TOKEN.'='.$this->contract['examples']['token']);
        $this->bootIde(['composer.json' => '{}', 'a.php' => "<?php\n", 'src/b.php' => "<?php\n"]);
        $this->terminal->clearOutput();

        return Services::resolve($this->ide, DesktopProtocol::class);
    }

    private function stopped(): bool
    {
        return false === Services::resolve($this->ide, Tui::class)->isRunning();
    }

    private function makeDirty(): void
    {
        $buffers = Services::resolve($this->ide, BufferManager::class);
        $buffers->open($this->project->path('a.php'), content: "<?php\n")->document->insert('x');
        $this->assertSame(1, $buffers->dirtyCount());
    }

    public function testTheIdeBootsInTheWindowsLookWhenNoThemeWasChosen(): void
    {
        $this->bootIde(desktop: new DesktopSession(active: true, token: $this->contract['examples']['token'], appearance: 'light'));

        $this->assertSame('light', $_ENV['PORTA_THEME'], 'not dark first and light a moment later');
        $this->assertSame('light', Services::resolve($this->ide, SettingsController::class)->choice('theme'), 'and Settings says what was drawn');
    }

    public function testACleanIdeSaysItIsClosingAndStops(): void
    {
        $protocol = $this->bootDesktop();
        $tui = Services::resolve($this->ide, Tui::class);
        $tui->start();
        $event = new InputEvent($this->contract['examples']['close']);

        $protocol->onInput($event);

        $this->assertTrue($event->isPropagationStopped());
        $this->assertStringContainsString($this->contract['examples']['closing'], $this->terminal->getOutput());
        $this->assertTrue($this->stopped());
    }

    public function testUnsavedWorkKeepsTheWindowOpenUntilTheCloseIsRepeated(): void
    {
        $protocol = $this->bootDesktop();
        $this->makeDirty();
        $tui = Services::resolve($this->ide, Tui::class);
        $tui->start();

        $protocol->onInput(new InputEvent($this->contract['examples']['close']));

        $this->assertStringContainsString($this->contract['examples']['accepted'], $this->terminal->getOutput());
        $this->assertStringNotContainsString($this->contract['examples']['closing'], $this->terminal->getOutput());
        $this->assertFalse($this->stopped());

        $protocol->onInput(new InputEvent($this->contract['examples']['close']));

        $this->assertStringContainsString($this->contract['examples']['closing'], $this->terminal->getOutput());
        $this->assertTrue($this->stopped());
    }

    public function testAForgedTokenIsSwallowedAndDoesNothing(): void
    {
        $protocol = $this->bootDesktop();
        $tui = Services::resolve($this->ide, Tui::class);
        $tui->start();
        $this->terminal->clearOutput();
        $forged = \str_replace($this->contract['examples']['token'], \str_repeat('f', times: 32), $this->contract['examples']['close']);
        $event = new InputEvent($forged);

        $protocol->onInput($event);

        $this->assertTrue($event->isPropagationStopped());
        $this->assertStringNotContainsString('porta-desktop', $this->terminal->getOutput());
        $this->assertFalse($this->stopped());
    }

    public function testOtherInputPassesThrough(): void
    {
        $protocol = $this->bootDesktop();
        $event = new InputEvent('a');

        $protocol->onInput($event);

        $this->assertFalse($event->isPropagationStopped());
    }

    public function testReadyNamesTheWindowAfterTheProject(): void
    {
        $protocol = $this->bootDesktop();

        $protocol->announceReady($this->contract['examples']['root']);

        $this->assertStringContainsString("\x1b]0;shop — Porta\x07", $this->terminal->getOutput());
        $this->assertStringContainsString($this->contract['examples']['ready'], $this->terminal->getOutput());
    }

    public function testReadyWaitsForTheLoopSoTheTerminalHearsTheResizeThatFollows(): void
    {
        $protocol = $this->bootDesktop();

        $protocol->announceReadyOnceStarted($this->contract['examples']['root']);
        $this->assertStringNotContainsString($this->contract['examples']['ready'], $this->terminal->getOutput(), 'not before the loop runs');

        $terminal = $this->terminal;
        $ready = $this->contract['examples']['ready'];
        // The terminal is captured as the object it is: each call reads its output as it is then.
        $this->await(static fn (): bool => \str_contains($terminal->getOutput(), $ready), what: 'ready, once the loop runs');
    }

    public function testABootThatFailsBeforeTheLoopNeverSaysReady(): void
    {
        $protocol = $this->bootDesktop();

        $protocol->announceReadyOnceStarted($this->contract['examples']['root']);
        $protocol->detach();
        $this->pump(0.1);

        $this->assertStringNotContainsString($this->contract['examples']['ready'], $this->terminal->getOutput(), 'the next project\'s window would hear it');
    }

    public function testTheRealInputPathReachesTheProtocolInDesktopMode(): void
    {
        $this->bootDesktop();
        Services::resolve($this->ide, Tui::class)->start();

        $this->terminal->simulateInput($this->contract['examples']['close']);

        $this->assertStringContainsString($this->contract['examples']['closing'], $this->terminal->getOutput());
    }

    public function testATerminalLaunchNeitherAnswersNorNamesTheWindow(): void
    {
        $this->bootIde();
        $this->terminal->clearOutput();
        Services::resolve($this->ide, DesktopProtocol::class)->announceReady('/work/shop');
        Services::resolve($this->ide, Tui::class)->start();

        $this->terminal->simulateInput($this->contract['examples']['close']);
        // A terminal session has no token: an empty one must not pass for it.
        $this->terminal->simulateInput("\x1b]7777;porta-desktop;;close\x1b\\");

        $this->assertStringNotContainsString('porta-desktop;', $this->terminal->getOutput());
        $this->assertStringNotContainsString('shop — Porta', $this->terminal->getOutput());
        $this->assertFalse($this->stopped());
    }

    public function testTheSystemMenuTakesOverFromTheWindowsOwnBar(): void
    {
        $protocol = $this->bootSystemMenu();
        $menuBar = Services::resolve($this->ide, MenuBarWidget::class);

        $this->assertTrue($menuBar->usesSystemMenu());
        $this->assertSame([], $menuBar->render(new RenderContext(80, rows: 24)));
        /** @var WorkbenchActions $actions */
        $actions = Probe::get($protocol, 'actions');
        $actions->openMenu();
        $this->assertFalse($menuBar->isOpen(), 'F10 has no bar to open');
    }

    public function testAHostWithoutASystemMenuKeepsTheBarAndIsSentNoMenus(): void
    {
        $protocol = $this->bootDesktop();

        $protocol->announceReady('/work/shop');

        $this->assertFalse(Services::resolve($this->ide, MenuBarWidget::class)->usesSystemMenu());
        $this->assertNotSame([], Services::resolve($this->ide, MenuBarWidget::class)->render(new RenderContext(80, rows: 24)));
        $this->assertStringNotContainsString(';menu;', $this->terminal->getOutput());
    }

    public function testTheMenusReachTheHostAsPlainTextOnceUntilTheyChange(): void
    {
        $protocol = $this->bootSystemMenu();

        $protocol->announceReady('/work/shop');
        $menus = $this->sentMenus();
        $protocol->detach();

        $this->assertNotSame([], $menus['menus']);
        $this->assertStringNotContainsString("\x1b", (string) \json_encode($menus, \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_UNICODE));
        $this->terminal->clearOutput();
        $this->assertNull(Services::resolve($this->ide, SystemMenu::class)->changes(), 'nothing changed');
    }

    public function testAChoiceRunsTheItemAndAStaleOneDoesNot(): void
    {
        $protocol = $this->bootSystemMenu();
        $ran = 0;
        $menuBar = Services::resolve($this->ide, MenuBarWidget::class);
        $menuBar->setMenus([new Menu('File', [new MenuItem('Go', '', static function () use (&$ran): void {
            ++$ran;
        })])]);
        $protocol->announceReady('/work/shop');
        $generation = $this->sentMenus()['generation'];
        $protocol->detach();
        $choice = fn (string $generation, int $item = 0): InputEvent => new InputEvent("\x1b]7777;porta-desktop;{$this->contract['examples']['token']};menu;{$generation};0;{$item}\x1b\\");

        $tui = Services::resolve($this->ide, Tui::class);
        $tui->processRender();
        $protocol->onInput($choice($generation));
        $this->assertSame(1, $ran);
        $this->assertTrue(Probe::get($tui, 'renderRequested'), 'what the item changed gets painted');

        $protocol->onInput($choice('00ff'));
        $protocol->onInput($choice($generation, item: 9));
        $this->assertSame(1, $ran, 'a rebuilt menu, or an item that is not there');
    }

    public function testAChoiceIsRefusedWithoutASystemMenuOrTheToken(): void
    {
        $protocol = $this->bootDesktop();
        $ran = 0;
        $menuBar = Services::resolve($this->ide, MenuBarWidget::class);
        $menuBar->setMenus([new Menu('File', [new MenuItem('Go', '', static function () use (&$ran): void {
            ++$ran;
        })])]);
        $generation = \json_decode((string) \base64_decode((string) new SystemMenu($menuBar)->changes(), strict: true), associative: true, flags: \JSON_THROW_ON_ERROR)['generation'];

        $protocol->onInput(new InputEvent("\x1b]7777;porta-desktop;{$this->contract['examples']['token']};menu;{$generation};0;0\x1b\\"));

        $this->assertSame(0, $ran);
    }

    public function testADisabledItemIsNotRunByTheSystemMenu(): void
    {
        $menuBar = new MenuBarWidget();
        $ran = 0;
        $menuBar->setMenus([new Menu('File', [
            MenuItem::separator(),
            new MenuItem(
                'Off',
                '',
                static function () use (&$ran): void {
                    ++$ran;
                },
                isEnabled: static fn (): bool => false,
            ),
        ])]);

        $menuBar->runMenuItem(0, 0);
        $menuBar->runMenuItem(0, 1);
        $menuBar->runMenuItem(5, 0);

        $this->assertSame(0, $ran);
    }

    private function request(string $message): InputEvent
    {
        return new InputEvent("\x1b]7777;porta-desktop;{$this->contract['examples']['token']};{$message}\x1b\\");
    }

    public function testTheWindowIsToldHowManyFilesAreUnsaved(): void
    {
        $protocol = $this->bootDesktop();
        $protocol->announceReady($this->project->dir);
        $this->assertStringContainsString(';state;0'."\x1b\\", $this->terminal->getOutput());
        $this->terminal->clearOutput();

        Services::resolve($this->ide, BufferManager::class)->open($this->project->path('a.php'), content: "<?php\n")->document->insert('x');
        // Several polls: a count that has not changed again must not be sent again.
        $this->pump(0.9);
        $protocol->detach();

        $this->assertStringContainsString(';state;1'."\x1b\\", $this->terminal->getOutput());
        $this->assertSame(1, \substr_count($this->terminal->getOutput(), needle: ';state;'), 'told once per change, not per poll');
    }

    public function testAFileOfThisProjectOpensHere(): void
    {
        $protocol = $this->bootDesktop();

        $protocol->onInput($this->request('open;'.\base64_encode($this->project->path('a.php'))));

        $this->assertSame(\realpath($this->project->path('a.php')), Services::resolve($this->ide, BufferManager::class)->active()?->path);
        $this->assertNull($this->ide->reopenAt());
    }

    public function testAFolderOfThisProjectIsShownInTheTreeNotOpenedAsAProject(): void
    {
        $protocol = $this->bootDesktop();

        $protocol->onInput($this->request('open;'.\base64_encode($this->project->path('src'))));

        $this->assertSame($this->project->path('src'), Services::resolve($this->ide, FileTreeWidget::class)->selectedNode()?->path);
        $this->assertNull($this->ide->reopenAt(), 'the project stays the one it is');
    }

    public function testTheSystemAppearanceIsFollowedUntilAThemeIsChosen(): void
    {
        $protocol = $this->bootDesktop();
        $themes = [];
        Services::resolve($this->ide, EventDispatcherInterface::class)->addListener(ThemeChanged::class, static function (ThemeChanged $event) use (&$themes): void {
            $themes[] = $event->theme->value;
        });

        $protocol->onInput($this->request('appearance;light'));
        // Written behind the IDE's back, as another window or an editor would.
        $this->project->write('.porta.json', content: '{"settings":{"theme":"dark"}}');
        $protocol->onInput($this->request('appearance;light'));

        $this->assertSame(['light'], $themes, 'a theme chosen for the project stays');
    }

    public function testSettingsAndTheNextIdeFollowTheWindowsLookWhenItChanges(): void
    {
        $protocol = $this->bootDesktop();
        $settings = Services::resolve($this->ide, SettingsController::class);
        $this->assertNull($this->ide->followedAppearance(), 'nothing reported yet');

        $protocol->onInput($this->request('appearance;light'));

        $this->assertSame('light', $settings->choice('theme'), 'Settings shows what is drawn');
        $this->assertSame('light', $this->ide->followedAppearance(), 'and the next IDE in this window starts so');
        $this->assertSame('light', \getenv(DesktopSession::APPEARANCE), 'so does a Porta started from this one');

        // Chosen in a file: drawn and shown as chosen, but reset now returns to the window's dark.
        $this->project->write('.porta.json', content: '{"settings":{"theme":"high-contrast"}}');
        $protocol->onInput($this->request('appearance;dark'));
        $settings->resetSetting('theme');
        $this->assertSame('dark', $settings->choice('theme'));
    }

    public function testAnOpenSettingsPageShowsTheLookTheWindowTurnsTo(): void
    {
        $protocol = $this->bootDesktop();
        $settingsView = Services::resolve($this->ide, ViewRegistry::class)->find('settings');
        $this->assertInstanceOf(SettingsViewController::class, $settingsView);
        $settingsView->openOn('interface');
        $form = Probe::get($settingsView, 'form');
        $this->assertInstanceOf(SettingsFormWidget::class, $form);
        $theme = static fn (): string => (string) \array_find(Probe::get($form, 'rows'), static fn (SettingsRow $row): bool => 'theme' === $row->key)?->value;
        $this->assertSame('dark', $theme());

        $protocol->onInput($this->request('appearance;light'));

        $this->assertSame('light', $theme(), 'the page open while the window went light says so');
    }

    public function testTheLaunchsOwnLookReportedOnReadyChangesNothing(): void
    {
        // Launched light: the window says so in the environment the container reads.
        \putenv(DesktopSession::APPEARANCE.'=light');
        $protocol = $this->bootDesktop();
        $stale = 0;
        Services::resolve($this->ide, EventDispatcherInterface::class)->addListener(SettingsRowsStale::class, static function () use (&$stale): void {
            ++$stale;
        });

        $protocol->onInput($this->request('appearance;light'));
        $this->assertSame(0, $stale, 'the look it launched with: nothing to read again');
        $protocol->onInput($this->request('appearance;dark'));
        $this->assertSame(1, $stale);
    }

    public function testARunEndingIsToldToTheWindowOnceItIsReady(): void
    {
        $protocol = $this->bootDesktop();
        $events = Services::resolve($this->ide, EventDispatcherInterface::class);
        $events->dispatch(new RunFinished('early', 0));
        $this->assertStringNotContainsString(';notify;', $this->terminal->getOutput(), 'a window still starting has nobody waiting on a run');

        $protocol->announceReady($this->project->dir);
        $events->dispatch(new RunFinished('composer test', 1));
        $events->dispatch(new RunFinished('make', 0));
        $protocol->detach();
        $told = $this->terminal->getOutput();
        $events->dispatch(new RunFinished('after', 0));
        $this->assertSame($told, $this->terminal->getOutput(), 'a detached window is told nothing more');

        $this->assertStringContainsString($this->contract['examples']['notify'], $this->terminal->getOutput());
        $this->assertStringContainsString(';notify;'.\base64_encode('make finished')."\x1b\\", $this->terminal->getOutput());
    }

    public function testATerminalLaunchHasNoWindowToTell(): void
    {
        $this->bootIde(['composer.json' => '{}']);
        $protocol = Services::resolve($this->ide, DesktopProtocol::class);
        $protocol->announceReady($this->project->dir);

        $protocol->onRunFinished(new RunFinished('make', 0));

        $this->assertStringNotContainsString(';notify;', $this->terminal->getOutput(), 'a terminal launch has no window to tell');
    }

    public function testTheContractsExamplesAreTheMessagesPortaReads(): void
    {
        $protocol = $this->bootDesktop();
        $themes = [];
        Services::resolve($this->ide, EventDispatcherInterface::class)->addListener(ThemeChanged::class, static function (ThemeChanged $event) use (&$themes): void {
            $themes[] = $event->theme->value;
        });

        $protocol->onInput(new InputEvent($this->contract['examples']['appearance']));

        $this->assertSame(['dark'], $themes);
        $this->assertSame($this->contract['examples']['openPath'], \base64_decode(\explode(';', \rtrim($this->contract['examples']['open'], characters: "\x1b\\"))[4], strict: true));
        $this->assertMatchesRegularExpression('/;state;\d+\x1b\\\\$/', $this->contract['examples']['state']);
    }
}
