<?php

declare(strict_types=1);

namespace Porta\Command;

use Porta\Config\CommandRegistry;
use Porta\Config\KeyDispatch;
use Porta\Editor\BufferManager;
use Porta\Editor\BufferService;
use Porta\Editor\OpenAs;
use Porta\Editor\OpenFocus;
use Porta\Editor\ReferenceCopier;
use Porta\Editor\ScratchFiles;
use Porta\Install\IdeUpdates;
use Porta\Lsp\RefactorController;
use Porta\Settings\Section\CommandLineSection;
use Porta\Settings\SettingsViewController;
use Porta\Widget\FileTreeWidget;
use Porta\Workbench\ProjectSwitcher;
use Porta\Workbench\ServerCopyTaker;
use Symfony\Component\DependencyInjection\Attribute\AsTaggedItem;

/** File- and project-level palette commands: saving, LSP reformat, the viewer escape hatch, trust and updates. */
#[AsTaggedItem(priority: 400)]
final readonly class FileCommands implements CommandProvider
{
    public function __construct(
        private BufferService $bufferService,
        private RefactorController $refactor,
        private BufferManager $buffers,
        private ScratchFiles $scratches,
        private ReferenceCopier $references,
        private ProjectSwitcher $projects,
        private FileTreeWidget $tree,
        private IdeUpdates $updates,
        private SettingsViewController $settings,
        private ServerCopyTaker $serverCopy,
    ) {}

    #[\Override]
    public function register(CommandRegistry $commands): void
    {
        $commands
            ->add('save', fn () => $this->bufferService->saveCurrentFile())
            ->add('save_all', fn () => $this->bufferService->saveAllBuffers())
            ->add('ide_new_scratch', fn () => $this->scratches->open(), keyBound: KeyDispatch::Bound)
            ->add(
                'ide_open_project',
                function (): void {
                    // The list composites over the EDITOR pane, which is detached
                    // while a viewer tab owns the slot — so hop to a text buffer
                    // first, exactly as goto_file and the other five openers do.
                    // Without this the overlay is stored on a widget nothing
                    // renders and the key does nothing at all, which the
                    // large-file preview added last round made easier to reach.
                    if ($this->bufferService->ensureTextEditorActive()) {
                        $this->projects->open();
                    }
                },
                keyBound: KeyDispatch::Bound,
            )
            ->add(
                'ide_open_remote_project',
                function (): void {
                    // The prompt is the editor's too: the same hop as above.
                    if ($this->bufferService->ensureTextEditorActive()) {
                        $this->projects->openRemote();
                    }
                },
                keyBound: KeyDispatch::Bound,
            )
            // Palette-only: an answer given once, not a verb worth a chord.
            ->add('ide_check_updates', fn () => $this->updates->checkNow(), label: 'Check for Updates…')
            // The Command line page says where the link goes and what is there now, and installs from there.
            ->add('ide_install_command', fn () => $this->settings->openOn(CommandLineSection::ID), label: 'Install the porta Command…')
            ->add('ide_trust_project', fn () => $this->projects->trustCurrent(), label: 'Trust This Project')
            ->add('ide_restrict_project', fn () => $this->projects->restrictCurrent(), label: 'Open This Project Restricted')
            // The way out of a remote conflict its warning names, not a verb worth a chord: the palette, and the
            // File menu — greyed where there is no server to take a copy from. The palette ignores `when`: take()
            // answers there by itself.
            ->add('ide_take_server_copy', fn () => $this->serverCopy->take(), label: "Take the Server's Copy", when: $this->serverCopy->offered(...))
            // From the tree, the row under the cursor rather than the open file.
            ->add('copy_path', fn () => $this->references->copyPath($this->tree->focusedNode()?->path), keyBound: KeyDispatch::Bound)
            ->add('copy_reference', fn () => $this->references->copyReference(), keyBound: KeyDispatch::Bound)
            ->add('reformat', fn () => $this->refactor->requestReformat())
            ->add('ide_undo_refactoring', fn () => $this->refactor->undoLastRefactoring(), keyBound: KeyDispatch::Bound)
            ->add('open_as_text', $this->openActiveAsText(...), keyBound: KeyDispatch::Bound, when: fn (): bool => true === $this->buffers->active()?->isViewer());
    }

    /**
     * Re-open the active viewer tab in the editor — the way back from a picture
     * to the document behind it (an SVG's XML, a graph's DOT, an image's bytes).
     * Gated on the tab BEING a viewer, so it never offers to do nothing.
     */
    private function openActiveAsText(): void
    {
        $active = $this->buffers->active();
        if (null !== $active) {
            $this->bufferService->openFile($active->path, OpenFocus::Editor, OpenAs::Text);
        }
    }
}
