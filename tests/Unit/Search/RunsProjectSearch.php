<?php

declare(strict_types=1);

namespace Porta\Tests\Unit\Search;

use Porta\Editor\BufferManager;
use Porta\Editor\DocumentReplacer;
use Porta\Filesystem\LocalFilesystem;
use Porta\Filesystem\RemoteFilesystem;
use Porta\History\SearchHistoryStore;
use Porta\History\SearchPrefsStore;
use Porta\History\SearchScopeStore;
use Porta\I18n\Translator;
use Porta\Lsp\LspSessionPool;
use Porta\Search\LanguageFilter;
use Porta\Search\ProjectSearch;
use Porta\Search\ProjectSearchController;
use Porta\Search\SearchScopeResolver;
use Porta\Search\TokenClassifier;
use Porta\Support\ProjectPaths;
use Porta\Tests\Support\FixedActiveFile;
use Porta\Tests\Support\TestBottomDock;
use Porta\Ui\CaretVisibility;
use Porta\Ui\Density;
use Porta\Widget\CodeEditorWidget;
use Porta\Widget\DebugPanelWidget;
use Porta\Widget\ResultsPanelWidget;
use Porta\Widget\StatusBarWidget;
use Porta\Widget\TerminalPanelWidget;
use Porta\Workbench\Dock\BottomDock;
use Porta\Workbench\NotificationLog;
use Porta\Workbench\Notifier;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\Tui\Ansi\AnsiUtils;
use Symfony\Component\Tui\Terminal\VirtualTerminal;
use Symfony\Component\Tui\Tui;

/**
 * A {@see ProjectSearchController} over a project — here, or a server's copy
 * here — with the widgets it drives, and what its modal shows.
 */
trait RunsProjectSearch
{
    private ResultsPanelWidget $panel;
    private CodeEditorWidget $editor;
    private BottomDock $dock;
    private BufferManager $buffers;
    private StatusBarWidget $statusBar;

    /** Every warning, where the status bar shows the last one. */
    private NotificationLog $log;

    private function controller(string $rootDir, ?RemoteFilesystem $remote = null): ProjectSearchController
    {
        $this->panel = new ResultsPanelWidget();
        $this->editor = new CodeEditorWidget();
        $projectSearch = new ProjectSearch($rootDir, $remote);
        $this->buffers = new BufferManager();
        $buffers = $this->buffers;
        $tui = new Tui(terminal: new VirtualTerminal(columns: 100, rows: 20));
        $this->dock = TestBottomDock::create($tui, new TerminalPanelWidget(), $this->panel, new DebugPanelWidget());
        $this->statusBar = new StatusBarWidget();
        $this->log = new NotificationLog(new MockClock(), new EventDispatcher());

        return new ProjectSearchController(
            $projectSearch,
            $this->dock,
            $this->editor,
            new Notifier($this->statusBar, $tui, $this->log),
            $tui,
            new Translator('en'),
            $buffers,
            new ProjectPaths($rootDir),
            new DocumentReplacer($buffers, $this->editor, new LspSessionPool($rootDir, new FixedActiveFile(), new Translator('en'))),
            new SearchHistoryStore($rootDir),
            new SearchPrefsStore($rootDir),
            new SearchScopeResolver($buffers, $this->editor, new ProjectPaths($rootDir)),
            new LanguageFilter(new TokenClassifier(), $projectSearch, new ProjectPaths($rootDir)),
            new SearchScopeStore($rootDir),
            $remote ?? new LocalFilesystem(),
        );
    }

    /** The modal's own panel text — it floats over the workspace now, not inside the editor's lines. */
    private function modal(): string
    {
        $placed = $this->editor->findModal->layout([0, 0, 40, 100], CaretVisibility::Shown, Density::Roomy);

        return null === $placed ? '' : AnsiUtils::stripAnsiCodes(\implode("\n", $placed['rows']));
    }

    private function awaitModalShows(string $needle, float $timeout = 3.0): void
    {
        $this->await(fn (): bool => \str_contains($this->modal(), $needle), $timeout, "the modal to show '{$needle}'");
    }
}
