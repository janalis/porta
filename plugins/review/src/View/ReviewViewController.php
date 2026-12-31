<?php

declare(strict_types=1);

namespace Porta\ReviewPlugin\View;

use Porta\DiffPlugin\Widget\PaneButton;
use Porta\Layout\DiffLayout;
use Porta\Overlay\State\ToastSeverity;
use Porta\Plugin\Api\PluginApi;
use Porta\ReviewPlugin\Editor\EditorPublisher;
use Porta\ReviewPlugin\Local\NewReview;
use Porta\ReviewPlugin\Model\Anchor;
use Porta\ReviewPlugin\Model\Changeset;
use Porta\ReviewPlugin\Model\Review;
use Porta\ReviewPlugin\Model\Side;
use Porta\ReviewPlugin\Model\SourceKind;
use Porta\ReviewPlugin\Model\Target;
use Porta\ReviewPlugin\Model\TargetKind;
use Porta\ReviewPlugin\Model\Thread;
use Porta\ReviewPlugin\Source\ChangesetLoader;
use Porta\ReviewPlugin\Source\ReviewSource;
use Porta\ReviewPlugin\Source\ReviewStore;
use Porta\ReviewPlugin\Source\ThreadContext;
use Porta\ReviewPlugin\Source\ViewedFiles;
use Porta\ReviewPlugin\Widget\ChangesetWidget;
use Porta\ReviewPlugin\Widget\ReplyBoxWidget;
use Porta\ReviewPlugin\Widget\ReviewListWidget;
use Porta\ReviewPlugin\Widget\ReviewSection;
use Porta\Support\AnsiText;
use Porta\Ui\Role;
use Porta\Workbench\Menu\ViewMenuSource;
use Porta\Workbench\View\ContributedView;
use Porta\Workbench\View\ViewPointer;
use Porta\Workbench\View\ViewServices;
use Symfony\Component\Tui\Widget\AbstractWidget;
use Symfony\Component\Tui\Widget\FocusableInterface;

/**
 * The review view: every changed file on the left, all of their diffs in one
 * scroll on the right, and the box a comment is written in under the files
 * while there is one to write.
 *
 * What it shows starts from a CHANGESET, not from a review: the branch's
 * review when it has one, else what is not committed, else the last commit —
 * or the range it was opened on ({@see openOn()}). A review adds its threads
 * and its conversation to that.
 *
 * The box writes to one TARGET at a time, and every verb that points it
 * somewhere says so in the box's legend before a word is typed: `r` on a
 * thread replies to it, `c` on a code line starts a thread there, `c` on
 * anything else writes to the review itself.
 */
final class ReviewViewController implements ContributedView
{
    public const string ID = 'review';

    /** The columns the files and a diff worth reading take side by side; in less, the pane with the keys has the room. */
    private const int ROOM_FOR_BOTH = 90;

    private bool $open = false;

    /** What it was opened on; the automatic one follows the branch's review. */
    private Target $asked;

    private ?Changeset $changeset = null;

    /** The review {@see $changeset} was read for, whose commit its lines are of. */
    private ?Review $read = null;

    /** What is written in the box was refused where it was meant for: it stays for the next place chosen. */
    private bool $homeless = false;

    /** Why the files are missing, once reading them failed. */
    private ?string $error = null;

    /** Where the reply box writes; null while it has nowhere to. */
    private ?ReplyTarget $target = null;

    /** The pane the reply box was opened from, and gives the keys back to. */
    private ChangesetWidget|ReviewListWidget $back;

    /** The thread to land on, or the file, once a changeset that has it is shown. */
    private ?string $wantedThread = null;
    private ?string $wantedPath = null;

    /** A thread was landed on while a menu had the keys: they are for the diffs when it closes. */
    private bool $landed = false;

    /** The thread last asked for by name, or resolved here: shown though it is resolved and those are hidden. */
    private ?string $unhidden = null;

    private readonly ReviewMouseRouter $pointer;

    /** @param \Closure(string): bool $setting reads one of the plugin's switches */
    public function __construct(
        private readonly ViewServices $services,
        private readonly PluginApi $api,
        private readonly ReviewStore $store,
        private readonly ChangesetLoader $loader,
        private readonly ViewedFiles $viewed,
        private readonly NewReview $newReview,
        private readonly ReviewListWidget $list,
        private readonly ReplyBoxWidget $reply,
        private readonly ChangesetWidget $content,
        private readonly \Closure $setting,
        private readonly EditorPublisher $publisher,
    ) {
        $this->asked = new Target();
        $this->back = $list;
        $services->region->sidebar()->add($list);
        $services->region->setSidebarPanes(new ReviewSidebar($list, $reply));
        $services->region->sidebar()->add($reply);
        $services->region->content()->add($content);
        // The diff's title row sits flush under the window's title bar, as git's does.
        $services->region->flushContentTop();
        $services->region->foldBelow(self::ROOM_FOR_BOTH);
        $list->seat(new PaneButton(
            static fn (): ?string => $services->region->contentFolded() ? $services->translator->trans('Diff') : null,
            static fn () => $services->host->focus($content),
        ));

        $list
            ->onSelect(static function (string $path) use ($content): void {
                $content->showSection($path);
            })
            ->onFocused(function (): void {
                $this->landed = false; // the user is back on the list
            })
            ->onPick($this->uncover(...))
            ->onKey(function (string $data) use ($content): void {
                if ($content->handleFileKey($data)) {
                    $this->uncover();
                }
            });
        $list->onFocusNext(fn (): bool => $this->cycleFocus(1))->onExit($this->close(...));
        $reply
            ->onSubmit($this->send(...))
            ->onEmptied(function (): void {
                $this->homeless = false; // what is written next was refused nowhere
            })
            ->onFocusNext(fn (): bool => $this->cycleFocus(1))
            ->onExit($this->leaveReply(...));
        $content
            ->bind('reply', fn (string $path, ?Anchor $anchor, ?Thread $thread) => $this->replyTo($thread))
            ->bind('resolve', fn (string $path, ?Anchor $anchor, ?Thread $thread) => $this->toggleResolved($thread))
            ->bind('comment', $this->comment(...))
            ->bind('open', fn (string $path, ?Anchor $anchor, ?Thread $thread) => $this->openInEditor($path, $anchor ?? $thread?->anchor))
            ->bind('refresh', $this->reload(...))
            ->onFiles($services->region->sidebarFolded(...), static fn () => $services->host->focus($list))
            ->onToggle('toggle_resolved', fn () => $this->flip('showResolved'))
            ->onToggle('toggle_split', fn () => $this->flip('diffSplit'))
            ->onSection(static function (string $path) use ($list): void {
                $list->selectPath($path);
            })
            ->onViewed($this->markViewed(...));
        $content->onFocusNext(fn (): bool => $this->cycleFocus(1))->onExit($this->close(...));
        $this->pointer = new ReviewMouseRouter($services->hit, $services->host, $list, $reply, $content);
        $store->onChange($this->storeChanged(...));
    }

    #[\Override]
    public function viewId(): string
    {
        return self::ID;
    }

    #[\Override]
    public function hostsWindow(): bool
    {
        return true;
    }

    #[\Override]
    public function title(): string
    {
        return $this->api->trans('Review');
    }

    #[\Override]
    public function isOpen(): bool
    {
        return $this->open;
    }

    #[\Override]
    public function open(): void
    {
        if ($this->open) {
            return;
        }
        $this->open = true;
        $this->services->host->show($this->services->region, self::ID);
        $this->services->host->focus($this->list);
        $this->show();
        if ($this->asked->isRange()) {
            $this->load();

            return;
        }
        // Its answer is what the changeset is read for.
        if (!$this->store->loading) {
            $this->store->refresh();
        }
    }

    #[\Override]
    public function close(): void
    {
        if (!$this->open) {
            return;
        }
        $this->open = false;
        // What was asked for and not reached yet is not what the next opening is for.
        $this->wantedThread = null;
        $this->wantedPath = null;
        $this->landed = false;
        $this->services->host->restore();
    }

    #[\Override]
    public function toggle(): void
    {
        $this->open ? $this->close() : $this->open();
    }

    #[\Override]
    public function pointer(): ?ViewPointer
    {
        return $this->pointer;
    }

    #[\Override]
    public function contextMenus(): ?ViewMenuSource
    {
        return null;
    }

    #[\Override]
    public function focusTarget(): AbstractWidget&FocusableInterface
    {
        return $this->landed || $this->services->region->sidebarFolded() ? $this->content : $this->list;
    }

    #[\Override]
    public function cycleFocus(int $direction): bool
    {
        $ring = null === $this->target ? [$this->list, $this->content] : [$this->list, $this->reply, $this->content];
        $at = \array_search($this->services->host->focused(), $ring, strict: true);
        $next = false === $at ? 0 : ($at + $direction + \count($ring)) % \count($ring);
        $this->services->host->focus($ring[$next]);

        return true;
    }

    /** Show $target instead of whatever is shown now, opening the view for it. */
    public function openOn(Target $target): void
    {
        $changed = (string) $target !== (string) $this->asked;
        $this->asked = $target;
        if ($changed) {
            $this->loader->forget();
            $this->changeset = null;
            $this->error = null;
        }
        if (!$this->open) {
            $this->open();

            return;
        }
        if ($changed) {
            $this->show();
            // A review still being looked for is what the files are read for: its answer reads them.
            if ($target->isRange() || !$this->store->loading) {
                $this->load();
            }
        }
    }

    /** The user asks for all of it again: the review, and the changes it does not read by itself. */
    public function reload(): void
    {
        $this->loader->retry();
        $this->store->refresh();
        if ($this->open && $this->asked->isRange()) {
            $this->load();
        }
    }

    /** Show the branch's review again, whatever range was asked for before. The store is told apart. */
    public function follow(): void
    {
        $this->asked = new Target();
    }

    /** Open the view on one thread — the editor's "show conversation" lands here. */
    public function showThread(string $id): void
    {
        $this->wantedThread = $id;
        $this->unhidden = $id;
        $this->openOn(new Target());
        $this->show();
        $this->land();
    }

    /** Open the view writing a new thread on a line of $read, the review it was looked for in — the editor's "comment on this line". */
    public function commentAt(Anchor $anchor, ?Review $read): void
    {
        $this->wantedPath = $anchor->path;
        // The local changes, chosen, are what the line is in.
        $this->openOn(TargetKind::Local === $this->asked->kind ? $this->asked : new Target());
        $this->land();
        $this->aim(self::lineOf($anchor, $read), $this->onLine($anchor));
    }

    /** A file of the project was written, or git moved: read the changes again when they are the working copy's. */
    public function workingTreeChanged(): void
    {
        $moves = match (true) {
            $this->asked->isRange() => TargetKind::Commit !== $this->asked->kind, // a commit stays what it is
            default => !$this->store->loading && (null === $this->store->review || true === $this->changeset?->live),
        };
        if ($this->open && $moves) {
            $this->load();
        }
    }

    /** A setting the view is drawn by changed. */
    public function settingChanged(): void
    {
        if ($this->open) {
            $this->show();
        }
    }

    /** The review shown: none beside a range that was asked for, which no review is of. */
    private function review(): ?Review
    {
        return $this->asked->isRange() ? null : $this->store->review;
    }

    private function storeChanged(): void
    {
        // A reply to a thread the reload took away has nowhere to go any more —
        // unless the reload failed, or the reply is being typed: the keys would
        // land on the files mid-word. Sending it then says what is wrong.
        $thread = $this->target?->thread;
        $settled = !$this->store->loading && null === $this->store->error;
        if (null !== $thread && $settled && '' === \trim($this->reply->text()) && null === $this->store->review?->thread($thread->id)) {
            $this->dropTarget();
        }
        if (!$this->open) {
            return;
        }
        $this->show();
        if (!$this->store->loading && !$this->asked->isRange()) {
            $this->load();
        }
    }

    /** Read the changeset; what is shown stays until it is here. */
    private function load(): void
    {
        $this->viewed->check(function (): void {
            $review = $this->review();
            $this->loader->load($this->asked, $review, function (?Changeset $changeset, ?string $error) use ($review): void {
                $this->changeset = $changeset;
                $this->read = $review;
                // Asked for by number: the forge's own reason says more than that it is not here.
                $this->error = null !== $error && null === $this->review() && TargetKind::Pull === $this->asked->kind ? $this->store->error ?? $error : $error;
                $this->show();
                $this->land();
                $this->services->host->invalidate();
            });
        });
    }

    /** Lay out what is known now: the files, the review's threads on them, and its conversation. */
    private function show(): void
    {
        $review = $this->review();
        $showResolved = ($this->setting)('showResolved');
        $threads = \array_values(\array_filter(
            $review->threads ?? [],
            fn (Thread $thread): bool => $showResolved || !$thread->resolved || $thread->id === $this->unhidden,
        ));
        $threads = true === $this->changeset?->live ? ThreadContext::whereTheyAre($this->api->projectRoot(), $threads) : $threads;
        $changeset = $this->changeset?->with(ThreadContext::files($this->api->projectRoot(), $this->changeset, $threads));
        $byFile = $changeset?->byFile($threads) ?? [];
        $viewed = null === $changeset ? [] : $this->viewed->of($changeset);
        $sections = null === $review || null === $changeset ? [] : [new ReviewSection(null, conversation: $review->conversation)];
        foreach ($changeset->files ?? [] as $file) {
            $on = $byFile[$file->path] ?? [];
            \usort($on, static fn (Thread $a, Thread $b): int => $a->anchor->line <=> $b->anchor->line);
            $sections[] = new ReviewSection($file, $on, viewed: \in_array($file->path, $viewed, strict: true));
        }
        $this->content->useLayout(($this->setting)('diffSplit') ? DiffLayout::Split : DiffLayout::Unified);
        $this->content->show($changeset->title ?? $this->api->trans('Review'), $sections, $this->message(), $showResolved);
        $this->list->show(null === $changeset ? null : $review, $changeset, $this->status($review), $viewed);
        $path = $this->content->currentPath();
        if (null !== $path) {
            $this->list->selectPath($path);
        }
    }

    /** Go to the thread, or the file, the view was opened for, once it is there. */
    private function land(): void
    {
        if (null === $this->changeset) {
            return;
        }
        $thread = null !== $this->wantedThread && $this->content->showThread($this->wantedThread);
        $there = $thread || (null !== $this->wantedPath && $this->content->showSection($this->wantedPath));
        if ($there) {
            $this->list->selectPath((string) $this->content->currentPath());
        }
        if ($thread) {
            // A conversation asked for is to be read, and answered.
            $this->landed = $this->list !== $this->services->host->focused();
            if (!$this->landed) {
                $this->services->host->focus($this->content);
            }
        }
        if ($there || !$this->store->loading) {
            $this->wantedThread = null;
            $this->wantedPath = null;
        }
    }

    /** The list was asked for a place in the diffs: go there when they have given way to it. */
    private function uncover(): void
    {
        if ($this->services->region->contentFolded()) {
            $this->services->host->focus($this->content);
        }
    }

    /** What the pane says while it has no file to show. */
    private function message(): string
    {
        return match (true) {
            null !== $this->error => $this->error,
            null !== $this->changeset => $this->api->trans('Nothing has changed'),
            default => $this->api->trans('Reading the changes…'),
        };
    }

    /** The list's second row: the review, or why there is none. */
    private function status(?Review $review): string
    {
        $styles = $this->services->styles;

        return match (true) {
            null !== $this->error => $styles->of(Role::StatusError)->apply(AnsiText::oneLine($this->error)),
            null !== $review && null === $this->store->error => $styles->of(Role::Bright)->apply($review->label()).' '.AnsiText::oneLine($review->title),
            $this->asked->isRange() => AnsiText::oneLine($this->changeset->title ?? ''),
            $this->store->loading => $styles->of(Role::Dim)->apply($this->api->trans('Looking for a review…')),
            null !== $this->store->error => $styles->of(Role::StatusError)->apply(AnsiText::oneLine($this->store->error)),
            default => $styles->of(Role::Dim)->apply($this->api->trans('No review for this branch')),
        };
    }

    /**
     * A toggle's key or tag: the setting is written, so it persists, and the
     * hook on it lays this view out again ({@see settingChanged()}) — and the
     * editor's threads, for show-resolved.
     */
    private function flip(string $setting): void
    {
        $this->api->changeSetting($setting, !($this->setting)($setting));
    }

    private function markViewed(string $path, bool $viewed): bool
    {
        // A file is on the pane only while its changeset is here.
        $changeset = $this->changeset;
        $file = $changeset?->file($path);
        $kept = null !== $file && $this->viewed->mark($changeset, $file, $viewed);
        $kept
            ? $this->list->markViewed($this->viewed->of($changeset))
            : $this->api->notify($this->api->trans('Could not remember what you have viewed'), ToastSeverity::Error);

        return $kept;
    }

    private function replyTo(?Thread $thread): void
    {
        if (null === $thread) {
            return;
        }
        $this->aim(
            ReplyTarget::thread($thread, $this->destination(), $this->onDisk()),
            $thread->anchor->wholeFile
                ? $this->api->trans('Reply to %author% on %path%', ['%author%' => $thread->first()->author, '%path%' => $thread->anchor->path])
                : $this->api->trans('Reply to %author% on %path%:%line%', [
                    '%author%' => $thread->first()->author,
                    '%path%' => $thread->anchor->path,
                    '%line%' => $thread->anchor->line,
                ]),
        );
    }

    /** `c`: on the line, into the thread, or — on anything else — to the review. */
    private function comment(string $path, ?Anchor $anchor, ?Thread $thread): void
    {
        $review = $this->review();
        if (null === $review && true !== $this->changeset?->live) {
            $this->api->notify($this->api->trans('A comment needs a review, or changes that are not committed'), ToastSeverity::Warn);

            return;
        }
        match (true) {
            // A line of the working copy is none of a pull request's that has loaded, and whose files have not.
            null !== $anchor && true === $this->changeset?->live => $this->aim(ReplyTarget::line($anchor, $this->onDisk() ? $this->destination() : '', onDisk: true), $this->onLine($anchor)),
            null !== $anchor => $this->aim(self::lineOf($anchor, $this->read), $this->onLine($anchor)),
            null !== $thread => $this->replyTo($thread),
            default => $this->aim(ReplyTarget::review($this->destination()), $this->api->trans('Comment on %review%', ['%review%' => $review?->label() ?? $this->api->trans('Local changes')])),
        };
    }

    /** A line of the commit $read is of; of the file on disk for a local review, or where there is none. */
    private static function lineOf(Anchor $anchor, ?Review $read): ReplyTarget
    {
        return ReplyTarget::line($anchor, $read?->label() ?? '', SourceKind::Local === ($read->kind ?? SourceKind::Local), $read);
    }

    private function aim(ReplyTarget $target, string $label): void
    {
        $from = $this->services->host->focused();
        if ($from === $this->content || $from === $this->list) {
            $this->back = $from;
        }
        // Once the review they were meant for takes them again, a place in it is another comment.
        $this->homeless && (!$this->takes($this->target) || !$this->takes($target)) ? $this->reply->retarget($label) : $this->reply->target($label);
        // A place that is not the review's shown now cannot be sent to either: they go on to the next.
        $this->homeless = $this->homeless && !$this->takes($target);
        $this->target = $target;
        $this->services->host->focus($this->reply);
    }

    /** Esc in the box: back to where it was opened from, taking the box away unless something is written in it. */
    private function leaveReply(): void
    {
        if ('' === \trim($this->reply->text())) {
            $this->dropTarget();

            return;
        }
        $this->services->host->focus($this->back);
    }

    private function dropTarget(): void
    {
        // Before the box goes: a widget with no rows cannot keep the keys.
        if ($this->reply === $this->services->host->focused()) {
            $this->services->host->focus($this->back);
        }
        $this->target = null;
        $this->homeless = false;
        $this->reply->target('');
    }

    /** The review a comment goes to as things are; null when it would start one, as it does beside local changes asked for by name. */
    public function addressed(): ?Review
    {
        return TargetKind::Local === $this->asked->kind ? null : $this->store->review;
    }

    /** Whether the review shown now is $target's, at the same commit. */
    private function takes(?ReplyTarget $target): bool
    {
        return null !== $target && $this->destination() === $target->review && (null === $target->read || $target->read->headSha === $this->addressed()?->headSha);
    }

    /** Whether a line there is one of the file on disk: of a local review, or of one still to start. */
    private function onDisk(): bool
    {
        return SourceKind::Local === ($this->addressed()->kind ?? SourceKind::Local);
    }

    /** That review's label; '' for one still to start. */
    private function destination(): string
    {
        return $this->addressed()?->label() ?? '';
    }

    private function onLine(Anchor $anchor): string
    {
        return $this->api->trans('New comment on %path%:%line%', ['%path%' => $anchor->path, '%line%' => $anchor->line]);
    }

    /** Whether what is written cannot go where it was meant to, as things are; said, and the box keeps it. */
    private function heldBack(ReplyTarget $target): bool
    {
        // The review could not be read just now: what is written waits for it.
        $why = '' === $target->review ? null : $this->store->error;
        $moved = $this->destination() !== $target->review;
        match (true) {
            null !== $why => $this->api->notify($why, ToastSeverity::Error, seconds: 6.0),
            $moved => $this->retarget($target),
            default => null,
        };

        return null !== $why || $moved;
    }

    /**
     * Point the box at the review shown now, whose lines may be others: a line
     * of the file on disk is looked for in the commit under review, and one of
     * another commit is nowhere in it.
     */
    private function retarget(ReplyTarget $target): void
    {
        $anchor = $target->anchor ?? $target->thread?->anchor;
        $review = $this->addressed();
        match (true) {
            null === $anchor, $target->onDisk && $this->onDisk() => $this->sendsTo($target->of($this->destination())),
            $target->onDisk && Side::New === $anchor->side => $this->publisher->reviewedLine($review, $anchor->path, $anchor->line, function (?int $line, string $why) use (
                $target,
                $anchor,
                $review,
            ): void {
                match (true) {
                    $target !== $this->target => null, // the box has moved on
                    // Another review, or another commit of it, came while git was asked: the line is not one of its.
                    [$review?->label(), $review?->headSha] !== [$this->addressed()?->label(), $this->addressed()?->headSha] => $this->retarget($target),
                    null === $line => $this->refuse($why),
                    default => $this->sendsTo(self::lineOf(new Anchor($anchor->path, $line, lineText: $anchor->lineText), $review)),
                };
            }),
            default => $this->refuse($this->api->trans('Another review is shown now, and this line is not one of its lines')),
        };
    }

    private function refuse(string $why): void
    {
        $this->homeless = true;
        $this->api->notify($why, ToastSeverity::Error, seconds: 6.0);
    }

    /**
     * Said, and sent only when asked again: a pull request that loaded while a
     * note to oneself was being written is no place for it.
     */
    private function sendsTo(ReplyTarget $target): void
    {
        $this->target = $target;
        $this->homeless = false;
        if (null !== $target->anchor) {
            $this->reply->retarget($this->onLine($target->anchor));
        }
        $review = '' === $target->review ? $this->api->trans('a new local review') : $target->review;
        $this->api->notify($this->api->trans('This would go to %review% now — send it again to do that', ['%review%' => $review]), ToastSeverity::Warn, seconds: 6.0);
    }

    private function send(string $body): void
    {
        $target = $this->target;
        \assert(null !== $target, description: 'the box is there, and so submits, only while it has a target');
        if ($this->heldBack($target)) {
            return;
        }
        /** @var bool $onFile written by the answer, below */
        $onFile = false;
        $sent = function (?string $error) use ($body, $target, &$onFile): void {
            if (null !== $error) {
                $target === $this->target ? $this->refuse($error) : $this->api->notify($error, ToastSeverity::Error, seconds: 6.0);

                return;
            }
            $this->reply->clearSent($body);
            // The box may have moved on, or have more written in it, by now.
            if ($target === $this->target && '' === $this->reply->text()) {
                $this->dropTarget();
            }
            $this->api->notify($this->api->trans($onFile ? 'Sent on the whole file: this line takes no comment' : 'Sent'), ToastSeverity::Success);
        };
        if (null === $this->addressed()) {
            $error = $this->newReview->start($target->anchor, $body);
            $sent($error);
            if (null === $error) {
                $this->follow();
                $this->store->refresh();
            }

            return;
        }
        $this->store->act(static function (ReviewSource $source, Review $review, \Closure $done) use ($target, $body, &$onFile): void {
            match (true) {
                null !== $target->thread => $source->reply($review, $target->thread, $body, $done),
                null !== $target->anchor => $source->comment($target->read ?? $review, $target->anchor, $body, static function (?string $error, bool $wholeFile = false) use ($done, &$onFile): void {
                    $onFile = $wholeFile;
                    $done($error);
                }),
                default => $source->converse($review, $body, $done),
            };
        }, $sent);
    }

    private function toggleResolved(?Thread $thread): void
    {
        if (null === $thread) {
            return;
        }
        // Still there to be read, or reopened, though resolved ones are hidden.
        $this->unhidden = $thread->id;
        $this->store->act(
            static fn (ReviewSource $source, Review $review, \Closure $done) => $source->setResolved($review, $thread, !$thread->resolved, $done),
            fn (?string $error) => null === $error
                ? $this->api->notify($thread->resolved ? $this->api->trans('Thread reopened') : $this->api->trans('Thread resolved'), ToastSeverity::Success)
                : $this->api->notify($error, ToastSeverity::Error, seconds: 6.0),
        );
    }

    /** The file, at the line when the caret was on one. */
    private function openInEditor(string $path, ?Anchor $anchor): void
    {
        if ('' === $path) {
            return;
        }
        $file = \rtrim($this->api->projectRoot(), characters: '/').'/'.$path;
        if (!\is_file($file)) {
            $this->api->notify($this->api->trans('This file is not in the project'), ToastSeverity::Warn);

            return;
        }
        $open = function (?int $line) use ($file): void {
            if (!$this->open) {
                return;
            }
            $this->close();
            $this->api->openFile($file);
            if (null !== $line) {
                $this->api->jumpTo(\max(0, $line - 1));
            }
        };
        null !== $this->changeset && Side::New === $anchor?->side ? $this->loader->lineNow($this->changeset, $path, $anchor->line, $open) : $open(null);
    }
}
