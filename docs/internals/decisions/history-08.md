# Decision history, part 8

Entries in the order they were written. Part of the [decision history](README.md); the verdicts they led to are in [Settled questions](../decisions.md).

## A mirrored frame's surfaces ride a layer of their own (2026-10-01)

A Hebrew audit of every screen went through 33 screens, each bare and then under
the File menu and a mid-bar menu, 226 frames in all. It checked row widths,
shadow placement, corner shapes, and every reordered row against fribidi (255
segments, all equal). It found one defect, on every screen: **an open surface
blanked a hole at its logical position.** With the File menu open, the editor's
left third was empty. Under a mid-bar menu, each line stopped short of the box.
Opposite a toast, the tree's top rows were gone.

`PaneReorder` blanked each surface's logical cells, reordered the panes, and
stamped the surface at its mirror across the row. That only lines up for a
mirrored pane spanning the whole row: part 5 already recorded that "the hidden
cells leave their gap at the MIRRORED span". A verbatim pane keeps the hole where
it was, and a narrow mirrored pane moves it within its own span. The text under
the surface's logical cells was overwritten at compose time, so no reorder could
bring it back.

**The fix composes the surfaces after the reorder.** Under an RTL locale,
`OverlayDelivery` and `MenuOverlayController` push spans to
`Overlay/State/FloatingLayer`, a blank screen-sized canvas, and the panes keep
only the backdrop dim. `PaneSegmenter::surfaces()` hands `BidiTui` the canvas
rows. `PaneReorder` no longer blanks anything (`blankRegions()` is gone) and
stamps each region from its canvas row. The LTR path is untouched.

Two follow-on edges came out of the audit re-run. A region claimed as a rectangle
takes cells no surface paints, and the canvas stamped them blank: the cell beside
the title row, and the one under the far corner. Regions now carry `firstRow` and
`lastRow`. A verbatim box moves as one block without flipping, so rows narrower
than the box were placed a column off; they now carry their `box`.

## Views open in a window, and every modal is one kind of window (2026-10-01)

Settings, Git and Review replaced the editor area, and while one was open the
menu greyed every item off the view's short list — the way to the other views
included. The round moved them into **a movable, resizable window over the
mounted editor**, opened centred at 80% of the workspace; made every floating
surface one kind of window; and moved the docs from an editor tab into a window
of their own.

**Hosting.** A view's region is a live widget tree, so three ways to float it
were weighed against the code:

| Way | Verdict | Why |
| --- | --- | --- |
| Off-tree, as Welcome renders its cards | rejected | `HitTester::rect()` answers null for a widget with no context, nothing joins the FocusManager, `resolveElement()` falls back to the default stylesheet (the theme is lost), and timers and render requests through the context go nowhere |
| A tree widget rendering the region in its own `render()` | rejected | a non-fill leaf renders in the vertical layout's measuring pass with position tracking off (`suppressStack`), so no rect is recorded; and it lands a frame late for panes already composited |
| Attached under a `hidden` host, rendered before each frame | **adopted** | the renderer drops hidden children before layout, so the frame never draws it; between frames the position stack rests at `[[0,0]]`, so `renderWidgetLines()` on a container padded to the window's origin records every rect at its screen cell — no router, divider drag or select list changed. A permanent spike (`ViewWindowPresenterTest`) fails if a vendor bump breaks either premise |

**The menu.** Every item stays enabled. `$viewSafe` survives with its meaning
turned round: not "what may run while the view is open" but "what runs over it";
any other command — from the menu, the palette or a key — closes the window
first, so its effect is seen (`ViewCommandGate`). The gate on keys needed a
list of the workbench's own commands (`ide_menu`, focus cycling, the palette…):
F10 closed the window it was pressed over until it had one.

**One window model.** `WindowFrame` replaced two copies of the drag state
machine (Welcome, Find in Files) and gave the pickers one: a title-bar move,
every edge and corner but the title bar's own edge as a resize handle, a click
beside a window closing it (Welcome used to swallow it). Pickers were
"fixed-centered, not draggable" only as a description; nothing settled it. They
keep the tallest-height rule — placed at their tallest, shrinking from the
bottom — and a resize sets that height.

**The close button is the platform's**: a red glyph leading the bar, title
centred, on macOS; a `☒` ending it elsewhere. The first macOS glyph was `ⓧ`,
which is a circled LATIN letter: strong left-to-right under bidi, and East
Asian **Ambiguous** — a terminal set to draw those wide pushed the whole title
bar a column out on the user's screen. `⊗` is Neutral and bidi-neutral;
`GlyphsWidthTest` pins both buttons to narrow. Under the pointer the button
darkens, with no fill: a red cell read as a hole cut in the frame.

**The docs** are a view window holding the page alone (the region's sidebar and
divider hidden), with a find bar of its own — the editor's sits behind the
window. No help tab exists any more, which also retired the tab list's and the
session's special cases for one.

## The two coverage passes run at once (2026-10-02)

`composer verify` ran its two coverage passes one after the other, though CI
already split them into two jobs because they share no state. Measured at the
defaults (8 processes, 12 shards) on a shared box at load 14–39, alternated
A/B/C/D then D/C/B/A:

| | run 1 | run 2 |
| --- | --- | --- |
| `coverage:src`, pcov over `.` (before) | 138.8s | 134.6s |
| `coverage:src`, pcov over `src` | 124.6s | 129.6s |
| `coverage:plugins` alone | 53.1s | 53.8s |
| both at once | 151.0s | 144.3s |

**Landed: `coverage:check` runs `coverage:parts` through `bin/keep-going
--concurrent`.** Every step starts at once, and each one's output is printed
whole, in chain order, once all have finished. Output stays deterministic, which
was the reason parallel static gates were declined. `VerifyGatesMatchCiTest`
follows a chain handed to `keep-going` the way it follows an `@` reference, and
fails if `coverage:plugins` is dropped from the chain.

**Landed: pcov watches only what each pass grades.** `coverage:src` used
`pcov.directory=.` (excluding `vendor` and `tests`), and the shards did too, so
each pass instrumented the other's code only to filter it out. With `src` and
`plugins`: `coverage:src` −10s (totals `28767/28767` both ways), and the plugin
pass 56.3 / 57.4s → 49.7 / 47.6s (`11811/11811` both ways). The bootstrap's
container-cache-off reason is untouched: it is about which files land in a
worker's data, not about pcov's window.

**The overlap found a race.** Two of six overlapped runs failed one shard,
`assist-hostfilese2e`, and the same shard both times. Run in a loop beside a
`coverage:src`, it failed 1 in 7. `HostFilesE2eTest` took the guest's first
`presence` message as Claude's, but the host's own caret is sent as presence too.
On a loaded box its first sample lands after the welcome and arrives first. The
test now skips the host's own caret, and 14 runs under the same load were green.
Five graded `composer verify` runs before the cache and test fixes: 172 / 135 / 149 / 145 (the red one above, before the fix) / 157s, against ~190s for the two passes alone before.

**Landed: `coverage:src` keeps the container cache on.** Measured at 8
processes, alternated: off 139.7s, on 92.6 / 85.3s (a second off run, 189s, was
taken at load 162 and is not counted). Both reports carried the same
`28767/28767` over all 897 `src` files. history-01 recorded two reasons for the
recompile. Neither has to hold for the gate now:

- *every `src` file lands in some worker's data*: `--require=src` fails any
  file absent from the report, and in a forced red, a copy of the report with
  `src/Console/Workspace.php` cut out passed without it (exit 0) and failed with
  it, naming the file.
- *every worker's PathReducer base collapses to `src`*, or the Merger
  (still `$first['basePath']` in php-code-coverage 14.3.2) drops a worker:
  dropped data can only remove coverage. A file that vanishes fails
  `--require`, and a line only that worker ran shows as uncovered. Either is red
  at 100%. A false green is what the old reason guarded against, and it can no
  longer happen.

**And `--require=src` fired.** In a graded run, `src/Widget/Support/DebugRowKind.php`
and `MatchJump.php` were absent from the report. The recompile had loaded every
class inside some test. With the cache on, a class first loaded outside
collection in every worker (by a data provider, say) never entered any worker's
pcov data. The gate was red rather than falsely green, but it was flaky.
`tests/Support/CoverageSweepExtension` brings back the first reason at the cost of one
compile per worker: under `PORTA_COVERAGE_SWEEP=1` (set by `coverage:src`
only, so `composer mutate`'s per-test map is not handed to one test), it loads
every `src` class in a coverage window of its own, opened at the first
`TestRunner\ExecutionStarted`. That event comes after coverage is initialised and
before any test opens a window. The first version swept inside the first test's
window, and review caught what that misses: PHPUnit discards a skipped, risky or
incomplete test's data, and a file compiled in a discarded window never enters
that worker's data again. A parallel coverage run over `tests/Unit/Help` with
the cache on reported 195 `src` files without the sweep and 897 with it. A run
whose only test skips reported 0 without it and 894 with it. The other 3 are the
classes `tests/plugin-autoload.php` loads before PHPUnit starts, and every real
run has them. A file whose path names no symbol stops the sweep, because
it would otherwise escape it silently.

The bootstrap's pcov sniff stays the default for scoped `composer coverage`
runs, which no gate grades.

**A coverage hole that was luck, not load.** Graded runs failed the plugin gate
on `assist/src/Net/Connection.php:238-239`, the drain branch of `linger()`, while
every test passed. `TransportTest` covered it by closing with a 600 KB message
"past what the socket takes at once". Over loopback TCP it is not: the buffers
autotune, and a fresh socket took between ~330 KB and all 600 KB at once (all of
it in 85 of 200 tries). Then nothing was pending and nothing drained. The first
fix, sending filler until a backlog existed, failed again in a graded run. Between
the last filler and `close()`, the kernel moves bytes to the peer's receive buffer
(an unread pair absorbs up to 3 MB). The flush inside `close()` then empties the
backlog, and the drain hook it fires is the constructor's, not `linger()`'s.
The test now uses a Unix socket pair, which holds a fixed 8192 bytes here in 200
of 200 tries (~200 KB on Linux), with a 1 MB message. It asserts the backlog
after `close()` as its precondition, and it reads from a loop watcher instead of
between `await` turns. The branch was covered in 10 of 10 runs at load 43–78.

**And its sibling in `TunnelTest`.** `testReadingWaitsWhileTheSessionIsBehind`
queued 3x `Tunnel::HIGH_WATER` toward a peer that does not read, then asserted
that reading was held back after `pump(0.2)`. At load ~200 it failed 1 in 26:
the pair absorbed enough during the pump to bring the backlog under the mark, so
reading rightly resumed. It now queues 6x, under the writer's 8 MiB limit, and
asserts the backlog is still past the mark after the pump, so a recurrence names
its cause. After the fix it passed 31 of 31 under the same load.

**Where it ended.** The final tree, graded as five consecutive `composer verify`
runs: all green, 182.8 / 205.1 / 197.5 / 155.0 / 137.9s, while another
project's test runs held the box at load 196–324 on 16 cores. HEAD's chain,
interleaved with new runs at comparable load (166–224): 302.6 / 339.6s,
against 147.8 / 164.6 / 170.1s for the new chain. Roughly half the wall clock,
and both reports were whole every time (`28767/28767`, `11811/11811`).

*Re-opens on:* a shard that fails only when the passes overlap and passes the
same loop alone. Then the overlap is costing correctness, and
`PORTA_SHARD_PROCESSES` is the knob to lower before the overlap goes.

## Opening a project no longer runs it (2026-10-02)

A security audit swept three surfaces: the network-facing code, opening an
untrusted project, and terminal and file handling. The network edges held.
Binds are loopback-only, every token check is `hash_equals`, assist pairs over
SPAKE2 with certificate pinning, secrets are stored 0600, and every
`proc_open` takes an argv array. Opening a clone did not hold:

- `.porta/plugins/*/plugin.php` was `require`d at boot;
- `.porta.json` named `plugins.git.path` and `lsp`, both spawned before any
  keystroke;
- a committed `vendor/bin/phpstan` ran on save;
- phpstan, psalm and php-cs-fixer execute project PHP through their own config
  files, whichever binary reads them.

The fix is the trust gate (decisions.md, Plugin API). The same round fixed what
the sweeps found beside it, one commit each:

- New File truncated a taken name.
- A malformed escape in run output froze the pane and grew memory without bound.
- `str_contains($host, 'gitlab')` handed `GITLAB_TOKEN` to any look-alike host.
- A PNG decompression bomb was decoded before its size was checked; libgd
  allocates outside `memory_limit`, so only the header can stop it.
- assist: a dangling symlink let a guest write outside the project, a read-only
  guest could fetch a gitignored `.env`, and a guest could set the host
  server's `initializationOptions` (symfony-lsp's name a PHP command).
- LSP `WorkspaceEdit` create, rename and delete reached anywhere on disk.
- `.porta/error.log` was written through a symlink.
- Local-history snapshots of 0600 files were left 0644.
- Downloads followed redirects to plain http.

The review of the round found the gate thinner than its claims, and each
claim was then made true:

- A text edit to a file nobody has open is now kept inside the project too, and
  a `..` path is refused before the disk is consulted. `new/..` used to judge
  as inside during validation, then delete the root once `new` existed.
- git reads no attributes for an untrusted repository (`GIT_ATTR_SOURCE` = the
  empty tree), because a `.gitattributes` filter's `clean` runs on a status
  that re-hashes a file.
- A guest may move, overwrite or delete only what the host offered. Renaming
  `.env` to a listed name was fetching it in one more step.
- The relay answers the server's `workspace/configuration` itself, and drops
  `didChangeWorkspaceFolders`.
- A pinned review `provider` picks the forge, never the host.
- mcp's `allow…` flags and any `…Dir` setting are runnable keys too.
- Trust/Restrict judge the session's `IdeConfig::$trusted`, not the file, and
  do not reopen under `PORTA_TRUSTED_FOLDERS`.
- An over-cap OSC is swallowed to its terminator, not printed.
- symfony-lsp's `runtime-indexing` stays off untrusted, even when on globally.

Weighed and left alone:

- Any guest may read debugger variables. That is documented and tested
  ("Any guest can look").
- The MCP lock file is briefly 0644 before its chmod, but `~/.claude` is 0700.
- The mcp socket pointer has no owner check; a test cannot make a socket owned
  by another user.
- An OSC 8 link's URI body passes `AnsiText::inert()`.
- Downloads are not signature-checked; that needs signing infrastructure.
- Trust is still read through `WorkspaceTrust::fromEnvironment()` in the
  config loader, the LSP locator, the legacy-key adopter, git and the tool
  base. They run before the container exists, or are plugin code nothing is
  injected into. Each reads it once per session (the tool base memoizes), so
  one session cannot disagree with itself.

**`TunnelTest`'s catch-up was never load.** `testReadingWaitsWhileTheSessionIsBehind`
kept aborting at the 10 s limit, 2 in 5 runs alone at load ~10. A trace showed
every read returning exactly 8192 bytes: a non-blocking `fread` hands back one
chunk however much it is asked for, and the await read once a turn — about
1000 turns for the ~8 MB queue the 6x fix had made. That fix had made the
abort likelier, not rarer. It now reads until the socket is empty each turn,
and runs in ~1.2 s. `TalksAssist::drain()` reads the same way and was left
alone: its inbox is shared by every peer a test swaps between, and draining
eagerly moved one guest's messages into another's
(`HostServersE2eTest` failed at once). Making that helper read eagerly needs a
per-peer inbox first.


## Problems and inlay hints the PhpStorm way (2026-10-07)

A round asked to make diagnostic messages and inlay hints behave as PhpStorm
does, checked against its documentation rather than memory:

- **PhpStorm writes no message after the code.** Inline problem text there is
  third-party plugins' (Inspection Lens, InlineProblems); JetBrains shelved the
  request. A problem is read from the card on its squiggle (message, `Fix:`
  with Alt+Shift+Enter, More actions with Alt+Enter), from Ctrl+F1, and above
  the docs in Shift+F1. So `diagnosticMessages` now defaults to `none`, and
  Porta has all three. `inlineDiagnostics: true` still maps to `inline`: it was
  an explicit ask for the message.
- **Hints are pills, kept apart by kind**, and a parameter's name shows only
  before a literal, as PhpStorm's default does. `kind` had been dropped by the
  mapper, so the two could not be told apart at all.

**The wrap rule for hints refines history-01's "measure the document line".**
Rows are still measured on the raw line and text never reflows for a hint.
What changed is where a hint may go: segment k shows exactly the raw columns
`[k·w, (k+1)·w)`, and hints are placed only into the cells a segment's text
leaves free, greedily, left to right (`Editor/InlayLine`). Only the last
segment of a wrapped line has free cells, so a hint on a full middle segment
is not drawn. Before, a hint pushed the segment's tail into the next row's
slice while the row count stayed the same, and the end of the line clipped
out of view.

**One column mapping.** Only the caret knew about hints. A click, a drag and a
hover mapped the raw screen column, so they landed off by a hint's width, and
the spans of a window scrolled past a hint were clipped by the screen column
instead of the character it shows. `InlayLine` is now the one placement and
mapping (`screenCol`, `rowStart`, `hit`), and `EditorMouse::pointAt()` is the
one entry every pointer path takes. A cell on a hint answers the character it
sits before.

**The card's fix is asked lazily.** `Lsp/QuickFixProbe` sends one
`textDocument/codeAction` for the problem under the pointer, on the next loop
turn (a pointer route can run inside a frame hook). It keeps the answer until
the file's problems change, and announces only the problem asked about last:
the pool has no `$/cancelRequest`, so a sweep across squiggles leaves earlier
answers cached and silent. `TooltipCenter::refresh()` updates a card in place
when its key still matches, and never brings back one that was dismissed.

## The gutter stops repeating problems; a problem read elsewhere opens in Problems (2026-10-07)

The line-number gutter coloured a problem line's number by severity, drew its
glyph in the marker column, underlined the number when a breakpoint or bookmark
took that column, and said the message on hover. The user asked for none of
it: a problem is the squiggle's, and its card is on the code. The marker column
stays reserved — breakpoints, bookmarks, comments and the stopped line use it.
history-01's bookmark-over-diagnostic precedence is moot.

A problem read in the status bar or as a row of the Alt+Enter list (`menu`
mode) opens in the Problems panel on its row. One command event,
`ProblemRevealRequested`, which `SearchActions` alone handles: show Problems,
then `BottomDock::selectInList` with the row's text, so the right one of
several problems on a line is selected. A note row in a list may now carry
`open`: a click on it closes the list and runs it; the selection still skips
notes, so Enter never does.

## The gutter says a problem by colour again, on a shade of its own (2026-10-07)

A refinement of the entry above, at the user's request: the gutter may show
problems and hint lines by colour and background only, never a glyph, and
gets its own background. A line number is tinted by the worst error, warning
or notice on its line (`GutterError`/`GutterWarning`/`GutterNotice`: the
squiggle's foreground on a shade of its own), and faintly (`GutterInlay`)
where the line's inlay hints show as cards — in the line itself they need no
tint. Every gutter cell sits on `GutterBg`. The tint stops at the number, so
the marker column still belongs to breakpoints, bookmarks and comments, and
there is still no problem tooltip in the gutter. The dark hint tint first
sat on 236, the caret band's own shade; ThemeLockTest's distinct-shade check
caught it, and it is 235.

## The gutter's tint spans the whole gutter, in the terminal's own colours (2026-10-07)

The user found the number-only tint too small and its 256-colour shades
(52, 94, 58) muddy. Previews rendered in their terminal (Ghostty, Dracula)
settled it: the tint covers the line's whole gutter, and the dark theme draws
the gutter with palette indexes 0–15, the colours the terminal's own scheme
defines — black for the gutter, red / yellow / bright yellow on black text
for an error / warning / notice, bright black for a hint line — so it follows
whatever scheme the terminal uses. The 16 colours have no orange: a warning is
yellow and a notice bright yellow here, which is close in Dracula but stays
distinct; the squiggles keep their 256-colour red / orange / yellow.

## The gutter's tint is the severity's own colour (2026-10-07)

The terminal's 16 colours had no orange, so a warning was yellow, and its red
and yellow were not the squiggle's. The user asked for warnings orange and the
gutter consistent with the other severity colours: a tinted line's whole gutter
is now its severity's own colour (`DiagError`/`DiagWarn`/`DiagInfo` — dark
203 / 208 / 220) with dark text, a hint line the inlay pill's shade, and the
gutter's own shade back on the fixed palette (234). `ThemeLockTest` checks the
tints against those roles in every colour theme, so they cannot drift apart.

## Markdown is parsed by Porta's own CommonMark + GFM parser (2026-10-08)

The preview and the F1 browser rendered markdown with a line-at-a-time regex
renderer: no nested lists or quotes, no setext headings, no `_` emphasis, no
reference links, escapes or entities, no task lists, alerts, footnotes or
table alignment, and an anchor-only link rendered as italic and went nowhere.
The ask was GitHub's rendering, with a WYSIWYG mode expected later.

**Own parser, not `league/commonmark`.** The library is spec-compliant, but
its nodes carry only the lines a block starts and ends on; inline nodes carry
no position at all. A WYSIWYG edit has to map a cell of the rendered page to
a byte of the source, inline text included, so the library would have needed
a second position-tracking pass of its own — the hard half of a parser. It
would also have been the first runtime dependency since `tempest/highlight`.

What was built (`src/Markdown/`): the reference implementation's two-phase
algorithm (commonmark.js), every node a `SourceRange` of source bytes, and a
paragraph's text a `MappedText` so an inline node's range survives container
prefixes, partial tabs and table-cell unescaping. Measured against the specs:
**all 652 CommonMark 0.31.2 examples and all 24 GFM extension examples pass**
through a test-side HTML oracle. Three CommonMark examples are pinned to
GitHub's output instead of the spec's, because GFM links a bare URL or address
that plain CommonMark leaves as text (`SpecTest::GITHUB_DIFFERS`). A second
test walks every example's tree: each range inside its parent's, siblings in
order, and verbatim text equal to its source slice.

GitHub's extensions beyond the GFM spec — task items, alerts (`> [!NOTE]`),
footnotes, `:shortcode:` emoji — have their own tests. The emoji table is
gemoji's, cut to single code points of East Asian Width W: a text-default
symbol may draw one column wide or two depending on the terminal, and the
page's columns cannot be wrong.

**Its cost**, measured on `docs/internals/subsystems.md` (70 KB) with the box at
load ~30 from other sessions: a parse ≈17 ms and a layout ≈20 ms, so an edit
the preview redraws costs ≈37 ms, within the 0.15 s feed; a cold render, its
code blocks coloured for the first time, ≈60 ms. The regex renderer it
replaced drew the same page in ≈17 ms, drawing far less of it. A resize lays
out again from the cached parse. Two cuts paid for themselves: the inline
scanner reads a plain-text run whole (`strcspn`) instead of a byte at a time,
and an ASCII word skips the grapheme measure.

*Re-opens on:* a spec version whose examples the parser fails and cannot
cheaply follow, or a parse cost the preview's 0.15 s feed cannot absorb.

## The dependency refresh and mago 1.59, two commits (2026-11-03)

The lock refreshed within its constraints first, mago second, each verified
green alone — so a symfony change could never pass for a mago one.

**The lock refresh surfaced three upstream changes, none caught by a gate
before the suites.** `symfony/tui` put the Program Status Protocol on
`TerminalInterface` (`NonBlockingTerminal` takes both methods from
`TerminalEscapeTrait`, which writes through its own queue — re-read, as its
docblock asks). It also reads Kitty keypad keys as the keys they stand for, so
the keymap test's "unsupported key" became `0`. And `symfony/finder`'s
`VcsIgnoredFilterIterator` now resolves only paths BELOW its directory to their
real path: `GitIgnored::pruner` asked about the root itself in its `/var`
spelling, so on macOS a project an outer repository ignores had its
subdirectories pruned. Only the suite saw that; it is the `/tmp` realpath trap
again, from the vendor side.

**mago 1.59 found 22 things, and most were it getting better.** Four
suppressions for by-reference closures went unfulfilled — 1.59 follows those
writes now — and five `?->` became `->` because it narrows through `$result`
implying `$block`, `$guest` implying `$host`. The cost of the same change: a
counter a closure created INSIDE a loop holds by reference is read as `mixed`
(reproduced on a ten-line file; the same closure hoisted out of the loop is
clean). Typed with a `@var int` at its declaration rather than suppressed per
site: one line per counter, and the day mago follows it, `redundant-docblock-type`
says so.

**The formatter now lays out a concatenation the author broke as a whole**, so
a call chain inside it goes one call per line — 12 files, the first exception
to "never re-wraps". Accepted: `preserve-breaking-binary-expression`, the one
option near it, moved 37 files instead.

**All nine thresholds held exactly** — each fires one below its pin. The two
"tied" holders had dropped below by then (`GraphViewerWidget` 139,
`SettingsFormWidgetTest` 89 methods), and mago 1.47 measures the same tree the
same way: the code moved, not the metric. Measuring under the old binary is
the only way to tell those apart once the files have changed since the last probe.

## Pull diagnostics, and the 2026-09-02 probe re-run (2026-11-05)

Re-probed both PHP servers against the capability table of 2026-09-02:

| capability | phpantom_lsp 6fb245f | phpactor |
| --- | --- | --- |
| `callHierarchyProvider` | ✅ (new) | — |
| `typeHierarchyProvider` | — | — |
| `diagnosticProvider` | ✅ `interFileDependencies`, `workspaceDiagnostics` (new) | — |

**Type hierarchy stays dropped**: still no server to ask. **Call hierarchy now
works with phpantom** with no change here — the feature was gated on the
capability, which is what the gate was for.

**phpantom answers diagnostics only when asked.** Over raw stdio, a file with
two undefined names drew no `publishDiagnostics` in 6 s; a
`textDocument/diagnostic` at 0.5 s after `didOpen` answered both. So Porta,
which only listened, showed none of phpantom's findings. `Lsp/DiagnosticPull`
asks on open and on each synced change, every open file on
`workspace/diagnostic/refresh` and — with `interFileDependencies` — on save,
and feeds each `full` answer down the publish path, owner and all.
`workspace/diagnostic` (the whole-project pull) was left out: the Problems
panel lists open buffers, and nothing else here would read the answer.

## Tests for the diff, by name (2026-11-06)

contributing.md said "there is deliberately no 'test what I touched' mapper",
for one measured reason: 49% of `src/` classes have a same-path test, so a
path-derived selection runs nothing for half the tree and reports green. That
reason is about PATHS. A name search was never measured, so it was.

- **Reach.** 1122 of 1356 class names under `src/` and `plugins/*/src` (83%)
  appear as a whole word in some test file of the four suites.
- **Size.** Twelve recent `fix(...)` commits replayed through a short-name
  grep: median 3 of 1043 test files selected, maximum 103.
- **Run time.** A one-class change (`src/Editor/UndoHistory.php`) ran its one
  test file in 1s through paratest, against `composer test`'s ~90s.

What closes the original objection is the rule for the other 17%: a changed
file that reaches no test file is not dropped, it sends the run to the whole
suite and is named. So is anything outside the PHP roots (docs, `composer.json`,
`config/`, fixtures). Under that rule seven of the twelve commits stayed scoped
and five went whole-suite — three of them for an `mcp` tools file no test names
by its class (`CodeTools`, `CoreTools`, `IdeTools`), one for `DiskText`, one
for `composer.json`.

`--coverage` replaces the hand recipe (history-06, "a clover report over just
the affected test classes"): one serial phpunit under pcov, then each changed
source's `count="0"` statement lines. Serial, so plugin files survive — the
parallel merge loses them.

Mutation-checked: 310 mutants, 93% killed. The 19 survivors are analyser
casts, `array_values` over lists only read in order, `true` values whose keys
alone matter, a `preg_quote` defending names that are always `\w`, and a blank
output line. The first run's survivors (39) found one bug before it shipped:
`array_unique` over the flat argv collapsed the repeated `--coverage-filter`
flags into one.

## Three CI levers, measured side by side (2026-11-06)

CI's long pole was the `tests` job (231–275s in run 42253465404), and two caches
looked missing: `coverage` restored no `.phpunit.cache`, and `coverage-plugins`
restored no `shard-seconds.json`, so its shards ran in name order. Main's own
step times across six green runs swing 188–299s for one job, so a
before/after comparison across runs could not show a 15% change. A throwaway
workflow on `diag/ci-speed` ran every variant in the SAME run instead, four
runs (one seeding the caches, three repeats), step seconds:

| variant | run 1 | run 2 | run 3 | run 4 | mean |
| --- | --- | --- | --- | --- | --- |
| `tests`, `auto` (4) | 195 | 274 | 232 | 269 | 242 |
| `tests`, 6 workers | 241 | 220 | 213 | 199 | 218 |
| `tests`, 8 workers | 217 | 229 | 230 | 223 | 225 |
| `coverage:src`, no cache | 213 | 191 | 143 | 189 | 184 |
| `coverage:src`, cache restored | 199 | 161 | 159 | 135 | 164 |
| `coverage:plugins`, name order | 192 | 162 | 250 | 191 | 199 |
| `coverage:plugins`, longest first | 168 | 177 | 241 | 239 | 206 |

Only the `coverage` cache landed. Oversubscribing helps locally because the box
is 80% idle under the suite; a 4-vCPU runner has far less idle to fill, and the
mean gain stayed under the bar. The shard order loses because four lanes and
~300 shards leave little to schedule.

One flake surfaced on the way, in the uncached `coverage` leg of run 2:
`SharedTerminalTest::testATabIsReadAsItPrintsAndTypedInto` awaited the word
`ready` and then asserted `ready in <project>`, while the child prints that
line in three writes. It awaits the whole line now. A mutant awaiting the wrong
directory times out at that step.


## symfony 8.2 betas, four tool bumps and mago 1.60, one commit each (2026-11-16)

Same order as 2026-11-03: the lock first, verified on the old tools, then one
tool per commit, so a vendor change could never pass for a tool's.

**`prefer-stable` now resolves symfony 8.2 to its tagged betas.** Each tag is
strictly ahead of the dev commit locked before, checked per package. Two
upstream changes reached the suites. `Style::apply()` re-opens an inherited
attribute after a nested span closes, which is what
`PanelRowStyle::withForeground()` did by hand for the selection's colour, so
the workaround went and the row bytes are the old ones again. And
`ConfigCache` now dates a build by its `.meta` file, backdated to the build's
start, so the stale-cache test ages that file too.

**A `zend_mm_heap corrupted` abort predates the round.** One paratest worker in
`coverage:src` died that way on 3 of 7 runs with the new lock and on 1 of 2
with the old one, so the lock is not the cause. The cause, the watchdog's
SIGALRM on a ZTS PHP, is the next entry.

**mago 1.60 extended `literal-named-argument` from function calls to method
calls** — 30,200 new findings. A throwaway Rector rule, fed mago's exact
offsets and PHPStan's parameter names, named 25,800 of them and every argument
after each (PHP allows no positional argument after a named one); about 70
more were done by hand. The rest cannot be named, and the reason is upstream:
the rule does not skip a `@no-named-arguments` method (all of PHPUnit's
Assert API), which the analyzer then refuses named, nor a literal in or before
a variadic (carthage-software/mago#2741). So the rule excludes `tests/` and
each plugin's tests until #2741 ships, and the 30 production sites, all on a
variadic, carry an inline `@mago-expect`. src/ and plugin src/ stay enforced.

A baseline was generated and dropped. mago keys an entry on the literal's
text, so every new assertion message would have needed a regenerated
2.8 MB file.

**The analyzer's 35 new findings split three ways.** Mago getting better:
redundant casts and `@var`s on test constants and filtered lists, two `?->` on
readonly properties narrowed earlier, and a closure type that said
`ToolCaller=` (callable WITHOUT a caller), where every caller passes one and a
one-argument handler still fits `ToolCaller`. Mago being wrong: its stub says
a `SimpleXMLElement` attribute offset is never null, and PHP gives null for a
missing one (checked), so two sites carry the suppression. And one real
mismatch: `PortaCommand` typed the closure it hands `SelfUpdate` with a
required second argument, while `SelfUpdate` calls it with one.

**Eight of nine thresholds held.** Cyclomatic fell from 143 to 141
(`LspMapper` and `MouseRouter`), and 1.59 measures this tree the same way:
`Document`, at 143 two weeks ago, is at 130–134 after the editor fixes since.

*Re-opens on:* mago#2741 shipping — drop the rule's test excludes and the
`@mago-expect`s, and convert the rest.

## The freeze watchdog's alarm crashed ZTS PHP (2026-11-17)

**The `zend_mm_heap corrupted` aborts in local `coverage:src` were
`FreezeWatchdog`'s SIGALRM.** paratest's `--functional` runs one test per
worker, so its crash report names the crashing test, not the `[loop-leak]`
lines above it. Five of eight aborts named
`SettingsPagesGoldenTest::testEveryPageReadsAsItDid`, two more a settings
screen. That test renders every page in one synchronous stretch; under load
(~400 on 16 cores) it blocks the loop past the 5s alarm, and one abort came in
the same second as the second alarm of its worker.

Measured, one process per run, pcov on, as `coverage:src` runs it:

| Alarm | Runs | Aborted or hung |
| --- | --- | --- |
| 1s (temporary patch) | 15 | 4 — three `zend_mm_heap corrupted`, one spinning 4h38m in `zend_hash_find` |
| off | 14 | 0 |

A standalone script under a `kill -ALRM` storm, with a `usort` whose comparator
calls a userland function, segfaulted 2 of 6 times on Homebrew's 8.5.12 ZTS and
0 of 6 on 8.5.11 NTS and NTS-debug. lldb caught it: `EXC_BAD_ACCESS` at address
0 in `pcntl_signal_handler`, on **thread #2**, while the main thread sat in
`zend_array_destroy`. `alarm()` signals the process; macOS hands it to any
thread that does not block it (a libdispatch worker exists in every PHP
process); and ext-pcntl's handler reads `PCNTL_G()` with no check that it runs
on a PHP thread. Under NTS those globals are process-wide and the handler is
harmless anywhere. Not pcov's doing: a pcov rebuilt against 8.5.12 crashed as
often (1 of 4 runs against 2 of 4), and the storm crashes without pcov.

**So the alarm is off by default on ZTS** (`signalsAvailable: !PHP_ZTS`). The
cost is real: the `loop blocked` backtraces history-06 grouped (41 of them)
came from this alarm on a ZTS PHP. A hard hang now leaves only the `stalled`
line once it lets go, and `docs/troubleshooting.md` says so. A crash loses the
session; a missing backtrace loses a clue.

*Re-opens on:* ext-pcntl's handler forwarding a signal from a non-PHP thread,
or a way to block SIGALRM on threads PHP does not own. Reported 2026-11-18 as
php/php-src#25541, with a fix proposed in php/php-src#25542 (PHP-8.4). The crash
needs ZTS built with `--disable-zend-signals`, as Homebrew's `php-zts` is: with
zend signals on, `zend_signal_handler_defer()` catches the foreign thread
first. The gate stays `!PHP_ZTS` rather than narrowing to that build, because
what zend signals do instead was only read, not measured: the code hands the signal to the
pre-PHP disposition, which for SIGALRM is to end the process.

## PHP 8.6: the runtime moves, the floor stays at 8.5 (2026-11-23)

PHP 8.6.0 is out. Every CI job but two legs moved to it. composer.json still says `>=8.5`, and its platform pin stays
8.5.0, so the lock resolves for the floor. 8.6 additions reach 8.5 through
`symfony/polyfill-php86`. The `tests` and `behat` jobs each keep a PHP 8.5 leg
(`PHP_FLOOR`) to prove the floor still runs. mago's `php-version`, custos and the
rector set stay at 8.5, so 8.6-only syntax cannot land.

**What it already ran.** `composer why-not php 8.6.0` was empty. `php -l` was
clean over every tracked file, and the full UPGRADING list of deprecations and
breaks, grepped across src, plugins, bin, desktop and tests, found nothing live.
The phpunit config's `failOnDeprecation`/`failOnNotice` made the suites the
real check.

**What changed without a line of ours: the loop driver.** revolt/event-loop 1.1.0,
already in the lock, makes `DriverFactory` pick `IoPollDriver` (8.6's `Io\Poll`:
kqueue on macOS, epoll on Linux) on PHP ≥ 8.6. Below 8.6 it keeps
`StreamSelectDriver`, because the io-poll polyfill only wraps `stream_select()`.
The suite pinned `StreamSelectDriver` after each test (`LoopIsolationExtension`),
so on 8.6 every test after a worker's first ran a loop the IDE never runs. The
reset now installs the factory's pick, and
`LoopIsolationExtensionTest::testTheFreshDriverIsTheOneProductionGets` holds it.
It fails on 8.6 when StreamSelect is hard-coded back. The real IDE was driven on
both drivers, alternating A/B/A/B, at load 330–400. Each run booted, took typed
input, followed a SIGWINCH resize (120×40 → 110×35, read off the frame dump) and
quit with exit 0. A PTY read through `IoPollDriver` arrived in 0.229 s against
StreamSelect's 0.225 s, for a 0.2 s sleep. paint and gap percentiles were alike.
A heavier drive, a 200-key burst and 120 cursor moves, ran in 16 alternating
pairs at load 178–477. IoPoll's paint p95 was the worse in 10 pairs and the better
in 6, which is chance (p ≈ 0.45). The render share moved with it in nearly every
pair, and render is pure CPU that no driver touches, so the spread is the load's.
paintMs is render + bidi + write, wall time inside a paint. The load-blind measure
is CPU per readable round-trip, from rusage, with 9 idle watchers like an IDE's, in
4 alternating pairs: IoPollDriver 2.9–3.2 µs, StreamSelectDriver 3.2–4.0 µs. It is
cheaper in every pair, and microseconds either way against paints of milliseconds.
No difference shows in the IDE, so the factory's pick stays.

**`clamp()`, where the bounds are ordered.** 8.6's `\clamp()` throws a
ValueError when `min > max`. The house idiom, `IntMath::clamp` and the hand-rolled
`max($lo, min($hi, $v))`, lets `$lo` win instead, and 45 call sites lean on that:
`count - 1` on an empty list, a pane with no room. So `\clamp()` replaced it only
where the bounds are constants or provably ordered: Backoff, PaneSplit,
`Document::clampCol`, WordRange, StructuralSelection, TextMetrics,
SourceReveal's column, ResultsPanelWidget (behind `count > 0`), MermaidSceneRows,
ZoomPanModel's pan and SharedText. MermaidFenceElements kept min/max: for a NAN
input min/max gives 1.0, `\clamp()` gives NAN. The polyfill and native `\clamp()`
were checked to agree, ValueError included, on 8.5 and 8.6.

**For free on 8.6:** `JsonException` names the line and column, so a broken
`.porta.json` or plugin manifest says where (`IdeConfigTest`, `RequiresPhp`).

**What 8.6 caught.** One deprecation in all of `coverage:src` (11,681 tests): the
`tests/Support/Probe::invoke()` seam passed an object to `invokeArgs()` for a
static method, which 8.6 deprecates. It now passes null. `GithubInstallerTest`,
under `failOnDeprecation`, fails on 8.6 without that. On 8.5 the suites
(14,752 tests) and Behat (494 + 10 scenarios) are green apart from one
`IdePhpUnitPluginTest` 10 s timeout at load ~374. That test passed twice alone,
in 23 s and 16 s for 6 tests.

**Mutation.** `composer mutate` over the converted `src` lines left 6 survivors.
All were boundary mutants that `IntMath::clamp` and `min/max` with the same
constants had carried untested. PaneSplit's 10‰/990‰ share bounds and a negative
column in WordRange and SourceReveal now have tests that kill each one, checked
by hand. The three plugin sites were mutated by hand, 8 mutants, all killed.

**custos 0.1.14 → 0.2.5**, in the same round. 0.2.3 turns its type checking on at
the `proven` level. That raised two `MemberAccessOnNonObject` false positives,
both reproduced outside Porta. One is a loop over `?WeakMap ?? []`, whose keys
custos types as the array's `int|string`. The other is a `@var`-typed local
re-typed from `ReflectionClass(<array key>)`. Each is suppressed where it stands
with `@custos-ignore` (type rules ignore `@noinspection`). 0.2.5's
`UnavailableFunction` is silent on `\clamp()`, because polyfill-php86 declares it.

**The desktop's bundled PHP is 8.6.0, without phpmicro's patches.** static-php-cli
2.8.5 (the latest release, 2026-04-18) stopped on 8.6.0 at phpmicro's
`cli_checks_80.patch`. 8.6 support (static-php-cli#1226, `cli_checks_86.patch`) is
merged only on the unreleased `v3` rewrite branch. Those patches serve the micro
SAPI, which Porta never builds (`--build-cli`), and `SourcePatcher::patchMicro()`
takes its list from `SPC_MICRO_PATCHES`. `build-php.sh` sets that empty. The
list held more than `cli_checks`, and two of the others touch the CLI. On Linux,
`disable_huge_page` stops php-src aligning its segments on 2 MB pages; that
alignment is php-src's own default, which micro turns off for its appended
payload. On macOS, `macos_iconv` forces `-liconv`; 8.6 links libiconv 1.19
without it, and `iconv()` transliterates and converts as it should. Re-applying
either is no gain: 2.8.5's version table stops at 85, so on 8.6 it falls back to
the `_80` variants. Linux also needed `--enable-pic` in place of the
`--with-pic` that 8.6's configure refuses. `build-php.sh` passes 2.8.5's own
configure prefix with that one swap, as v3 does. The macOS
arm64 build then passed `check-php.php`: NTS, every extension, a real PTY. Only the
php tarball's lock line moved, and its digest is php.net's published sha256.
*Re-opens on:* a static-php-cli release with an 8.6 patch set, if the micro SAPI is
ever wanted.

**Deferred until the floor is 8.6** (syntax or API with no polyfill): partial
function application (`f(1, ?)`), readonly property defaults, `#[\Override]` on
constants, `Time\Duration`, pack/unpack endianness modifiers, and the stream error
API. `StreamErrorMode` could replace the `set_error_handler(static fn () => true)`
swallowers in PngRaster, RasterImage, FindBarWidget and PortaJsonWriter.
`grapheme_strrev()`, `SortDirection` and `ARRAY_FILTER_USE_VALUE` are polyfilled
but have no call site. The ZTS alarm gate (`!PHP_ZTS`, the 2026-11-17 entry) stays:
php/php-src#25580 and #25581, its successors, are still open and not in 8.6.0.

## mago 1.65: no pin moved, and tests are linted for named literals again (2026-12-12)

**All nine metric pins were re-bisected under mago 1.65.1, and none moved.**
Each is still the lowest value with no finding. The bump changed nothing these
rules measure.

**mago#2741 shipped, so `literal-named-argument`'s exclusion of every
`tests/` folder is gone.** It was hiding 294 ordinary findings as well as
PHPUnit's. All 294 were on plain function calls (`\range(1, 4)`,
`\file_put_contents($p, 'x')`), and two were on local closures. A throwaway
script named each flagged argument and every argument after it, taking the
names from reflection; the closures were done by hand. Naming made the Behat
`RunContext` PNG builder a token-for-token clone of the image viewer test's, so
both now use `tests/Support/PngFixture`. The production `@mago-expect`s for a
literal before a variadic stay: mago still flags those, as unfulfilled-expect
would say.

## Review starts from the changes, not from the threads (2026-12-28)

**The Review view is a changeset with a review laid over it.** It listed
threads by file, so a file nobody had commented on was not there, and a branch
without a review was an empty view. `Model/Changeset` is separate from
`Review`, which became optional: the branch's review, else what is not
committed, else the last commit. The model for the look and the keys is
nkzw-tech/codiff; `o` stays "open in the editor".

**Reading a changeset whole is cheap; drawing it whole is not.** 43 files
(5,269 lines): git 22 ms, parsing 2 ms, highlighting and drawing everything
114 ms. 1,626 files (145k lines): 140, 75 and over 700 ms. So one `git diff` for the
range, a height per section, and rows, colours and paint only for what is on
screen. With 1,686 files a wheel step then paints in 0.5 ms and a jump to
another file in 1.3 ms (at most 28); laying the heights out takes 150 ms, 230 under soft
wrap, once per load. Folding one file re-measures that file alone: 130 ms
became 0.3.

**A comment is bound to the review it was started on.** Resolved at send time,
a note begun on local changes would have been posted to a pull request that
finished loading while it was written. When the two differ, Porta says where it
would go and sends it only when asked again.

**Viewed marks are not believed from the repository.**
`.porta/review-viewed.json` is the user's; a branch that commits one could show
its own changes as read. Git is asked at each load whether it tracks the file,
under any case, and an unanswered question counts as yes.

**`porta review` hands its target over in an environment variable**, which the
plugin reads and removes on activation, and the view opens one loop turn after
`IdeReady`: the restored session takes the focus after that event. The launcher
three commands needed is `PluginCommand::launchPorta()`; assist's copy had not
been dropping the restart handoff from the environment. It becomes the IDE
(`pcntl_exec`) rather than starting one: as a child, the IDE outlived a command
that was ended, and ran on with nobody at its terminal.

**On a narrow terminal the diffs take the window, rather than the list a
smaller share.** At 80 columns the window is 60 wide inside: the list's 40 left
the diff 19, and no split of 60 shows a line of code beside a file name. So the
pane with the keys has the room, under 90 columns inside. Hidden, not detached
as a narrow `PaneSplit`'s side is: what the view focuses there has to still be
in the tree.

**A GitLab position is asked for, not computed from what is on screen.** A note
on a line nobody changed must quote its number in both files, and any note both
names of a renamed one. The view knows them; the editor's command and an
agent's `review_comment` do not, so `GitLabSource` reads the merge request's own
diffs before it writes: one more request per new thread.

*Re-opens on:* a changeset whose heights take longer to lay out than git takes
to diff it, measured on a real repository.

## Running Porta on RHP — studied, not feasible (2027-01-01)

Asked whether Porta could run on [RHP](https://github.com/vuenice/rhp), a PHP-family
language in alpha. Done on a throwaway copy with rhp 0.2.4-alpha.1 (f3149bd, debug
build) against PHP 8.5.13; `plugins/` and `config/` were not migrated, and speed was
not measured.

**Migrating `src/`.** `rhp migrate` aborts on the tree as it is: it takes an unspaced
concatenation (`$line.Sgr::RESET`, 47 files) for code already migrated. With those 47
converted by hand, all 1166 files change and 339 (29%) then check clean, but they are
the small ones: 5.5% of the lines, 19 lines at the median. 3062 errors in the other
827, a floor, since a syntax error hides the ones after it: 2420 RHP0102 (syntax it does
not have, such as `f(...)` and typed constants), 549 RHP0106 (positional with named
arguments). 125 of the 256 PHP functions `src/` calls do not exist at run time, and
`rhp check` does not say so.

**What blocks it**, each run and seen to fail:

| Missing in RHP | Porta needs it for |
| --- | --- |
| loading source at run time (`require $file`, refused by design) | plugins, their autoloader, the compiled container |
| `proc_open`, signals, pty | every tool, language server, debugger and terminal |
| `stream_select`, non-blocking streams, suspendable fibers | Revolt, so the whole loop |
| a project's own PSR-4 classes at run time | everything |
| reflection on attributes | the container's autoconfiguration |
| `$this.prop[$k] = $v`, which is lost silently | 446 such writes in `src/` and `plugins/` |

Also seen: `$m["a.b"] ?? null` misses a key that is there, `file_get_contents()` turns byte `ff`
into `efbfbd`, and `"\e[1m"` is printed as written. `revolt/event-loop` has errors in 23
of its 26 files.

**What does work**, against the first guess: reading a terminal byte by byte, blocking
reads in the background (`Future::run`) and polled timers. `Argv` and a small readonly
class gave PHP's output after one or two repairs.

**Verdict.** Not a port to start. Porta opens, colours, lints and runs RHP files instead.
