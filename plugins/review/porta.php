<?php

declare(strict_types=1);

use Porta\Event\GitRemoteCompleted;
use Porta\Event\PluginObservable;
use Porta\Event\SoftWrapChanged;
use Porta\Event\WorkingTreeChanged;
use Porta\GitPlugin\Process\GitProcessRunner;
use Porta\GitPlugin\Process\GitRemote;
use Porta\GitPlugin\Process\ProcessLane;
use Porta\Plugin\Api\AbstractPlugin;
use Porta\Plugin\Api\DisposablePlugin;
use Porta\Plugin\Api\PluginApi;
use Porta\ReviewPlugin\Editor\EditorDisplay;
use Porta\ReviewPlugin\Editor\EditorPublisher;
use Porta\ReviewPlugin\Local\LocalReviews;
use Porta\ReviewPlugin\Local\NewReview;
use Porta\ReviewPlugin\Model\Target;
use Porta\ReviewPlugin\Model\TargetKind;
use Porta\ReviewPlugin\ReviewCommands;
use Porta\ReviewPlugin\ReviewTools;
use Porta\ReviewPlugin\Source\ChangesetLoader;
use Porta\ReviewPlugin\Source\Refresher;
use Porta\ReviewPlugin\Source\ReviewStore;
use Porta\ReviewPlugin\Source\Sources;
use Porta\ReviewPlugin\Source\ViewedFiles;
use Porta\ReviewPlugin\View\ReviewViewController;
use Porta\ReviewPlugin\Widget\ChangesetWidget;
use Porta\ReviewPlugin\Widget\ReplyBoxWidget;
use Porta\ReviewPlugin\Widget\ReviewListWidget;
use Porta\Support\AsyncProcess;
use Porta\Support\PathExecutables;
use Porta\Workbench\Menu\MenuModel;
use Porta\Workbench\Menu\MenuSurface;
use Porta\Workbench\View\ViewServices;
use Revolt\EventLoop;

/**
 * Code review conversations: a GitHub pull request's or a GitLab merge
 * request's threads, or a local review an agent wrote into `.porta/reviews/`,
 * read and answered without leaving the IDE — in the review view, in its diff,
 * and on the lines of the editor.
 *
 * Requires the git plugin for its classes (the process lane, the diff model),
 * never for its live objects: this plugin builds its own git runner.
 */
return new class('review') extends AbstractPlugin implements DisposablePlugin {
    private ?Refresher $refresher = null;
    private ?ProcessLane $lane = null;

    public function activate(PluginApi $api): void
    {
        $api->registerSetting(
            'provider',
            label: 'Where reviews come from',
            kind: 'choice',
            default: 'auto',
            options: ['auto', 'github', 'gitlab', 'local'],
            hint: 'auto: a local review when one is on disk, else the branch remote\'s forge',
        );
        $api->registerSetting(
            'editorDisplay',
            label: 'Conversations in the editor',
            kind: 'choice',
            default: EditorDisplay::Gutter->value,
            options: EditorDisplay::values(),
            hint: 'gutter: a ✎ mark · summary: and the first comment after the line · inline: and the whole thread under it',
        );
        $api->registerSetting('showResolved', label: 'Show resolved threads', kind: 'bool', default: false);
        $api->registerSetting('diffSplit', label: 'Diff: side-by-side', kind: 'bool', default: false);
        $api->registerSetting('refreshSeconds', label: 'Re-read a forge review every (seconds, 0 = never)', kind: 'int', default: 0, min: 0, step: 30);
        $api->registerSetting('hosts', label: 'Self-hosted forges', kind: 'text', default: '', hint: 'host=github or host=gitlab, comma-separated');
        $api->registerSetting('ghBinary', label: 'gh path', kind: 'text', default: '', hint: 'empty: found on PATH');
        $api->registerSetting('glabBinary', label: 'glab path', kind: 'text', default: '', hint: 'empty: found on PATH');

        // What `porta review` opened this IDE on: read once, and gone before a
        // shell or a tool started from here could pass it on.
        $asked = Target::parse((string) getenv(Target::VARIABLE));
        putenv(Target::VARIABLE);
        unset($_ENV[Target::VARIABLE], $_SERVER[Target::VARIABLE]);

        $root = $api->projectRoot();
        $lane = new ProcessLane();
        $this->lane = $lane;
        // It only reads, and a read that hangs would leave the review loading for good.
        $git = new GitProcessRunner($root, lane: $lane, timeout: AsyncProcess::INTERACTIVE_TOOL_TIMEOUT);
        $local = new LocalReviews($root);
        $author = get_current_user();
        $git->run(['config', 'user.name'], static function (string $name) use (&$author): void {
            $author = '' === trim($name) ? $author : trim($name);
        });
        $finder = PathExecutables::here();
        $signature = static function () use (&$author): string {
            return $author;
        };
        $sources = new Sources($root, $git, $lane, $local, $api->setting(...), $signature, $finder->find(...));
        $store = new ReviewStore($sources->resolve(...));
        $display = static fn (): EditorDisplay => EditorDisplay::fromSetting($api->setting('editorDisplay'));
        $showResolved = static fn (): bool => (bool) $api->setting('showResolved');
        $publisher = new EditorPublisher($api, $store, $git, $display, $showResolved);
        $refresher = new Refresher($store, $local, $git, static fn (): int => (int) $api->setting('refreshSeconds'));
        $this->refresher = $refresher;

        /** @var ReviewViewController|null $view */
        $view = null;
        $commands = new ReviewCommands($api, $store, $publisher, $sources, $local, static function () use (&$view): ?ReviewViewController {
            return $view;
        });

        $store->onChange(static function () use ($store, $publisher, $api): void {
            if (!$store->loading) {
                $publisher->publish();
            }
            $api->refreshStatusSegments();
        });
        $api->onBufferSwitched($publisher->publish(...));
        $api->onFileSaved($publisher->publish(...));
        $api->onFileReloaded($publisher->publish(...));
        $api->on(WorkingTreeChanged::class, static function () use ($refresher, &$view): void {
            $refresher->branchMayHaveMoved();
            $view?->workingTreeChanged();
        });
        $api->on(GitRemoteCompleted::class, $store->refresh(...));
        $api->onSettingChanged(static function (string $key) use ($store, $publisher, $refresher, &$view): void {
            match ($key) {
                'editorDisplay' => $publisher->publish(),
                'refreshSeconds' => $refresher->rearm(),
                // What is shown, not what the forge says: no re-read.
                'showResolved', 'diffSplit' => $publisher->publish(),
                default => $store->refresh(),
            };
            $view?->settingChanged();
        });
        if (TargetKind::Pull === $asked?->kind) {
            $sources->pull = (int) $asked->value;
        }
        $api->onReady(static function () use ($api, $store, $refresher, $asked, &$view): void {
            $refresher->start();
            $store->refresh();
            if (null !== $asked) {
                // Once the loop runs: the session coming back still opens its
                // files and takes the focus after this.
                EventLoop::defer(static function () use ($api, $asked, &$view): void {
                    $api->openView(ReviewViewController::ID);
                    $view?->openOn($asked);
                });
            }
        });
        $api->onShutdown($this->deactivate(...));

        // The pane once the view is first opened: soft wrap reaches it live.
        $content = null;
        $api->on(SoftWrapChanged::class, static function (PluginObservable $event) use (&$content): void {
            if ($event instanceof SoftWrapChanged && $event->on) {
                $content?->useSoftWrap();

                return;
            }
            $content?->useOneRowPerLine();
        });
        $api->registerView(ReviewViewController::ID, static function (ViewServices $services) use (
            $api,
            $store,
            $git,
            $root,
            $lane,
            $local,
            $sources,
            $signature,
            $publisher,
            &$view,
            &$content,
        ): ReviewViewController {
            $width = 40;
            $list = new ReviewListWidget($services->translator, $width, $services->styles);
            $list->setId('review-files');
            $reply = new ReplyBoxWidget($services->translator, $width, $services->styles, $services->cursorStyle, $services->density);
            $reply->setId('review-reply');
            $content = new ChangesetWidget($services->translator, $services->styles, $api->syntaxTheme());
            $content->setId('review-diff');
            if ($api->softWrap()) {
                $content->useSoftWrap();
            }

            return $view = new ReviewViewController(
                $services,
                $api,
                $store,
                new ChangesetLoader($api, $git, new GitRemote($root, lane: $lane), $publisher->publish(...)),
                new ViewedFiles($root, $git),
                new NewReview($local, $sources, $signature),
                $list,
                $reply,
                $content,
                static fn (string $key): bool => (bool) $api->setting($key),
            );
        });

        $api->registerCommand('open', label: 'Show Review', handler: static fn () => $api->toggleView(ReviewViewController::ID));
        $api->registerCommand('refresh', label: 'Refresh Review', handler: static function () use ($store, &$view): void {
            null === $view ? $store->refresh() : $view->reload();
        });
        $api->registerCommand('choose', label: 'Choose Review…', handler: $commands->choose(...));
        $api->registerCommand('copy_link', label: 'Copy Review Link', handler: $commands->copyLink(...));
        $api->registerCommand('show_conversation', label: 'Show Conversation on This Line', handler: $commands->showConversationAtCaret(...));
        $api->registerCommand('comment_line', label: 'Comment on This Line', handler: $commands->commentAtCaret(...));
        $api->addMenuItem('show_conversation', static fn (): bool => null !== $store->review, MenuSurface::EditorContext);
        $api->addMenuItem('comment_line', null, MenuSurface::EditorContext);
        $api->registerMenu(
            'Review',
            after: 'Run',
            items: ['i:review:open', MenuModel::SEP, 'i:review:refresh', 'i:review:choose', 'i:review:copy_link'],
            viewId: ReviewViewController::ID,
            viewSafe: ['ide_quit', 'review:open', 'review:refresh', 'review:choose', 'review:copy_link', 'ide_command_palette', 'ide_help', 'ide_welcome'],
        );
        $api->registerStatusSegment($commands->statusSegment(...));
        new ReviewTools($api, $store, $publisher)->register();
    }

    public function deactivate(): void
    {
        $this->refresher?->stop();
        $this->lane?->cancelAll();
    }
};
