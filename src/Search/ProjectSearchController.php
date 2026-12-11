<?php

declare(strict_types=1);

namespace Porta\Search;

use Porta\Editor\BufferManager;
use Porta\Editor\DiskText;
use Porta\Editor\DocumentReplacer;
use Porta\Filesystem\LocalFilesystem;
use Porta\Filesystem\ProjectFilesystem;
use Porta\History\SearchHistoryStore;
use Porta\History\SearchPrefsStore;
use Porta\History\SearchScopeStore;
use Porta\I18n\Translator;
use Porta\Support\Files;
use Porta\Support\ProjectPaths;
use Porta\Ui\ScopeKind;
use Porta\Widget\CodeEditorWidget;
use Porta\Widget\Support\ResultsPanelFields;
use Porta\Workbench\Dock\BottomDock;
use Porta\Workbench\Dock\DockToolTab;
use Porta\Workbench\Dock\ResultsPanelMode;
use Porta\Workbench\Notifier;
use Symfony\Component\Filesystem\Exception\IOExceptionInterface;
use Symfony\Component\Tui\Tui;

/**
 * Project-wide text search and replace: the live query, its options, the last
 * result set, and the actions that drive the shared results panel. Owns that
 * state and orchestrates the async {@see ProjectSearch} engine so the IDE
 * coordinator only forwards panel callbacks here.
 *
 * @phpstan-import-type ResultRow from \Porta\Support\ResultRowShape
 */
final class ProjectSearchController
{
    /** The built-in scope kinds, in Alt+S cycle order (saved scopes follow them). */
    private const array BUILT_INS = [ScopeKind::Project, ScopeKind::Directory, ScopeKind::CurrentFile, ScopeKind::OpenFiles, ScopeKind::Module];

    private SearchOptions $searchOptions;

    /** The replacement — and the matches left out — a replace-all that confirms (an empty one, over an incomplete list) was asked once for, awaiting its second ask; null when none is. */
    private ?string $armedFor = null;

    /** Why the list in {@see $lastSearchResults} may not be whole — {@see SearchWarnings}, joined — said as its search answered; empty when it is whole. */
    private string $lastSearchShort = '';

    /** @var \WeakMap<DockToolTab, string> each Search tab's {@see $lastSearchShort}: taking the tab takes its list's */
    private \WeakMap $tabShort;

    /** @var array<string, true> files of this replace the server would not send, by absolute path: left alone, and named */
    private array $unfetched = [];
    private string $lastSearchQuery = '';
    private ScopeKind $scopeKind = ScopeKind::Project;
    /** @var list<ScopeChoice> the Alt+S choices (built-in kinds + saved scopes), rebuilt on open */
    private array $scopeChoices = [];
    private int $scopeIndex = 0;
    /** @var list<string> grep path(s) relative to the project root; `['.']` is the whole project. */
    private array $scope = ['.'];
    /** file mask (e.g. `*.php`, `*.{php,js}`); empty searches all files. */
    private string $mask = '';
    /** @var list<ResultRow> */
    private array $lastSearchResults = [];

    /** Which try at a replace is the current one — {@see fetchedForReplace()}. */
    private int $replaceGeneration = 0;

    /** True while showResultsPane binds its own tab — suppresses the adopt-on-bind hook. */
    private bool $promoting = false;

    public function __construct(
        private readonly ProjectSearch $projectSearch,
        private readonly BottomDock $dock,
        private readonly CodeEditorWidget $editor,
        private readonly Notifier $notifier,
        private readonly Tui $tui,
        private readonly Translator $translator,
        private readonly BufferManager $buffers,
        private readonly ProjectPaths $paths,
        private readonly DocumentReplacer $replacer,
        private readonly SearchHistoryStore $history,
        private readonly SearchPrefsStore $prefs,
        private readonly SearchScopeResolver $scopes,
        private readonly LanguageFilter $languageFilter,
        private readonly SearchScopeStore $scopeStore,
        private readonly ProjectFilesystem $fs = new LocalFilesystem(),
    ) {
        $this->searchOptions = new SearchOptions();
        $this->tabShort = new \WeakMap();
    }

    /** Open the Find-in-Files modal with a fresh query, restoring the last scope + mask. */
    public function open(): void
    {
        $this->rebuildScopeChoices();
        $this->scopeKind = $this->prefs->lastScope();
        $this->scopeIndex = (int) \array_search($this->scopeKind, self::BUILT_INS, strict: true);
        // A saved scope wins when it is still there. Gone — renamed, deleted —
        // and the built-in kind above stands, which is why it is still recorded.
        $saved = $this->prefs->lastSavedScope();
        if ('' !== $saved) {
            foreach ($this->scopeChoices as $index => $choice) {
                if (null !== $choice->kind || $choice->label !== $saved) {
                    continue;
                }

                $this->scopeIndex = $index;
                break;
            }
        }
        $this->scope = $this->resolveChoice($this->scopeChoices[$this->scopeIndex]);
        $this->openModal();
    }

    /** Reset the query/options/mask/results and open the modal seeded from the current config. */
    private function openModal(): void
    {
        $this->searchOptions = new SearchOptions();
        $this->lastSearchQuery = '';
        $this->mask = $this->prefs->lastMask();
        $this->lastSearchResults = [];
        $this->lastSearchShort = '';
        $this->forgetReplace();
        $modal = $this->editor->findModal;
        $modal->open($this->translator->trans('Find in Files'));
        $modal->setScopes($this->scopeLabels(), $this->scopeIndex);
        $modal->setOptions($this->searchOptions->panelState());
        $modal->setMaskValue($this->mask);
        $modal->setHistory($this->history->queries);
        $this->tui->requestRender();
    }

    /**
     * "Open in Find Window": hand the current results off to the persistent
     * results tool window (the shared pane, in full find-in-project mode), seeded
     * from the modal's query/scope/mask/options, and focus it.
     */
    public function promoteToPane(): void
    {
        $this->editor->findModal->close();
        $this->showResultsPane();
    }

    /** Open (or reuse, keyed by the query title) this search's dock tab with the current results. */
    private function showResultsPane(): void
    {
        $title = '' === \trim($this->lastSearchQuery)
            ? $this->translator->trans('Find in Project')
            : $this->translator->trans('Find in Project: %query%', ['%query%' => $this->lastSearchQuery]);
        // The bind hook re-adopts a tab's frozen state — suppressed while WE
        // are promoting, or a same-title re-promote with a changed mask or
        // options would rehydrate the stale definition over the new one.
        $this->promoting = true;
        $tab = $this->dock->showList(ResultsPanelMode::Search, $title, $this->lastSearchResults, ResultsPanelFields::searchResults());
        $this->promoting = false;
        $tab->searchState = new SearchTabState($this->lastSearchQuery, $this->searchOptions, $this->scope, $this->mask, $this->scopeKind);
        $this->tabShort[$tab] = $this->lastSearchShort;
    }

    /**
     * A Search tab took the display: rehydrate its frozen definition so
     * F5/replace/export act on the tab's own query. Fresh tabs (no state
     * yet) and foreign tools are ignored.
     */
    public function adopt(DockToolTab $tab): void
    {
        $state = $tab->searchState;
        if ($this->promoting || null === $state) {
            return;
        }
        $this->lastSearchQuery = $state->query;
        $this->searchOptions = $state->options;
        $this->scope = $state->scope;
        $this->mask = $state->mask;
        $this->scopeKind = $state->scopeKind;
        $this->lastSearchResults = $tab->rows;
        $this->lastSearchShort = $this->tabShort[$tab] ?? '';
        $this->forgetReplace();
    }

    /**
     * Other results listed: a confirm given, or a replace waiting on fetches,
     * was for the ones before — carried over, it rewrote these without a word.
     */
    private function forgetReplace(): void
    {
        $this->armedFor = null;
        ++$this->replaceGeneration;
    }

    /** A Search tab was ✖'d: record its query/mask like a panel close used to, and drop any in-flight run. */
    public function closeSearch(SearchTabState $state): void
    {
        $this->history->add($state->query);
        $this->prefs->addRecentMask($state->mask);
        $this->projectSearch->cancel();
    }

    /** Rebuild the Alt+S choices: the built-in kinds followed by the saved scopes. */
    private function rebuildScopeChoices(): void
    {
        $choices = [];
        foreach (self::BUILT_INS as $kind) {
            $choices[] = ScopeChoice::builtin($kind);
        }
        foreach ($this->scopeStore->scopes as $saved) {
            $choices[] = ScopeChoice::saved($saved['label'], $saved['paths']);
        }
        $this->scopeChoices = $choices;
    }

    /** @return list<string> */
    private function resolveChoice(ScopeChoice $choice): array
    {
        return null !== $choice->kind ? $this->scopes->resolve($choice->kind) : $choice->paths ?? ['.'];
    }

    /** @return list<string> the choice labels shown in the panel's Alt+S selector */
    private function scopeLabels(): array
    {
        return \array_map(fn (ScopeChoice $choice): string => null !== $choice->kind ? $this->qualified($choice->kind) : $choice->label, $this->scopeChoices);
    }

    /**
     * A built-in kind's label, saying where it actually lands right now.
     *
     * `Module` and `Directory` are relative to the file you happen to be in,
     * so the same word means a different search from one buffer to the next —
     * and `Module` has a fallback that means the OPPOSITE of what it promises:
     * with no composer.json above the file it is the whole project. In a repo
     * whose packages live under `plugins/`, editing anything in `src/` gets
     * that fallback, and nothing on screen said so.
     *
     * `Open Files` gets its count for the same reason in reverse: with nothing
     * open it matches nothing at all, and a search that returns no results
     * because its scope was empty looks exactly like one that found none.
     */
    private function qualified(ScopeKind $kind): string
    {
        $label = $this->translator->trans($kind->label());
        // Project and Current File name themselves exactly; anything more
        // would be repeating the label back at the user.
        $named = ScopeKind::Project === $kind || ScopeKind::CurrentFile === $kind;
        $paths = $named ? [] : $this->scopes->resolve($kind);

        return match (true) {
            $named => $label,
            ScopeKind::OpenFiles === $kind => $label.' ('.\count($paths).')',
            default => $label.' ('.(['.'] === $paths ? $this->translator->trans('Whole Project') : \implode(', ', $paths)).')',
        };
    }

    /**
     * Open the modal scoped to a single folder for searching (tree "Find in
     * Files…"). Results stay project-root-relative — only grep's search path
     * narrows — so jump and replace-all keep working unchanged.
     */
    public function openInFolder(string $absDir): void
    {
        $this->scopedOpen($absDir);
    }

    /** Open the same scoped modal (tree "Replace in Files…"); replace runs from the promoted pane. */
    public function replaceInFolder(string $absDir): void
    {
        $this->scopedOpen($absDir);
    }

    /**
     * Open the modal scoped to a folder: remember it as a recent scope and
     * preselect it in the Alt+S cycle. A folder resolving to the root itself
     * (or outside it) falls back to a whole-project search.
     */
    private function scopedOpen(string $absDir): void
    {
        $relative = $this->paths->relative($absDir);
        if ('' === $relative || \str_starts_with($relative, '/')) {
            $this->open();

            return;
        }
        $this->scopeStore->addRecent($relative, [$relative]);
        $this->rebuildScopeChoices();
        $this->scopeIndex = $this->indexOfSaved($relative);
        $this->scope = [$relative];
        $this->openModal();
    }

    /** The choice index of the saved scope labelled $label (falls back to the whole project). */
    private function indexOfSaved(string $label): int
    {
        $labels = \array_map(static fn (ScopeChoice $choice): ?string => null === $choice->kind ? $choice->label : null, $this->scopeChoices);
        $index = \array_search($label, $labels, strict: true);

        return false === $index ? 0 : $index;
    }

    /**
     * Save a folder as a **pinned** search scope (tree "Add to Search Scopes"),
     * so it stays available in the Alt+S cycle. A folder resolving to the root
     * (or outside it) is ignored.
     */
    public function addSearchScope(string $absDir): void
    {
        $relative = $this->paths->relative($absDir);
        if ('' === $relative || \str_starts_with($relative, '/')) {
            return;
        }
        $this->scopeStore->addPinned($relative, [$relative]);
        $this->notifier->flash($this->translator->trans('Added %dir% to search scopes', ['%dir%' => $relative]));
        $this->tui->requestRender();
    }

    /** Run a new query (from the debounced modal/panel input). */
    public function search(string $query): void
    {
        $this->lastSearchQuery = $query;
        $this->run($query);
    }

    /** Apply a file mask (from the panel's Mask field), persist it, and re-run the last query. */
    public function setMask(string $mask): void
    {
        $this->mask = $mask;
        $this->prefs->setMask($mask);
        $this->run($this->lastSearchQuery);
    }

    /** Select a scope choice (from the panel's Alt+S selector), persist built-ins, resolve, and re-run. */
    public function setScopeIndex(int $index): void
    {
        $this->scopeIndex = $index;
        $choice = $this->scopeChoices[$index] ?? $this->scopeChoices[0];
        $this->scope = $this->resolveChoice($choice);
        if (null !== $choice->kind) {
            $this->scopeKind = $choice->kind;
            $this->prefs->setScope($choice->kind);
        }
        if (null === $choice->kind) {
            // A SAVED scope carries paths instead of a kind, so the kind field
            // cannot hold it — and while only kinds were persisted, the one
            // scope a user had gone to the trouble of saving and pinning was
            // the only one a reopened panel could not restore. The previous
            // KIND is deliberately left untouched as the fallback for when this
            // saved scope is later deleted.
            $this->prefs->setSavedScope($choice->label);
        }
        $this->run($this->lastSearchQuery);
    }

    /** Re-run the current query (F5) with the current scope/mask/options — picks up on-disk changes. */
    public function rerun(): void
    {
        $this->run($this->lastSearchQuery);
    }

    /** Toggle a search option (from the modal), reflect it there, and re-run. */
    public function toggleOption(SearchOption $option): void
    {
        $this->searchOptions = $this->searchOptions->toggled($option);
        $this->editor->findModal->setOptions($this->searchOptions->panelState());
        $this->run($this->lastSearchQuery);
        $this->tui->requestRender();
    }

    /** Cancel any in-flight search and record the committed query + mask (panel closed). */
    public function cancel(): void
    {
        $this->history->add($this->lastSearchQuery);
        $this->prefs->addRecentMask($this->mask);
        $this->projectSearch->cancel();
        $this->forgetReplace(); // dismissed: a replace waiting on fetches does not run later, out of sight
    }

    /**
     * Preview a single match line's replacement (for the panel's inline
     * `old → new` display). Uses the same matching semantics as replace-all.
     */
    public function previewLine(string $text, string $replacement): string
    {
        return $this->projectSearch->applyReplacement($text, $this->lastSearchQuery, $replacement, $this->searchOptions);
    }

    /**
     * Replace the kept matches of the last project search with $replacement
     * across matched files — open buffers as one undoable edit, others on disk.
     * Excluded matches (by index into the last result set) are left untouched;
     * to keep those lines intact, only the kept matches' own lines are rewritten
     * rather than running the pattern over the whole file.
     *
     * @param list<int> $excluded match indices to skip
     */
    public function replaceAll(string $replacement, array $excluded = []): void
    {
        $this->unfetched = [];
        if (!$this->fetchedForReplace($replacement, $excluded)) {
            return;
        }
        $this->replaceFetched($replacement, $excluded);
    }

    /**
     * {@see replaceAll()} once every file it rewrites on disk is here — or
     * the server would not send it ({@see $unfetched}).
     *
     * @param list<int> $excluded
     */
    private function replaceFetched(string $replacement, array $excluded): void
    {
        // A multiline query's matches span lines, so the per-kept-line rewrite
        // can't apply — replace over each matched file's whole text instead
        // (no per-occurrence exclude for multiline queries).
        \str_contains($this->lastSearchQuery, "\n") ? $this->replaceAllMultiline($replacement) : $this->replaceKeptLines($replacement, $excluded);
    }

    /**
     * {@see replaceAll()} for a single-line query: only the kept matches' own
     * lines are rewritten.
     *
     * @param list<int> $excluded match indices to skip
     */
    private function replaceKeptLines(string $replacement, array $excluded): void
    {
        $excludedSet = \array_fill_keys($excluded, value: true);
        /** @var array<string, list<int>> $keptLinesByPath */
        $keptLinesByPath = [];
        foreach ($this->lastSearchResults as $index => $result) {
            if (null !== ($excludedSet[$index] ?? null)) {
                continue;
            }

            $keptLinesByPath[$result['path']][] = $result['line'];
        }
        // Out before anything is weighed: no deletion to confirm in what is never rewritten.
        $history = \count(\array_filter(\array_keys($keptLinesByPath), ProjectSearch::inHistory(...)));
        $keptLinesByPath = \array_filter($keptLinesByPath, static fn (string $path): bool => !ProjectSearch::inHistory($path), \ARRAY_FILTER_USE_KEY);
        $keptLinesByPath = \array_diff_key($keptLinesByPath, \array_flip($this->unfetchedHere(\array_keys($keptLinesByPath))));

        if ([] === $keptLinesByPath || '' === \trim($this->lastSearchQuery)) {
            $this->nothingToReplace($history);

            return;
        }
        // AFTER the check above, not before it: with no query and no results
        // there is nothing to destroy, and offering to confirm the deletion of
        // nothing is worse than the silence it replaced. "Nothing to replace"
        // wins, and this only speaks when there is something to lose.
        //
        // An EMPTY replacement DELETES every match, across open buffers and on
        // disk, and the modal closes afterwards. It stays available — refusing
        // would make a real verb a dead key — but it is the one replace-all
        // nothing on that screen can protect you from: the per-match exclude
        // checkboxes render only once a replacement is non-empty, and the
        // footer advertises Alt+A before anything has been typed. So it
        // confirms, the way quitting with unsaved buffers does, and the confirm
        // lives beside the code that deletes rather than in the modal that asks.
        if (!$this->replaceConfirmed($replacement, $excluded)) {
            return;
        }

        $touched = 0;
        $skipped = [];
        foreach ($keptLinesByPath as $relPath => $lineIndices) {
            $abs = $this->paths->absolute($relPath);
            $buffer = $this->buffers->find($abs);
            // The matches are the DISK's lines and offsets: in a buffer with
            // unsaved edits they point at other text — an excluded line
            // rewritten, a kept one missed, a scoped span spliced mid-word.
            // Left alone and named; saved, a search sees what it holds.
            if (true === $buffer?->isDirty()) {
                $skipped[] = $relPath;

                continue;
            }
            if (null !== $buffer) {
                // Replaced in the DISK's bytes, which the matches and the
                // scope's spans were measured in, then held as the buffer holds
                // them: the clean buffer is the same text, but without the
                // byte-order mark that put every span on line 0 three bytes late.
                // Bytes gone, or no longer the buffer's text, measure nothing it
                // holds — read as '', they emptied the buffer.
                $bytes = Files::tryRead($abs);
                if (null === $bytes || DiskText::asHeld($bytes) !== $buffer->document->getText()) {
                    $skipped[] = $relPath;

                    continue;
                }
                $new = DiskText::asHeld($this->replaceLines($bytes, $lineIndices, $replacement, $this->approved($relPath, $bytes)));
                if ($this->replacer->replace($buffer, $new)) {
                    ++$touched;
                }

                continue;
            }
            $old = Files::readWritable($abs);
            if (null !== $old) {
                $new = $this->replaceLines($old, $lineIndices, $replacement, $this->approved($relPath, $old));
                if ($new !== $old) {
                    $this->fs->dumpFile($abs, $new);
                    ++$touched;
                }
            }
        }

        $this->finishReplace($touched, $skipped, $history);
    }

    /**
     * The scope's approved spans in $bytes — the very bytes about to be
     * rewritten, read once. Narrowed once per FILE, not per line: it
     * classifies the whole content, and a replace touches many lines of it.
     *
     * @return array<int, list<array{start: int, length: int}>>|null
     */
    private function approved(string $relPath, string $bytes): ?array
    {
        return $this->languageFilter->approvedSpans($relPath, $bytes, $this->lastSearchQuery, $this->searchOptions);
    }

    /**
     * Whether every file the replace rewrites on disk is here to read. A
     * remote project's search runs on the server, so it finds files whose
     * content was never fetched — their placeholder is empty, and a replace
     * over it would skip them without a word. Those are fetched first, and
     * the replace runs again once the last one lands.
     *
     * Each try is a generation, and only the newest may go on. A fetch that
     * answers at once runs its retry inside this very loop, which replaces:
     * the outer call must then neither replace again nor say it is still
     * fetching, over the toast that says what was replaced.
     *
     * @param list<int> $excluded
     */
    private function fetchedForReplace(string $replacement, array $excluded): bool
    {
        $generation = ++$this->replaceGeneration;
        $paths = [];
        // A file whose every match is left out is not rewritten: neither
        // fetched, nor named as not replaced. Across lines, none is left out.
        $rewritten = \str_contains($this->lastSearchQuery, "\n") ? $this->lastSearchResults : \array_diff_key($this->lastSearchResults, \array_flip($excluded));
        foreach (\array_unique(\array_map(static fn (array $row): string => $row['path'], $rewritten)) as $relPath) {
            $abs = $this->paths->absolute($relPath);
            if (null === $this->buffers->find($abs)) {
                $paths[] = $abs;
            }
        }
        // Each answer asks again for all of them — with itself, since the
        // latest ask for a path is the one its fetch answers — but one the
        // server would not send, which is not asked for again: the last to
        // answer finds the rest here, and the replace runs without those.
        $refused = static fn (string $path): \Closure => static fn (): null => null; // made below, once $again is
        $again = function () use ($replacement, $excluded, $generation, $paths, &$again, &$refused): void {
            $asked = \array_diff($paths, \array_keys($this->unfetched));
            if ($generation === $this->replaceGeneration && \array_all($asked, fn (string $path): bool => $this->fs->available($path, $again, $refused($path)))) {
                ++$this->replaceGeneration; // run: a try still asking — the first, inside whose loop this answered — goes no further
                $this->replaceFetched($replacement, $excluded);
            }
        };
        $refused = fn (string $path): \Closure => function () use ($path, $again, $generation): void {
            // An older try's refusal: not one this try asked about.
            if ($generation === $this->replaceGeneration) {
                $this->unfetched[$path] = true;
                $again();
            }
        };
        $missing = \count(\array_filter($paths, fn (string $path): bool => !$this->fs->available($path, $again, $refused($path))));
        // Superseded: a fetch that answered at once has run the replace, and said so.
        $current = $generation === $this->replaceGeneration;
        if ($current && 0 !== $missing) {
            $this->notifier->flash(
                $this->translator->trans('Fetching %count% file from the server — the replace runs once it is here|Fetching %count% files from the server — the replace runs once they are here', [
                    '%count%' => $missing,
                ]),
                seconds: 4.0,
            );
        }

        return $current && 0 === $missing;
    }

    /**
     * Whether a replace may go ahead: at once with a replacement over a list
     * that is whole; with an empty one — which DELETES every match — or over
     * a list the search says may not be whole ({@see SearchWarnings}), only
     * on the second ask, the first saying why — both in one. Armed for the
     * very next Alt+A, with the very replacement asked about: any search
     * disarms it ({@see forgetReplace()}), or a confirm given once deleted
     * another query's matches later without a word — and one given to
     * replace did not delete, nor one given over some matches others.
     *
     * @param list<int> $excluded the matches left out
     */
    private function replaceConfirmed(string $replacement, array $excluded = []): bool
    {
        $why = $this->lastSearchShort;
        $asked = \serialize([$replacement, $excluded]); // any bytes: a replacement need not be UTF-8
        $confirmed = ('' !== $replacement && '' === $why) || $asked === $this->armedFor;
        $this->armedFor = $confirmed ? null : $asked;
        if (!$confirmed) {
            $this->notifier->warn(match (true) {
                '' === $why => $this->translator->trans('Alt+A again to DELETE every match — the replacement is empty'),
                '' === $replacement => $this->translator->trans('The list may be incomplete (%why%) — Alt+A again to DELETE every match listed: the replacement is empty', ['%why%' => $why]),
                default => $this->translator->trans('The list may be incomplete (%why%) — Alt+A again to replace what is listed', ['%why%' => $why]),
            }); // and a render
        }

        return $confirmed;
    }

    /**
     * Those of $relPaths the server would not send for this replace: left
     * alone — an empty placeholder rewritten would be sent over theirs.
     *
     * @param list<string> $relPaths
     *
     * @return list<string>
     */
    private function unfetchedHere(array $relPaths): array
    {
        return \array_values(\array_filter($relPaths, fn (string $relPath): bool => \array_key_exists($this->paths->absolute($relPath), $this->unfetched)));
    }

    /** Replace every match of a multiline query across matched files' whole text. */
    private function replaceAllMultiline(string $replacement): void
    {
        $matched = \array_unique(\array_column($this->lastSearchResults, 'path'));
        $history = \count(\array_filter($matched, ProjectSearch::inHistory(...)));
        $paths = \array_filter($matched, static fn (string $path): bool => !ProjectSearch::inHistory($path));
        if ([] === $paths) {
            $this->nothingToReplace($history);

            return;
        }
        if (!$this->replaceConfirmed($replacement)) {
            return;
        }

        $touched = 0;
        $skipped = [];
        foreach ($paths as $relPath) {
            $abs = $this->paths->absolute($relPath);
            $buffer = $this->buffers->find($abs);
            // The search read the disk: a match only the unsaved text holds
            // was never shown, so it was never the user's to leave out.
            if (true === $buffer?->isDirty()) {
                $skipped[] = $relPath;

                continue;
            }
            if (null !== $buffer) {
                $old = $buffer->document->getText();
                $new = $this->projectSearch->applyReplacement($old, $this->lastSearchQuery, $replacement, $this->searchOptions);
                if ($this->replacer->replace($buffer, $new)) {
                    ++$touched;
                }

                continue;
            }
            $old = Files::readWritable($abs);
            if (null !== $old) {
                $new = $this->projectSearch->applyReplacement($old, $this->lastSearchQuery, $replacement, $this->searchOptions);
                if ($new !== $old) {
                    $this->fs->dumpFile($abs, $new);
                    ++$touched;
                }
            }
        }

        $this->finishReplace($touched, $skipped, $history);
    }

    /**
     * Nothing a replace may rewrite: said as what it is — the matches there
     * are local history's, kept as saved, or there were none. The toast
     * brings its own render.
     */
    private function nothingToReplace(int $history): void
    {
        if ([] !== $this->unfetched) {
            $this->finishReplace(0, [], $history); // none here to rewrite: those the server would not send, named

            return;
        }
        if (0 === $history) {
            $this->notifier->flash($this->translator->trans('Nothing to replace'));

            return;
        }
        $this->historyKept($history);
    }

    private function historyKept(int $history): void
    {
        $this->notifier->warn($this->translator->trans('Not replaced in local history: its %count% snapshot stays as saved|Not replaced in local history: its %count% snapshots stay as saved', [
            '%count%' => $history,
        ]));
    }

    /**
     * Flash the touched-file count, close whichever surface drove the replace,
     * and refocus the editor — then name the files left alone for their unsaved edits.
     *
     * @param list<string> $skipped
     */
    private function finishReplace(int $touched, array $skipped, int $history): void
    {
        $this->notifier->flash($this->translator->trans('Replaced in %count% file|Replaced in %count% files', ['%count%' => $touched])); // and a render
        $this->editor->findModal->close(); // replace runs from the modal
        $this->tui->setFocus($this->editor);
        if ([] !== $skipped) {
            $this->notifier->warn($this->translator->trans('Not replaced in %files%: unsaved edits the search did not see — save, then search again', ['%files%' => \implode(', ', $skipped)]));
        }
        $unfetched = $this->unfetchedHere(\array_values(\array_unique(\array_column($this->lastSearchResults, 'path'))));
        if ([] !== $unfetched) {
            $this->notifier->warn($this->translator->trans('Not replaced in %files%: they could not be fetched from the server', ['%files%' => \implode(', ', $unfetched)]));
        }
        if (0 !== $history) {
            $this->historyKept($history);
        }
    }

    /**
     * Apply the replacement to only the given (0-based) line indices of
     * $content, leaving every other line — including excluded matches and
     * non-matching lines — byte-for-byte unchanged.
     *
     * And, when the token scope narrows them, to only the OCCURRENCES it
     * approves within those lines. A line is kept when at least one occurrence
     * falls in the requested token class, so rewriting the whole line rewrote
     * the rest too: `$foo = 'foo';` under "in strings" had its variable renamed
     * by a replace that existed to protect it.
     *
     * @param list<int>                                             $lineIndices
     * @param array<int, list<array{start: int, length: int}>>|null $approved    the spans the token
     *                                                                           scope allows, or null
     *                                                                           when it narrows nothing
     */
    private function replaceLines(string $content, array $lineIndices, string $replacement, ?array $approved = null): string
    {
        $lines = \explode("\n", $content);
        // The file's own ending, read off the whole of it: one line split on
        // `\n` keeps only a CRLF's CR, and a break typed into the replacement
        // went in as a lone CR.
        $eol = DiskText::ending($content);
        foreach ($lineIndices as $index) {
            if (null === ($lines[$index] ?? null)) {
                continue;
            }
            if (null !== $approved) {
                $lines[$index] = $this->projectSearch->replaceSpans($lines[$index], $approved[$index] ?? [], $this->lastSearchQuery, $replacement, $this->searchOptions, $eol);

                continue;
            }

            $lines[$index] = $this->projectSearch->applyReplacement($lines[$index], $this->lastSearchQuery, $replacement, $this->searchOptions, $eol);
        }

        return \implode("\n", $lines);
    }

    /**
     * Write the current result set (grouped by file, `line: text`) to
     * `.porta/search-results.txt` and return its absolute path so the caller
     * can open it; returns '' (and flashes) when there is nothing to export,
     * or nowhere: never through a link ({@see Files::throughLink()}), which
     * would have lines the project chose written wherever it points.
     */
    public function exportResults(): string
    {
        if ([] === $this->lastSearchResults) {
            $this->notifier->flash($this->translator->trans('Nothing to export'));
            $this->tui->requestRender();

            return '';
        }

        $lines = [\sprintf('Search: %s   (%d results)', $this->lastSearchQuery, \count($this->lastSearchResults)), ''];
        $currentPath = null;
        foreach ($this->lastSearchResults as $result) {
            if ($result['path'] !== $currentPath) {
                if (null !== $currentPath) {
                    $lines[] = '';
                }
                $currentPath = $result['path'];
                $lines[] = $currentPath;
            }
            $lines[] = \sprintf('  %d: %s', $result['line'] + 1, $result['text']);
        }

        return $this->export($lines);
    }

    /**
     * Write the export's $lines, and say so: its path, or '' when it is
     * not written — through a link, or where `.porta` cannot hold it.
     *
     * @param list<string> $lines
     */
    private function export(array $lines): string
    {
        $abs = $this->paths->absolute('.porta/search-results.txt');
        $written = !Files::throughLink($this->paths->root(), $abs);
        try {
            if ($written) {
                $this->fs->dumpFile($abs, \implode("\n", $lines)."\n");
            }
        } catch (IOExceptionInterface) {
            // A `.porta` that is a file, or read-only: said, as the link is.
            $written = false;
        }
        if (!$written) {
            $this->notifier->error($this->translator->trans('Cannot create %file%', ['%file%' => '.porta/search-results.txt']));

            return '';
        }
        $this->notifier->flash($this->translator->trans('Exported %count% result|Exported %count% results', ['%count%' => \count($this->lastSearchResults)]));

        return $abs;
    }

    private function run(string $query): void
    {
        $this->forgetReplace();
        // Every re-run, not only a typed query's: an option or scope changed
        // under listed results left Alt+A replacing over the old ones.
        if ($this->editor->findModal->isOpen()) {
            $this->editor->findModal->setSearching();
        }
        // A completion landing after the user switched tabs updates the
        // captured tab's model only — never whichever tool is now on display.
        $tab = $this->paneTab();
        $this->projectSearch->search(
            $query,
            function (array $results) use ($query, $tab): void {
                // A language-aware token scope narrows the grep hits to (or away
                // from) comments/strings before they reach whichever surface is live.
                $results = $this->languageFilter->apply($results, $query, $this->searchOptions);
                $this->lastSearchResults = $results;
                $short = SearchWarnings::of($this->projectSearch, $this->translator->trans(...));
                // Kept with the list: what a replace over it asks is about
                // these results, not whichever search ran since.
                $this->lastSearchShort = \implode('; ', $short);
                // A handful of skipped files among thousands is invisible: said, the list is not read as the answer.
                foreach ($short as $warning) {
                    $this->notifier->warn($warning);
                }
                $modal = $this->editor->findModal;
                if ($modal->isOpen()) {
                    $modal->setPreview($results);
                    $this->tui->requestRender();

                    return;
                }
                if (null !== $tab && $this->dock->isToolAlive($tab)) {
                    $tab->rows = $results;
                    $this->tabShort[$tab] = $this->lastSearchShort;
                    $this->dock->refreshIfBound($tab);
                }
            },
            $this->searchOptions,
            $this->scope,
            $this->mask,
        );
    }

    /** The find-in-project tab currently on display (the pane a completion should land in), or null. */
    private function paneTab(): ?DockToolTab
    {
        $tool = $this->dock->activeTool();
        if (null === $tool || ResultsPanelMode::Search !== $tool->mode) {
            return null;
        }

        // A fresh promote assigns the state right after showList; during that
        // window the active Search tab without state is still ours.
        return $this->promoting || null !== $tool->searchState ? $tool : null;
    }
}
