# Subsystems

Orientation for each part of the workbench. Read the section for the area you
are about to touch.

## The event loop

`revolt/event-loop` drives both the `symfony/tui` render/input loop and all
async work: LSP over stdio, git subprocesses, the integrated terminal PTYs (one
per session), run configurations. **Nothing blocks.** Long operations are timers
or callbacks on the shared loop.

Recurring work that touches the filesystem is **sliced**: the reconciliation
poll (`FilesystemReconciler::pollSlice()`, armed in `Ide::run()` at 4Hz) checks
at most four buffers and eight tree directories per tick, so a big project
degrades to slower change *detection*, never a longer loop stall. The
synchronous full pass (`Ide::pollFilesystem()`) remains the seam tests drive
when they need an external edit's effect observable immediately.

A slice count is only half of it: **one `is_file()` can block for twelve
seconds** on a loaded box — 35 of the 41 blocked-loop backtraces in the user's
own `freeze.log` are stopped inside exactly that. So `Editor/PollBackoff` times
every slice and stands the poll down when one overruns 50ms, doubling the gap on
each further overrun up to 30s and dropping back to every tick as soon as a
slice is quick again. The freeze cannot be made shorter; it can stop happening
four times a second. `Support/DiagnosticLog` is the same lesson one layer down:
an append is ONE filesystem call (the write), because the directory check is
memoised and the size cap is counted from each write's return value — five of
those 41 backtraces were the watchdog's own stall line blocking on the very
stat it did not need. Durations there are compared in whole **microseconds**
(`Clocks::microseconds()`), because a float second carries the epoch in its
mantissa and a duration built from two of them lands a hair either side of the
threshold it is meant to sit on.

**No child outlives the IDE.** A language server, a debug adapter, a run, a
terminal's shell or a plugin's process is a child, and a child outlives its
parent unless something ends it. The quit's teardown stops them, but it leans
on loop timers that never fire once the loop has stopped, and a closed
terminal, a crash or a kill skip it outright — a quit left a stubborn server
running, and a day's restarts left eighteen, each at most of a core.
`Support/OrphanGuard` is one `/bin/sh` watcher per IDE, reading from a pipe
only the IDE writes: the pid of each `JsonRpcTransport` child (`watch()` on
start, `forget()` once reaped, so a reused pid is never taken for one) — a
plugin's too, through `CodeIntelligence::serverTransport()` — and —
`guardGroup()`, from `Ide::run()` on a real terminal — the IDE's own process
group, when the IDE leads it as a shell's job does, which every other child
joins unless it leaves on purpose. When the IDE ends, however it ends, the
kernel closes the pipe; the watcher gives what is listed a second, then
terminates it, then kills it, the group last. It ignores the hang-up,
interrupt and terminate a closed terminal sends the whole group. The
teardown's own stops run in a nested `finally`, so a write to a terminal that
is gone cannot skip them.

## Rendering

Widgets render to `string[]` measured in **display columns**
(`mb_strwidth`, `AnsiUtils::visibleWidth`), so CJK and other wide characters and
ANSI-styled text align correctly.

**Never re-slice your own sliced ANSI output in a loop.** The vendor slicers
(`AnsiUtils::sliceByColumn`/`sliceWithWidth`) replay every escape they skip
into each slice, so an accumulate-and-reslice fold multiplies escapes
*geometrically* — this one pattern produced four separate scroll-freeze bugs
(the decoration-span fold, indent guides, inlay hints: OOM at ~12 iterations;
see `LineDecorator::applyAll`'s docblock). Apply N decorations in ONE pass
over the raw line: spans go through `LineDecorator::applyAll`, insert/overlay
loops slice the raw line once per gap. A single bounded splice per row
(`OverlayCompositor::into`, `ModalShadow`) is fine.

**Slice with the vendor's `sliceByColumn`, `sliceWithWidth` and
`truncateToWidth` directly** (or `AnsiText`). Until symfony/tui d0adb8b their
fast path sized a run with `mb_strwidth()`, one column per combining mark, and
Porta wrapped them in `Support/AnsiSlice`; the wrapper went with that fix. The
marked-line cases in `AnsiTextTest` and `OverlayCompositorTest` fail on the old
vendor, so a regression upstream shows up there.

**A row reaches the terminal inert.** Text is shown, never obeyed: a file
name, a branch, a toast or a peer's name can carry an escape (a repository can
hold a file named with one), and an OSC 52 in it would write the user's
clipboard just by being on screen. `BidiTui` runs every finished row through
`AnsiText::inert()` before the write. It keeps colour (SGR), hyperlinks (OSC 8)
and the cursor marker, and drops every other control. A sequence a widget
needs beyond those three is written to the terminal between frames, as the
kitty graphics commands are, never inside a row. Unchanged rows are sent as
the last frame sent them, so only changed rows pay for the filter.

**Styled text as markup.** `Styles::format()` renders Symfony Console's formatter markup against the
active theme. It lives in `Ui/Markup`: `MarkupParser` is Console's own tag
grammar and escaping, and `StyleSpec` maps a tag onto a tui `Style`.
- **Named tags.** Console's four named styles map to roles. Every `Role` is
  also a tag under `Role::tag()`, which is the name its `.role-*` selector is
  built from.
- **Flat runs.** Output is painted the way Console paints it. Each run of text
  gets the merged style of every tag around it. So a single span is byte for
  byte `$style->apply($text)`, and a closed inner span gives back the
  surrounding foreground, which a hand-nested `apply()` does not.
- **No cache.** The tree is re-parsed each call, so a theme switch recolors
  like any role lookup.
- **Wrapping.** `formatLines()` wraps the plain text and then styles each line
  whole. Use it when a body wraps, as the toast card does.
- **When not to use it.** Markup is for assembling spans of whole roles. The
  byte-level seams stay byte-level: splicing into a styled line, open-only
  `getAnsiRestore()` runs, decorator open/close pairs, and SGR-58 underline
  colours.
- **`Markup` values.** A `Markup` value object carries markup through the
  notifier. A bare string there is always literal, so nothing reaches a tag
  without saying so. `Translator::markup()` escapes its params.

Widgets cache their rendered output, and `invalidate()` only bubbles **up** — so
a change that must relabel the whole tree, such as a live locale switch, has to
clear render caches recursively. That is what the chrome-root sweep is for; see
[container.md](container.md).

Layout is horizontal and vertical `ContainerWidget`s. Sizes come from rendered
content, with proportions persisted per project.

**Frame scheduling** lives in `Ui/BidiTui`, layered over the vendor's flag +
adaptive-ticker model. `requestRender()` additionally queues ONE deferred
`tick()` per burst, so input paints in the same loop iteration instead of
waiting out the ticker's fresh 10ms repeat (the ticker stays as the retry
fallback). While the `NonBlockingTerminal` still holds undelivered bytes,
`processRender()` skips frame generation (back-pressure without blocking); the
writer's `onDrain` hook, armed on the first skip, repaints the moment the tty
catches up. An idle Tui goes fully quiet — `BidiTuiTest` soaks for it.

Frame generation is **capped at 60fps** (`MIN_FRAME_INTERVAL`): a trackpad
fling delivers each wheel report as its own stdin chunk, and uncapped that was
one full frame per event — enough to saturate the loop. A frame inside the
window is skipped with ONE trailing `Scheduler::delay` wakeup for the
remainder, so floods coalesce to the cap rate and the final resting frame
always lands. An idle→event frame still paints immediately, and
`requestRender(force: true)` (resize, the test `frame()` idiom) bypasses the
cap. Pacing is wired by `Ide` via `setFramePacing()`; bare test rigs that skip
the call are uncapped. `Support/PerfCollector` (always on) logs per-second
frame/input evidence to `.porta/perf.log`, with the paint time split into
`renderMs` (widget tree), `bidiMs` (the RTL reorder — zero in an LTR session)
and `writeMs` (ScreenWriter/tty), the editor
widget's own share as `edMs`, the syntax-parse kind counters
(`hlFull`/`hlSplice` — whole-document re-parses vs incremental splices, fed
by the highlighter's `onParse` seam), the terminal backlog and the 1-minute
load average per beat — and any single frame over 100ms gets an immediate
`slow-paint` line naming the layer. **A timing field with no samples prints
`-`, not `0.0`**: a percentile of nothing is not a fast measurement, and
`edMs` is the one field with no counter beside it to give the difference away
(`paints=0` explains an empty `paintMs`; nothing says whether the editor
rendered). Reading a real log as though `edMs p50=0.0` meant "the editor is
free" is how you conclude the frame's time is elsewhere in the tree when the
log never said so. BidiTui always runs the manual render
path (byte-equivalent to the vendor's, verified) so the three phases can be
timed separately. **`bidiMs` is not decoration**: reordering one 226x67 frame
costs ~8ms, so until it had its own number an RTL session's own mirror read as
8ms of terminal write on a tty whose `pend=0` said it was keeping up — and
`slow-paint` named the tty for work the tty had not done. The mirror is
**memoised per row** against the previous frame (line + pane runs + floating
boxes, all three, rebuilt whole each frame): a repaint changes a row or two, so
a steady-state RTL frame costs 0.55ms where it cost 2.96ms, and an all-miss
frame costs what it always did. The first painted frame also stamps a one-shot `boot` line
from `Support/BootTrace` (created in the console entrypoint, published as a
synthetic like IdeConfig): cumulative `prelude`/`container`/`plugins`/
`eager`/`wired`/`firstPaint` milliseconds, so a "starts slowly" report
carries its own phase numbers.

**Overlay quiescence invariant**: the floating-surface presenters re-deliver
their spans on every frame hook, so the three span setters in
`MenuOverlayHostTrait` early-return on identical spans. An unconditional
`invalidate()` there turns any visible toast/picker/modal into a
self-sustaining 60fps repaint loop (invalidate → revision bump →
`Tui::tick` re-requests → next frame → hook re-delivers). The flip side:
that loop used to repaint everything constantly, hiding widgets whose
Porta-level line memos (the file tree, the side tab bar) never saw a chrome
sweep — which is why `ChromeInvalidator` must `invalidate()` (bump
revisions), not merely `clearRenderCache()`, as it walks the tree.

**Pixels, when the terminal draws them** (`Ui/Graphics/`). `TerminalGraphics`
probes once, deferred into the loop so raw mode is on: a kitty graphics query,
`CSI 16 t` for the cell size, then DA1 — every terminal answers DA1, in order,
so DA1 with no `OK` before it is a clean "no", and a timeout covers silence. The
replies arrive as input; its listener sits above the perf counter and the
dispatcher (priority 2000) and swallows them, or they would dismiss tooltips as
keypresses. WezTerm, Konsole and tmux are refused without asking (they answer
but cannot draw a placeholder); `PORTA_GRAPHICS=kitty|off` overrides. Its
transmit/place/delete commands are cursor-neutral and `q=2`, so they are
written straight to the terminal between frames. Two things were learned the
hard way, both in [the pixel-graphics entry](decisions/history-07.md) of the decision history: a pane never paints real placeholders — the
combining marks make the vendor's prefix slicers measure a cell three columns
wide, which cut every overlay splice short — but one-column plane-16 stand-ins,
which `BidiTui` expands (`KittyPlaceholders::expand`) on the finished frame
just before the write; and Ghostty ignores a virtual placement's source
rectangle, so `ImageViewer\PixelPlacement` cuts the view out itself and sends
it, alternating two image ids so a new view is new cell TEXT the differential
writer has to rewrite. The cut maps the view's cells exactly: what lies off the
picture stays transparent rather than the picture stretching over it, so a
point sits on the cell the hit tests map it to. A selection is a
`PixelOutline` stroked into the cut, since glyphs over a placement blank the
cells they cover. The graph pane hit-tests its bitmap with
`GraphRenderer::nodeShownAt()`, by the cell's document span. `nodeAt()` is
for the cell drawing, whose boxes round outward.

The editor viewport **detaches from the caret on wheel scroll**
(`Editor/EditorScroll`): the caret may leave the screen and the selection
survives; any caret motion — version, line or column change — re-attaches via
the render-time `clampToCaret`, the one choke point every caret move already
crosses.

## Editor core

`Editor/Document` is the text buffer: a byte-offset cursor kept on UTF-8
boundaries, undo/redo, change tracking, per-file indent via `.editorconfig`.

**Indentation is read from the file** (`Editor/IndentModel::detect()`): tabs vs
spaces from the first line that starts with either, and the SIZE from the most
common step between consecutive lines' indents — `    public function` under
`{` says four. Ties take the smaller step, and a file that indents nothing
keeps `Document::TAB_SIZE`. `.editorconfig` overrides it, and an explicit
per-language setting overrides that; `auto` on both means the file. A constant
default is what made the guides lie — one per two columns down a four-space
file, so every block looked twice as deep as it was. The
whole-line verbs keep their mutation, cursor clamping and undo here but delegate
the algorithm to the pure statics in `Editor/LineOperations` — except
`indentSelection` and `dedentSelection`, which track cursor and anchor deltas
*inside* the mutation loop.

Coordinate math (byte ↔ UTF-16 ↔ display columns, offset/position, the
visual-lines tab cache) lives in the internally-constructed
`Editor/PositionMapper`, which delegates to the pure-static `Editor/TextMetrics`.
`clampLine` and `clampCol` stay on `Document` because the mapper calls them
back.

`Editor/MultiCaret` and `Editor/EditorActions` layer multi-cursor and editing
operations. `Widget/CodeEditorWidget` with `Widget/Render/EditorRenderer`
renders the viewport; the caret is spliced in as a zero-width APC marker that
`ScreenWriter` converts to a hardware cursor position.

`Document` is the second-largest class in `src/` and pins no lint threshold,
because its mass is spread over 85 small methods. Correct — but it means the
ratchet gives no signal if it grows. Watch it in review.

**Whole-document swaps go through `Editor/DocumentReplacer`**, which is also
`PluginApi::replaceDocument()`: one undoable edit, caret clamped into the new
text, a full LSP `didChange`, and three silent refusals that *are* the contract —
nothing open, a viewer pane holding the slot, and an identical text (a tool that
changed nothing must not mark the buffer modified). It also tells the truth about
the modified flag: a swap whose text is byte-for-byte what the file holds marks
the document saved and re-stamps it, because otherwise the poller reloads
identical content and flashes "Reloaded" after every format. Size is compared
before content, since a project-wide replace deliberately diverges from disk.

## Remote projects

A remote project is opened like any other, at a local directory: its cache,
`~/.porta/remote/<id>/<name>`. What makes it remote is `.porta/remote.json`,
the marker `Filesystem/ProjectLocation` reads, which holds the server's URL and
never a password. Everything that keys on `$rootDir` — the stores, the buffers,
`ProjectPaths`, `Lsp/Uri` — is untouched, because the root is still a path
here.

**The cache is the server's tree as far as anyone looked.**

- The tree's walk calls `ProjectFilesystem::listed()` for each directory it
  shows. The first time, that lists the directory on the server.
- Every file in the listing lands as an **empty placeholder**. So the tree,
  its change poll, quick-open and the reconciler all work on the cache with no
  remote awareness.
- `BufferService::openFile()` asks `available()` before reading. A placeholder
  is fetched, and the open is asked again from the callback.
- `.porta/remote-index.json` (`RemoteIndex`) records which paths are
  placeholders. A restart never mistakes one for an empty file.

**Changes go through `Filesystem/ChangeQueue`, one at a time, in order.** A
file cannot be uploaded into a directory whose `mkdir` has not landed.

- An upload carries the bytes it was queued with. A later save replaces them
  while it waits, so a burst of saves sends once or twice.
- A rename or delete of the path **seals** the waiting upload: it still sends,
  because the server takes the same steps the cache took, but a later save
  there is a new file's.
- An upload sends the stamp the file was fetched at. The transport refuses
  the write when the server's copy moved, the next save overwrites, and the
  toast says so. Or `takeTheirs()` (Take the Server's Copy,
  `Workbench/ServerCopyTaker`, asked twice) forgets the refused save and
  fetches theirs over it. Offline, the fetch waits: the index still holds the
  old stamp, so the next listing fetches theirs. With no stamp of theirs
  known (a file new here), `RemoteStamp::absent()` is recorded, which no
  listing matches.
- `pending()` counts what is unsent — queued, or refused and kept — and
  `UnsavedChangesGuard` makes quitting and switching ask twice on it. What
  was written here and not sent (`$written`) is kept past the session in
  `.porta/remote-unsent.jsonl` (`Filesystem/UnsentWrites`; a name that is not
  UTF-8 is not, as the index keeps none). So are the moves, removals and
  makes not answered yet (`.porta/remote-unsent-changes.jsonl`,
  `Filesystem/UnsentChanges`), each kept as it is queued and let go as it is
  answered — a removal of a file never sent is not, the server never had it.
  A move of one is kept tagged new, and not asked again while the file is
  still to be sent as new: it goes as new where it is. Sent, its answer lost,
  a copy of ours is left at the old name — nothing lost, nobody's moved.
  Both are JSON lines, a line per change, so a thousand folders made cost a
  thousand lines, not a thousand rewrites of a growing file (a build before
  kept each as one `.json` document: read once, and removed).
  As the next session opens, the queue first **waits** (`ChangeQueue::wait()`:
  nothing is asked of a plugin while the project is built; the wait itself
  is not counted), then each kept
  change is queued again in order, then an upload of each file written and
  still here — not through a link — so a save goes after the move it came
  before, by the name it has after. All are sent from the loop, by the first
  `transport()`; before any listing, which would take the user's bytes for the
  server's. A save goes against the index's stamp, so a copy changed there
  since is a conflict; with none — the index lost, or a file only listed,
  never fetched — only where the server holds nothing: refused, a conflict,
  and saved again it goes; removed instead, what is there is someone's and
  stays till a listing shows it (`RefusedMoves`). Not one unreadable here: kept till a session reads
  it. Nor a copy's stub, which is no one's bytes: a copy of a file never
  fetched is not kept. A make is asked again plainly, as one lost with the
  link is: what the server made of one sent as the session ended is not known.
- A change made before any plugin gives the transport is not let go: the
  queue **holds** it (`ChangeQueue::hold()`), and every change behind it,
  till the first transport resumes it — let go, the server kept what was
  moved or removed, and its next listing put it back. With no plugin for the
  scheme at all, they stay held and pending: a quit asks twice and an
  update's restart waits, as for a refused change — not all of one is kept
  past the session (a copy of a file never fetched).
- Each change is numbered (`Filesystem/ChangeMarks`), and what is asked of
  the server carries the number it was asked at. A listing that answers after
  a change of ours in its folder, or a move of a folder above it, is dropped
  and asked again. Moves and removes are kept as they are queued, so a late
  answer follows the file: a refusal or a conflict is kept under its new
  name, or only said once it went; a fetch is not landed at a name it no
  longer has, nor over a save queued since. One overtaken — or asked again
  after the link was lost, its file moved or gone meanwhile — opens what is
  at that name now; a placeholder moved there is fetched only once nothing
  of ours is queued, else the tab gives up. A listing that finds theirs
  newer does not touch the stamp a save is checked against: it is recorded
  as the fetch lands. A rename or a copy over a file or folder, a remove,
  and a move out of the project drop the uploads there still queued; after
  a rename over or a remove, a late answer about what was there is only
  said (one under a copy lands there: the copy is checked against it). A
  conflict check the link dropped is made again once it is back.
- The poll lists no folder a queued change of ours is going to, or to a
  folder it is in: a folder made or moved here is not on the server yet.
  Listings and the walk are numbered as they are asked
  (`Filesystem/ListingOrder`): the walk lands nothing in a folder whose
  listing was asked after it and has landed, which is newer; nor anything at
  or under what a change of ours was on its way to as the walk was asked —
  the walk is asked again once nothing of ours is queued. A folder the tree
  opens meanwhile is asked for by the next poll, unless it went from here.
- A listing forgets what the index knows in its folder that is gone there
  and here, even unseen (removed outside Porta): a file the user makes later
  at that name is never taken for the server's and taken away.
- A name the index never knew is the user's: where the server has the
  other kind, theirs is refused and said, never taken away — an empty
  folder of theirs goes, with nothing lost. Only with the index lost (read
  back empty, the cache holding something of its own) may a name be a stale
  one of the server's: one that stood here as it was lost, kept in
  `.porta/remote-index-lost.json` until the index learns it, or a listing
  of its folder says the server has it no more — any other was made since,
  and a link is the user's whatever stands there. It is taken as a remote
  project opens, and marked at once with the index written empty: an index
  there, even empty, goes on from its mark; one gone or unreadable is a
  fresh loss. A mark that grows is written before the index (all it said
  and the more, never taken away there); after the index it is made exact —
  `[]` while the index is still empty, none once nothing is stale and the
  index knows something. An index is never written empty past a mark that
  failed, and a fresh loss — an empty cache too — is marked as it opens.
  What a write, make, copy or move makes where nothing stood — its new
  parents too — holds nothing stale, told once it stands.
  The walk lands nothing in a folder not here as it lands; it is asked again
  only for what it held back that a save did not.
- Saves are numbered too. A conflict keeps the number of the last save when
  its warning was first said: only a save after it overwrites, so one made
  before — queued behind the conflict, or sealed by a move — is checked
  against the stamp where the file is now. A copy of a placeholder that lands
  late is not written over a save made there since; that save is checked
  against the copy's stamp.
- A folder moved out of the project goes from the server too, so it is
  refused "not fetched yet" unless a listing of it landed this session and
  wrote all of it — no name it, or the walk since, failed to write — and no
  file in it is a placeholder or behind: a newer copy a listing found, on
  its way, refused or not written (the mark moves with a rename).
- A refused move leaves the server's copy at its old name, and someone else's
  file at the new one. `Filesystem/RefusedMoves` keeps where ours is, and is
  asked as a queued change is **sent**, not as it is queued — one behind a
  move still on its way does not know yet. Moved on, it is sent from its old
  name; removed, nothing is sent, and the old name comes back with a listing;
  moved over, the new name counts as unseen. Once the user moves, saves or
  removes the old name, what the refused move left is only here. It is told by
  the name a change was sent under, once the server said yes. A refused folder
  whose content here and there parted since — one saved, made or deleted in
  it, one saved in the old folder — is not moved on whole: refused and said,
  what is in it moved one by one. A move tried again after the link was lost
  and refused, its source gone there and its target there, was made by the
  first try — unless the target is what it went over, by its stamp, or a folder went over
  one, which no stamp tells; one refused
  at once, when what is at the target has the stamp of what was moved. Both names stay not ours until they were shown: a listing
  landed the file or the folder's content, or lacks the name, or an upload
  landed there — not for a mkdir, which says yes to a folder that is there.
  Until then a folder holding one is neither removed nor moved over, nor is
  the old name, all the server has of what is kept here under the new one:
  refused and said, then shown again as the server has it. While it is
  so, nothing in the old folder is removed, one made or come there since
  neither: no answer tells them apart. A folder back by name only is moved all the same: what it holds goes with it.
  What was known in such a folder before is not shown either: not removed nor
  moved over, though opened it is fetched by its name there, and shown by that.
  The old name of a kept folder made again here may be another folder: the kept
  one is not moved on whole.
  `.porta/remote-refused-moves.json` tells the next session which names are not
  ours till shown — the index, read back, calls the new name ours — saved as a
  change is answered and as a listing lands. Only that: where ours is, is not
  kept on, as the new session lists both names as the server has them, and a
  folder taken for ours still would never be listed. A kill between a move and
  its refusal is not covered. Nor is what else was only here, an edit to what
  was refused too: forgotten with the session, as quitting warns.
- A new file refused because someone has one at its name leaves that one not
  shown, as a refused move does: removed or renamed, only the one here is. Removed
  before any upload of it was answered, its removal is sent only if one landed
  since — told by the server's name, carried by a rename, cleared by a removal and by a
  listing that lacks it.
  The overwrite a conflict's warning allows is of the file at that name: a
  refused move does not take it to the next one.
- A folder new here — the index never knew it, or a make of it was refused —
  is made with `RemoteTransport::mkdirOntoNothing()`, as a save or copy makes
  the folders above it before its upload would: a plain make says yes to a
  folder someone made there since, whose content was never shown. Refused, the
  name is marked as a refused new file is — not removed, moved or moved over
  with the folder here, under the name it was moved to meanwhile too — and the
  folder is listed at once: there, what it holds is shown and the make is done.
  A listing refused too is not said again, and keeps the mark: no answer tells
  a folder one may not read, or a file, from nothing there. The make is kept
  unsent as any refused make, and a save or copy into the folder asks it again,
  onto nothing: made, the mark goes. A make asked again after the link dropped
  is a plain one: the first may have made it.
- A file removed here is removed there with `RemoteTransport::removeUnchanged()`,
  against the stamp the index had for it, so a save someone made since the
  last listing is refused, said, and shown again by the next listing. A
  folder is removed only if each folder at or under it that this session
  listed whole holds what that listing showed — listed again first
  (`Filesystem/ListedContents`): a name never shown, a file changed, or
  one turned into the other refuses it. A file is told by the stamp its last
  listing gave (`RemoteIndex::listedAt()`, in memory, kept only where the
  index holds that stamp, dropped by anything else said of it) — a listing
  against a listing; fetched, saved or moved since, by its size only (a
  server may rename by copying, every time new; an FTP MLSD and its HEAD read times
  otherwise; a size of 0, which an MLSD with no size fact reads, is no
  change). One a listing found newer than what is here, its fetch on its
  way (`ListingOrder::isBehind()`), refuses it whatever its size; once that
  fetch is refused, it is told by size again — a same-size change the
  server will not send is not seen. A pending change
  at or above the folder skips the check: a save queued before a rename
  above counts under the old name. A folder moved in from outside the
  project over one the server has is not waited on: its removal refused,
  what moved in is uploaded beside what is there, a name already there
  refused as new — merged, nothing of theirs lost, and said, as a file
  moved in over one changed there is. Moved out and refused, it stays
  there, and the next listing shows it again. A folder
  whose listing fails is passed only if its own folder's listing shows
  nothing at its name: gone, it holds nothing to keep. Not asked: a folder
  never listed this session, what a listing hides (FTP links and partials,
  SSH set-asides), one with a change of ours in it still to land (a save
  still waiting is dropped, so not counted) or a conflict in it said, and
  a replayed folder removal. Not checked: a file never fetched, whose stamp the index does not
  hold; one with a change of it, or of a folder it is in, still to land,
  whose answer the index will not get now (a save of it still waiting is
  dropped by the removal, so it does not count); one whose conflict was said, removed knowing as a save then
  overwrites; and a removal replayed by the next session.

**A failed call is the link's or the server's — `Filesystem/RemoteLink` asks.**
It lists the project's root. If that fails too, the link is down: the change
waits at the head of the queue, a fetch or listing waits with it, `poll()`
stops asking, and the root is listed again after `Support/Backoff` until it
answers — then everything that waited goes again. If the root lists, the
server refused: the change stays here **unsent**, never overwritten by a
listing or fetch nor removed with its directory, until a save of it lands. A
refused login (`RemoteTransport::refusesLogin()`) waits `LOGIN_PAUSE` instead,
or until the transport calls `retryNow()` — the ftp plugin does once a
password is kept — or the cell's **Reconnect Now**. A conflict is checked
against the server's bytes first: an upload that landed and lost its answer
with the link is adopted, not reported.

**The whole tree is walked once a session.** The first poll after the tree's
own listings asks the transport's optional `walk()` for every entry. Like
`FileIndex`, it skips `vendor/`, `node_modules/` and `.git/`. The entries land
as placeholders `WALK_CHUNK` per loop turn, then `FileIndex::refresh()`, so
go-to-file finds an unexpanded file. `RemoteIndex` saves on request, not per
entry, or the walk would be quadratic.

**Search runs on the server where it can.** `ProjectSearch` hands its `grep`
argv to `RemoteFilesystem::remoteCommand()`. ssh wraps it to run in the
project's directory there; FTP cannot, and the grep runs on the cache. A hit
can be in a file never fetched, so Replace All fetches those first
(`ProjectSearchController::fetchedForReplace()`) and runs once the last one
lands; replacing over the empty placeholder would skip them in silence.

**An open that waits for a fetch shows a stand-in.** Every navigation calls
`openFile()` and then `jumpTo()`. `BufferService::openWhenFetched()` puts a
blank 50,000-line document in the editor, as `showBuffer()` does for a pane,
so the jump cannot move the caret of the file in front. The line it lands on
is carried to the file when it opens.

**What the user cannot see otherwise is on the status bar.** `RemoteFilesystem`
is a `StatusSegment`: `⇅ host`, `⌁` while the link is down, plus `⇡N` while N
changes are unsent, highlighted while down, while anything is refused and
kept, and after a refused read until the server next answers yes.

**Plugins activate after the tree is first built.** So `listed()` with no
transport yet remembers the directory, and `Ide::run()` defers one `poll()` that
lists it. After that, `poll()` runs on a `POLL_SECONDS` timer. It re-lists the
directories of open buffers, and the rest in turn in the slots they leave; when
they would take them all, every other poll still leaves one (`ListingOrder::poll()`).
A folder the server refused is asked again `RETRY_POLLS` polls later (about half
a minute, longer while a poll waits for the last round's answers), twice as long after
each refusal in a row with the same reason, up to sixteen times (`RETRY_DOUBLINGS`,
some eight minutes); its card is said the first time, the status cell each time. A
listing of it, another reason, or the folder made, moved or taken away here starts the
count again. Shown in the tree or not — expanding it again does not ask sooner; gone
from here, it is let go. One its
folder's listing no longer names, kept here for what the user put in it, is not asked
at all, nor anything under it, till a listing of its folder names it again. A fetched file
whose stamp moved is fetched again, and the ordinary reconciler reloads it or
flags it as changed under the edit.

**What runs the project here is refused.** The cache holds what was opened, not
the project:

- `Ide` boots with `LspMode::Disabled`.
- `Filesystem/LocalOnly` gates Run, terminals and the debugger.
- `AbstractToolPlugin::acquire()` refuses the analysers and formatters.

**Transports are plugins'.**

- A `RemoteProjectPlugin` answers `remoteTransport(RemoteSpec)`, and
  `Plugin/Runtime/PluginRemoteTransports` asks each active one in load order.
- `ssh` drives `ssh` with a shared ControlMaster connection, running POSIX
  `sh` scripts on the server. Keepalives retire a connection that died with
  the network; an upload checks its byte count before it replaces the file.
- `ftp` drives `curl` against MLSD/MDTM, keeping the password in a 0600 netrc,
  two connections at a time (`CommandTransport::runAtMost()`), giving up on
  a transfer that stalls.
- `porta ssh` and `porta ftp` are `Plugin/Api/OpenRemoteCommand`. They answer
  what needs a terminal, prepare the cache and open Porta on it.
  **File → Open Remote Project…** (`ProjectSwitcher::openRemote()`) does the
  same from inside.

**Never stat a URL.** `is_dir('ftp://…')` and `is_dir('http://…')` are PHP's
own network clients, so the switcher treats anything with `://` as a server's
before any filesystem call touches it.

## The editor slot and live previews

The editor body is breadcrumbs, the find bar, then ONE content slot, and
`Workbench/EditorSlot` fills it with the code editor, a pane (a viewer tab's,
or a preview shown alone), or `Layout/PreviewSplit`: the editor with a preview
pane beside it. `BufferService::showBuffer()` decides which from the buffer.
A buffer with a `paneId` is a viewer tab. A text buffer with a `previewId` is
arranged by its `PreviewMode`: Editor, Split or Preview.

- **A previewed buffer is a text buffer in every arrangement.** It is saved,
  synced with the language server and reloaded from disk like any other file.
  Preview detaches the editor the way a viewer tab does, so the editor-hosted
  modals (the pickers, the unsaved-changes list) switch the tab back to Split
  before they open (`BufferService::revealEditor()`).
- **A flank.** A pane whose `flank()` answers is seated in two nested splits —
  `flanked` (flank and editor | pane) holding `flank` (flank | editor) — with a
  divider and a kept share each (`flankedSplitPercent`, `flankSplitPercent`).
  The routers press and scroll whichever of `EditorLayoutPanes::shownPanes()`
  is under the pointer, a drag stays with the pane it was pressed on, and a
  narrowing area gives up the flank (`NarrowSplit::RestAlone`) before the pane.
- **Routing.** A preview claim (`PreviewRoutes`: plugins first, then core's
  markdown) is asked before the viewer claims, and only for a file under the
  2 MB text cap, so a viewer still takes a file too large to edit.
- **The feed.** `Editor/PreviewFeeder` hands the pane the document's text when
  the tab comes on screen, and again 0.15 s after the version last moved,
  watched from the frame hook.
- **Focus.** `EditorArea::widget()` answers with whichever half has the keys,
  `entry()` with where they land on a fresh open, `visiblePane()` with what the
  routers hit-test, and `members()` with the focus ring's stops.
- **The markdown page.** `Widget/MarkdownPageWidget` is the documentation's
  page — navigation bar, links, history, find — and both the help browser and
  the markdown preview extend it. They differ in their tree (the docs — plus
  every installed plugin's own `docs/`, via `setMoreRoots()` — and the project)
  and in what a link to another page does, which is the handler's:
  `Help/HelpViewerActions` renders it in place, `Help/MarkdownPreviewActions`
  opens that file's tab.
- **Parse, then lay out.** `Markdown/MarkdownParser` is a CommonMark 0.31.2
  parser with GitHub's extensions (tables, task items, strikethrough, bare
  links, footnotes, alerts, emoji), held to every spec example by
  `tests/Unit/Markdown/SpecTest`. Every node carries the `SourceRange` of
  bytes it was written in; a paragraph's text is a `MappedText`, so an inline
  node's range survives quote markers, indentation and partly consumed tabs.
  `Help/MarkdownRenderer` parses once per text and lays the tree out per width
  (`Help/Layout/`): `BlockLayout` and `ContainerLayout` for blocks,
  `InlineFragments` and `Wrapper` for runs, `CodeLayout` (fence colours,
  memoised across widths), `TableLayout`, `HtmlBlockLayout` with
  `DetailsLayout` (a `<details>` regathered from the sibling blocks CommonMark
  cuts it into), and `ImageLayout` (a local PNG to kitty, sized from its
  header). The result, `RenderedDoc`, holds the lines, the link spans, each
  line's `origins`, each cell's source bytes (`cells`) and the anchors.
- **Click-to-source is exact.** A click away from a link asks
  `RenderedDoc::sourcePointAt()` for the (line, byte column) drawn under the
  pointer — the very byte inside text drawn as written, the block's first line
  elsewhere. This per-cell map is the seam a WYSIWYG mode will edit through.
- **Links route by target; page actions by group.** `#anchor` scrolls to a
  heading or a footnote; `page.md#anchor` opens the page and scrolls once it is
  laid out. A task's box and a `<details>` summary are action groups
  (`RenderedDoc::isAction()`), so a link an author writes to look like one is
  only ever a link: `details:<n>` opens or closes the n-th section in source
  order (the reader's view, never the text, kept across edits above it);
  `task:<start>-<end>` asks the page to tick a task — the preview
  dispatches `SourceEditRequested`, which `Editor/SourceEdits` applies as one
  undoable edit only while the bytes still read what the page drew; the help
  browser's pages are read-only and ignore it.
- **Click-to-source, for every preview**, goes through the pane's tab handler:
  `ViewerTabHandler::revealSource($line, $byteCol)`, answered by
  `Editor/SourceReveal` (the caret there, the text given the keys when it is
  on screen, nothing for a viewer tab). Each pane finds its own position: the
  markdown page in the text it holds, the graph pane where the DOT first
  names the clicked node (`GraphViewer\Graph\DotSource`), the image pane the
  tag of the topmost SVG shape whose box holds the point (`ImageViewer\SvgHitTest`).
  The way back is `EditorPaneWidget::followSource()`, which `PreviewFeeder`
  calls from its frame hook when the caret reaches another line: the markdown
  page scrolls to the block, the graph selects the node written nearest the
  caret (`DotSource::nodeAt()`).
- **Sizing.** The two sides are FLEX WEIGHTS, never a width: a `flex: 0` side
  is measured by rendering it, which for the editor means twice a frame. The
  share persists as `previewSplitPercent`; below 41 columns the preview steps
  aside.

## Input routing

`Input/MouseRouter` maps every SGR mouse event to the pane under the pointer and
owns cross-event drag and click state. **Its `route()` guard order is
behaviour** — active drags run first, then the panes front-to-back — and the
class docblock documents it.

Hit-testing uses the renderer's per-widget rects via `Input/HitTester`, whose
`contains()` is the shared pointer-in-rect predicate.

**Half rows.** On a roomy screen a list's blank gap holds the halves of the
rows beside it, and a workspace rule the outer half of a tab strip's or the
settings nav's edge row (`RowBleed`, `RuleHalves`), so a pointer there is over
whichever item that half is drawn for. The edge rows' bar halves are the bars':
the upper half of the row under the menu bar is the menu bar's, the lower half
of the one over the status bar the status bar's. `Input/PixelPointer` asks the terminal
for pixel reports — DECRQM for mode 1016 and `CSI 16 t` for the cell size,
deferred with the graphics probe, its listener at priority 2100 so it reads the
size reply the graphics probe swallows — and turns the mode on only once both
have answered: a terminal that ignored it would go on sending cells, read as
pixels. A new terminal size asks for the cell size again (a font zoom changes
both). Modes 1006 and 1016 are one setting in the terminal, the encoding: the
`TerminalStateRefresher`'s blind `?1006h` turned pixel reports back into cells,
read as pixels, and every click after it landed on the menu bar — so its
re-assert ends with `PixelPointer::reassert()`, and anything else that
re-enables the mouse modes has to as well. `InputDispatcher` then hands every report to `Input/HalfRows`, which
converts it to cells and, where the half lies in a gap or beside an edge row,
moves the event's row to the item's — before `route()`, so no router or widget
changed. Cell reports, a compact screen and `PORTA_PIXEL_MOUSE=off` keep whole
rows: a gap is then no item. Only the open view's widgets count; a closed one
keeps its last rect, over whatever is drawn now. And nothing moves under a
floating surface other than the open view's window — a menu over the tree's
gaps lost every item on one to the row beside it.

Satellites carry the parts that need no drag state: `WheelRouter` (all wheel
routing), `ContextMenuRouter` (all right-click routing), `HoverRouter`,
`ClickCounter`, `ZoomGesture`, `ModalWindowRouter`. The per-view ones live with
their views — the git plugin's `GitMouseRouter`, `Settings\SettingsMouseRouter` — because the
view carries them: `ContributedView::pointer()` is what `ViewRegistry::register()`
wires into `ViewPointers`, so a view and its pointer arrive together or not at
all.

Named zone rows share `Ui/ClickZones` — `clear`, `add(name, start, end)`,
`at(col)`, half-open, first match wins, which the help header's overlapping
padded zones rely on. Five other zone lists are deliberately not converted:
non-string payloads and positional lookups would launder worse than the loops
they keep.

**A trackpad pinch cannot reach a terminal program.** macOS delivers it as an
NSEvent magnify gesture and the terminal keeps it; no mouse protocol encodes a
magnification. What a trackpad *does* send is Ctrl+two-finger-scroll as ordinary
wheel notches, so that is the pinch: `Input/ZoomGesture` reads the gap between
notches — a 0.1s window, an order of magnitude above trackpad spacing and
comfortably below a repeated wheel click — and a continuation asks for a factor
while an isolated notch steps the ladder. The opening notch of a gesture is
necessarily a rung, since nothing can know a burst has begun until its second
notch.

## View windows

Settings, Git, Review and the docs open in **the view window**: a framed,
movable, resizable window over the editor layout, which stays mounted and
dimmed behind it. It opens centred at 80% of the workspace — the whole height
when 80% would be under 27 rows, the Git view's commit form and a list beside
it — and only one view is open at a time.

`Workbench/View/ViewRegistry` keys `ContributedView`s by a **string id the view
supplies**. It was an enum, and the enum was the reason a view had to be known
at compile time — adding one meant editing `WorkspaceView`, which a plugin
cannot do. Everything that ranged over `WorkspaceView::cases()` now ranges over
what has registered.

`hostsWindow()` moved onto the interface for the same reason, and Welcome is
what proves the distinction is real: it is *active* without being a view window
— it draws its own floating surface — so `isAnyOpen()` counts only window views.
`title()` is the window's title-bar text.

**The region is a live widget tree, drawn floating.** A view's region (sidebar,
separator, content) holds focusable widgets with carets, clickable panes and a
draggable divider, so it cannot be drawn off-tree as the Welcome card list is:
a detached widget has no context (no theme, no focus, no render requests) and
no rect (no hit-test). It stays attached, in a host the frame never lays out —
`WorkspaceLayout::$windowFrame`, inside a `hidden` container the renderer drops
before layout — and `Overlay/Presenter/ViewWindowPresenter` renders it before
each frame through the tree renderer itself. Between frames the renderer's
position stack rests at the screen origin, and the frame container is padded
to the window's inner origin, so every widget records its rect at the cells it
is seen at: the views' pointer routers, the divider drag and the select lists
hit-test it unchanged. The padding is cut off, the rows framed, and delivered
to the window slot. `PaneSegmenter` skips the hidden host; under RTL the
window publishes one floating region for its box and one per pane, so each
pane mirrors within its own cells.

A view's sidebar percentage is a share of the **window's** inner width:
`LayoutController::fitViewSidebar()` re-takes it whenever the window opens or
its width changes.

A view carries everything it needs to be driven:

- **`pointer()`** — its `ViewPointer`, or null when it has no panes to click.
  `ViewRegistry::register()` wires it, so a view and its pointer arrive together
  or not at all. Three services used to carry `#[AsEager]` purely to register
  themselves.
- **`contextMenus()`** — its `ViewMenuSource`, on the same terms.
- **`focusTarget()`/`cycleFocus()`** — its own focus ring. Welcome's
  `cycleFocus` returns **false**, so `FocusCoordinator` falls through to the
  editor ring while the dispatcher's modal branch swallows keys.

`Workbench/View/ViewHost` opens a view's region in `ViewWindow` and gives the
workspace back, once for every view. `Layout/ViewRegions` mints the region: a compiled slot cannot reach a view core
does not know at build time, and the container is built before any plugin PHP
runs. A region whose content opens on a toolbar calls
`ViewRegion::flushContentTop()`: `ViewWindowPresenter` then renders the content
from the window's padding row, right under the title bar, and the sidebar and
separator keep that row as a top inset. The review view's diff pane calls it.
A toolbar across the whole view goes in `ViewRegion::header()` instead: a row
above the sidebar, separator and content that takes the padding row itself, so
the panes start under it with no inset. Git's toolbar is the one there. A
control in either drops its list through `ViewHost::openMenu()`, which is the
context menu opened by a left press.
More columns inside the content come from `ViewRegion::split($key)`: a
`Layout/PaneSplit` (the same flex-weight split the editor's preview uses)
whose divider `LayoutController` arms, drags, nudges with Shift+F11/F12 and
persists as `viewSplitPercent["{view}:{key}"]`, and whose `│` `FrameJoins`
joins to the rules it meets. Too narrow for both sides, a view's split stacks
its columns into rows (`NarrowSplit::Stacked`) and says so through `onNarrow()`;
`leadColumns()` gives the lead column's width before the frame lays it out,
for a header that lines up with it. Git's History is the caller.

A plugin registers one with `PluginApi::registerView($id, $factory)`. The
factory runs after plugins commit, with the seven-member `ViewServices`; its
region is minted before the call, so it can fill both panes immediately. The
git view is the proof that this carries a real one — see
`docs/internals/decisions.md`.

**A contributed view arrives and leaves live.** `ViewRegistrar::registerFor()`
builds one plugin's views on enable and `forget()` retracts them on disable, so
the factory runs once per *activation* rather than once per process. Retraction
closes an open view first (its window closes, and the view gets to cancel its
own timers), then un-mints the region — the next enable
mints fresh containers, because reusing one would hand the new view the dead
one's children. `LayoutController::forgetView()` drops the cached
`SidebarResizeState` at the same moment, or a later drag would resize widgets
that are no longer on screen. The layout recompile after a live build mirrors
Ide's boot tail exactly: `applyDirection()` then `applyLayout()`, in that
order, because the arrangement has to mount the region before a persisted width
can be applied to it. See `docs/internals/plugin-system.md` for why that runs
from an event listener rather than a direct call.

## Floating surfaces

Every modal floats over the whole workspace on one per-pane span path: spans
pushed through `setModalOverlay` plus a backdrop dim, presented by
`BidiTui::onBeforeFrame` hooks. The Welcome modal, Find in Files, and the
pickers (the centered list overlay, Search Everywhere, the mini prompt) all use
it; the view window has a slot of its own below them (`setWindowOverlay`, its
own dim), so a picker or a menu opened over a window floats above it.

**Every floating window is one kind of window.** `Overlay/State/WindowFrame` is
the single move-and-resize state machine: the title bar moves a box, every
edge and corner but the title bar's own edge resizes it, the handle under the
pointer draws heavy, and `place()` clamps the box into the workspace. Each
window asks it once per layout for its box — the content decides the default
size (80%, centred, for a view window, or its whole height when that is under
27 rows; the content's, a third down, for the others) — and hit-tests through `ModalBox::zoneAt()`. A press on the close
button or beside the window closes it, and Esc does; the bars do not spell Esc
out. The close button is the platform's (`Overlay/State/WindowControls`): a red
`(✖)` leading the title bar on macOS, with the title centred, and a `[✖]`
ending it elsewhere; under the pointer it darkens.
`Input/ModalWindowRouter` answers for the Welcome modal and the view window's
frame; the pickers and Find in Files answer through `OverlayHost` and the
editor's `continueWindowDrag()`.

`Overlay/` is organised by a strict three-tier rule, and a new floating feature
lands one class in each:

- **`State/`** — the mutable per-surface model (open, selection, query). Never
  returns `string[]`.
- **`Presenter/`** — the eagerly-resolved per-frame span producer. All six
  share `OverlayDelivery`: pane-union bounds with the pre-first-frame retry, the
  per-pane slice loop for the span slots, and the clear sweep. Every surface
  lands on the editor layout's panes, which stay mounted under a view window.
- **`Region/`** — pure geometry and hit-test value objects.

Each presenter keeps its own gate, state source and clear-once guard. **That
guard is the invariant that lets five writers share the span slots without
clobbering each other — do not centralise it.**

The slots composite bottom to top: the view window (with its own dim), modal
(with the backdrop dim), toast, **tooltip**, menu. The tooltip is the fifth surface: `State/TooltipCenter`
(the dwell, keyed on the element and not the pointer), `Presenter/TooltipPresenter`
(no shadow — it sits flush against what it explains) and
`Region/TooltipPlacement` (below, above, right, left, first with room).
`Input/TooltipRouter` asks whatever owns the cell under the pointer, in
`HoverRouter`'s order, through `Ui/TooltipProvider`; an open view's region is
walked for providers, so a plugin pane answers without registering. Any
non-move input dismisses the card in `InputDispatcher`, and the frame after a
resize asks again at the pointer's last cell, since a resting pointer sends
no move. A card that is more than plain words carries a
`Ui/TooltipBody` (lines that keep their own role and lead, since a wrapped
styled string would bleed one line's colour onto the next). A card whose
answer arrives later, like a problem's fix from `Lsp/QuickFixProbe`, is
replaced in place with `TooltipCenter::refresh()`, and only while its key
is still the one shown or pending.

**A mirrored frame keeps its floating surfaces on a layer of their own.** Left
to right, a surface is composited into the panes it floats over. Right to left
that loses text: the frame is reordered after it is composed, a surface is
mirrored across the whole row, and a pane only within its own span, so the pane
text under the surface's LOGICAL columns was gone once the surface moved. An
open File menu blanked the left third of the editor. Under an RTL locale,
`OverlayDelivery` and `MenuOverlayController` push their spans to
`Overlay/State/FloatingLayer` (screen coordinates, blank canvas) and give the
panes only the backdrop dim. `PaneReorder::reorderRow()` reorders panes that
have lost nothing, then stamps each region from the canvas row. A layer
setter reports whether its slot changed, and the caller asks for the frame that a
pane would have asked for by invalidating itself.

**Every shadow falls bottom-right on screen, mirrored or not.** A mirrored
surface casts its shadow to the LEFT before the flip (`ModalShadow::spans()`
told the surface is shown `Rtl`). `DropdownRegion::shadowClamped()` claims cell
for cell: the top row the box alone (`firstRow`), the rows below it box plus
side column, the band row the band alone (`lastRow`). A rectangle claimed cells
no surface paints, and the canvas stamped them blank. A verbatim box (Find in
Files, `'ltr' => true`) is never flipped, casts right, and moves as one block:
its narrower rows carry their `box` so each keeps its place in it.
`OverlayDelivery::shown()` says how a box is shown. `IdeShadowTest` checks each
surface in both locales; `IdeRtlLocaleTest::testAnOpenMenuHidesOnlyWhatItCovers`
checks the text beside an open menu.

**The stateless render tier stays in `Widget/Render/`** (`ModalFrame`,
`PopupFrame`, `ModalShadow`, `OverlayCompositor`, the menu overlay helpers,
`ToastCard`). It returns `string[]` bearing the `$innerWidth + CHROME_COLS`
invariant and is cross-cutting — the editor renders there too — so it is not
overlay-owned. Do not collapse it into `Overlay/`.

`OverlayHost` owns picker state, layout and hit-testing in screen space, and a
`WindowFrame` per picker. Opening any floating surface closes the others.
Pickers move and resize as every window does, and the open modal owns the
caret. That precedence has one spelling:
`topmostSurface()` — prompt, then search, then list — and its click, hover and
move dispatchers. `moveSelection` skips the prompt, which has no selection, so a
wheel with both open moves the list.

A picker behaves like a dialog with a combobox:
- **Clicks.** A click inside the box that lands on no item (a header, the field,
  the frame) is swallowed. Only the close button and a click outside dismiss;
  the title bar moves the box and its edges resize it.
- **Fields.** Every field and prompt takes `TextField::editKey()`: ←/→,
  Home/End, Delete and Ctrl+W, the settings form's caret keys.
- **Lists.** PgUp/PgDn move a box's worth of rows and stop at the ends, and Tab
  and Shift+Tab walk Search Everywhere's categories.
- **Filter.** The list overlay's filter field shows from the start, with a
  placeholder.
- **Size.** Both boxes take their width from the whole list
  (`SearchModalState::$widest`, the unfiltered items). They are placed as if
  as tall as the whole list (`$tallest`), so the top stays put and the box
  shrinks from the bottom as the query narrows. Nothing re-centres, and no
  blank rows stand in for the missing ones. A resize sets that width and that
  tallest height; the prompt is one field tall whatever a resize asks.
- **Streaming.** Rows for the query already answered keep the selected hit
  wherever it moved (`rowsFor`), and a new query selects its best match.
- **Pending sources.** An async category not yet answered shows its header over
  a `◌ Searching…` note (`SearchRow::note`). Selection lands only on `isHit()`
  rows.
- **Shapes.** Every state has a shape that survives monochrome:
  - the selected row's `▌` in column 0;
  - a category as a legend set into the tee that opens its section,
    `├─ Files ──┤` (`ModalFrame::wrapSections`' `$legends`): each takes the row
    its header did, and one that opens the list names the query's own tee;
  - the query's matched characters bold and underlined (`MatchMarks` over
    `FuzzyMatcher::positions()`, computed at render time, so no source
    carries positions);
  - the grow row led by `…`.
- **Clipped lists.** A clipped list shows `▲`/`▼` in its frame's padding rows,
  and each cue pages the list when clicked (`OverlayHost::edgeCue`). The
  selected row's place, `3/40`, sits in the bottom border (`ListOverflow`,
  through `ModalFrame::wrap`).
- **RTL.** The picker regions are bidi (`ltr: false`), so title, legends and row
  layout mirror. Each row's label–hint gap is a right-to-left mark under RTL,
  which ends the label's Latin run. Without it a Latin label, its spaces and its
  hint resolve into one run that never mirrors.
- **Disabled commands.** A palette command whose `when` is false comes through
  `paletteCommands()` as `enabled: false`: it is drawn dim and struck through,
  and picking it does nothing.

The menu dropdowns and the context menu wear the tighter `PopupFrame`
border-only language, with item-run hit-testing where the border swallows and
outside dismisses.

The editor's caret popups are composited into the editor pane:
- **Completion list** (`EditorRenderer::completionPopup`). Heavy-framed, since
  it holds the keys. It returns a `CompletionBox` with its frame and docblock
  rectangles, so a click there is swallowed.
- **Signature hint, doc popup and completion note** (`CaretPopupRenderer`).
  Their state is `CaretPopups`, one holder because the widget pins
  `too-many-properties`, plus `EditorCompletion::note()`.

The completion list and the doc popup share one placement rule: the side that
fits, else the roomier side cut to its room, never the caret row. The
signature hint is drawn last and takes whichever side (`CaretSide`) the other
caret popups left free.

A gutter click goes through `Input/GutterClickRouter`: the fold column folds,
and a change mark runs `git_show_change` when a plugin provides it. Anything
else toggles a breakpoint.

Every title and item has an access
letter, worked out per render from the translated labels by
`Workbench/Menu/Mnemonics` (word-initials dealt first, then a matching for
whatever the deal left out) and underlined where it survived truncation. F10
arms the bar (`MenuBarWidget::arm()`): `isOpen()` is "the bar has the keys",
`isDropdownShown()` "a menu is showing", and the pointer routes and the
overlay read the latter. Hidden titles are reached through the `…`, which is a
title of its own. A select's list takes letters as type-ahead instead. An open
menu holds the keys, so
both menus wear the heavy frame, separators as `┣━┫` tees, and the open bar
title swaps its padding for the frame's rails (`┃File┃`, same width, in the
frame's tint). The dropdown's top border is left open under that title
(`PopupFrame::topOpenAt()`, fed by `MenuBarWidget::openTitle()`), so the rails
run on into the box — `┃    ┗━┓`, or `┏━┛    ┗━┓` where the screen edge pushed
the box left — and it closes only for a menu dropped from the `…`. The box
fits the screen both ways: a row too narrow for its label and its shortcut
drops the shortcut, never cutting the label first, and a menu taller than the
panes shows a window of its items that follows the selection
(`MenuBarWidget::dropdownScroll()`), `▲`/`▼` in the border where more run on;
`DropdownRegion::$first` maps a clicked row back to the item it shows. The
context menu and a select's list do the same, on whichever side of their
anchor fits — or, when neither does, the roomier one; both widgets ask
`MenuPanel::window()` for the next window. A
resize under an open menu lays it out again on the next frame tick
(`MenuOverlayController::followResize()`); that needs `PaneBounds::union()` to
ignore rects the renderer kept from a larger screen — a detached pane's, or a
zero-row edge rule's — which it does by skipping detached panes and clipping
the rest to the root's rect. A
disabled item is faint, dim and struck through on its label; neither it nor a
separator takes the row highlight, which is an underline under monochrome and
made a disabled item look hovered.

The rules for how controls, toasts, rules, tab strips, the status bar, list
selection and a floating box's width LOOK are on their own page:
[How Porta looks](ui-style.md).

## The bottom dock

The terminal panel, the debug panel and the list tools share one dock above the
status bar, coordinated by `Workbench/Dock/BottomDock`, which also owns
`ResultsPanelMode` routing and the shared focus-return choreography.

All three extend `Widget/DockPanelWidget` (itself an `OverlayWidget`), which is
why `visiblePanel()` returns one type instead of a three-way union. It declares
`statusText()`, `setVisibleRows()` and the two verbs that genuinely differ:
`wheelBy(int $rows)` — the terminal scrolls its **scrollback**, so wheel-up goes
into history and the sign flips, while the two lists `scrollBy` — and
`clickRow(int $row)`, a no-op on the terminal, whose body clicks only refocus.
Those two retired the `instanceof` downcasts in `MouseRouter`.

It is a **class, not an interface**, deliberately: `FocusRing` and `PaneResizer`
compare the panel against the focused widget, and the router hands it to
`setFocus()` and the hit-tester, all of which need an `AbstractWidget`.

`wheelBy` is not named `scrollBy` precisely because the terminal inverts
direction. Sharing the name would make two opposite meanings look
interchangeable.

**Every list tool lives as a tab in the `DockToolTabs` model** — the model, not
the widget, is the source of truth. The single `ResultsPanelWidget` displays
exactly one tab, and tool tabs coexist: each Find-in-Project query, Problems,
TODO, each Usages list, the logs, Local History — one strip tab apiece, closed
only by its ✖.

**Bookmarks** (`F11` to toggle, `Alt+2` to list) is a tab like any other, and is
the one core tool whose rows outlive their buffers. `Editor\Bookmarks` owns the
marks — not the buffer, because closing a file must not silently discard them —
`History\BookmarkStore` persists them to `.porta/bookmarks.json`, and
`Editor\BookmarkRows` reads each row's text from the open buffer when there is
one and **from disk otherwise**: a list of bare line numbers would be no help at
all. Toggling refreshes a *standing* Bookmarks tab in place and never opens one,
so marking a line cannot throw a panel over what you are reading. The gutter is
painted only through `Editor\BookmarkDecorations::apply()`, the same applier the
buffer switch uses, so it can be painted one way only.

**Recent Locations** (`Alt+5`) lists `Editor\JumpHistory` — the places every
navigation verb pushed before moving the caret, most recent first, consecutive
repeats collapsed. Navigate-back pops that same stack; showing the list does
not, which is the point. Both it and Bookmarks read their row text through
`Editor\LineTextReader`, which answers from the open buffer (in either path
spelling) and falls back to disk.

**The Structure tab follows the caret** (`Editor\StructureFollowsCaret`, a frame
hook, so `#[AsEager]`): its selection moves to the symbol enclosing the caret as
you type. No language-server round trip — the tab's rows already carry each
symbol's line and arrive in document order, so the enclosing symbol is the last
row at or above the caret. It runs only while that tab is the one ON DISPLAY,
which is what `BottomDock::displayedRows()` is for: a parked tab's selection
lives in a frozen `ResultsViewState`, not in the shared widget, so following it
would write into whichever tool is actually visible.

Instance identity is (mode, title). A plugin's contributed tab carries a **null**
mode rather than a new enum case, because `findByMode()` returns the *first* tab
in a mode, so a shared case would let a core caller clobber a contributed tab
while a null can never equal an enum case.

Switching tabs preserves rows, title, searching and the per-tab view state —
filter text, grouping, collapse, context and selection ride each tab as a frozen
`ResultsViewState`, identity-keyed so a live refresh of a *parked* tab cannot
dislocate them. Async completions write into their captured tab and reach the
widget only through `refreshIfBound`, so a late grep can never clobber the tool
on display.

`Widget/OverlayWidget` carries the panels' two axes: `isOpen()` (alive) versus
`isVisible()` (open and revealed). At most one panel renders; `Esc` is
`dismiss()`, and everything stays alive.

## Commands and keybindings

Single-sourced. `Config/ActionCatalog` is the descriptor table for core's
rebindable actions; `Config/ActionRegistry` is the whole set — the catalog
composed with what plugins declare, arriving through the consumer-owned
`Config/RebindableActionSource`, so `Porta\Config` imports nothing from
`Porta\Plugin`.

The union is **core-wins in both senses**, label and position, and
`registerActions()` refuses a catalog id outright — so a plugin can neither
relabel `save` nor reorder the keymap page's first rows.

Consume the **registry** wherever the question is "what can the user rebind";
the catalog stays the right constant for core's own tables.

`IdeConfig::load()` does not check whether a keymap id exists: it parses
`.porta.json` before the container, let alone the plugins, so it judges *shape*
only. Membership is asked once, in `KeybindingsFactory::create()`, which drops
unknown ids and reports each one time.

The keymap page resolves each row's key in three tiers — editor, then the
registered panes in registration order, then the IDE map — because a pane's
actions are bound on the pane and nowhere else.

`Config/CommandRegistry` holds IDE-level commands (id → handler, key-bound?,
in-palette?), and `Workbench/Menu/MenuModel` builds the menu bar and context
menus from these. **Don't hand-maintain parallel keybinding, palette and menu
lists — extend the catalog and registry.**

A `when` closure gates **key dispatch only**: a false `when` lets the key fall
through to the focused widget, while the palette and menus still run the
handler, which must self-guard. To remove a verb from all three, don't register
it.

## Syntax highlighting

Pluggable, and the engine is not privileged. `Highlight/CodeHighlighter` is
per-buffer and owns the caching, document-version bookkeeping, the 512 KB cap,
the line-count guard and the per-line SGR re-open. Behind it is a
`SyntaxHighlightProvider`: `id()`, `supports(language)`, `highlight(request,
sink)`.

**The seam sits below the version-cache check**, so a backend runs once per
document *version*, not once per frame. Wire it above and cursor blink invokes
third-party code. A test pins this. Don't move it.

**One delivery path for sync and async.** A synchronous backend calls
`$sink->deliver()` before returning; an asynchronous one delivers later. Core
tells them apart by whether the cache moved, so there is a single state machine.
`deliver()` drops anything whose version isn't the in-flight one, which covers
stale, abandoned and unsolicited answers.

**Async is paint-then-refine**: paint the previous cache, then repaint on
delivery. Delivery both invalidates the widget *and* requests a frame — widgets
memoise rendered lines, so `requestRender()` alone repaints from a stale cache.
Three faults (throw, mangled line count, timeout) drop the backend to plain for
that buffer.

The incremental splice is synchronous-only: it re-highlights one line inside the
frame, which an async backend cannot do, and splicing two engines' colours into
one cache is incoherent.

Resolution: configured id, then the first claiming plugin in load order, then
`PlainTextHighlightProvider`. **There is no built-in engine in that chain** —
Tempest is a bundled plugin. Plain is constructed, never resolved, so it cannot
be removed. Loose fragments (diff hunks, the empty-editor placeholder) bypass
the registry entirely: they are non-contiguous lines from different files under a
reused version counter.

`Support/LanguageMap` is the single source of truth for "what language is this
file?", with **two columns** — the highlighting grammar name and the LSP
`languageId` — which deliberately differ (`tsconfig.json` is `jsonc`, but LSP
must hear `json`). A file with no entry resolves to null and **no backend is
ever asked**, which is why languages with no built-in grammar are still named
there.

## LSP

`Lsp/LspSessionPool` routes traffic to per-language sessions started lazily on
the first `didOpen` of a matching file. Sessions are keyed by command **plus
`initializationOptions`**, so JS and TS share one server process, while the same
argv under different options (a config override colliding with a plugin entry)
launches separately rather than reusing whichever started first. An LSP-provider
plugin supplies options via `registerLanguageServer()`'s optional closure,
re-resolved on every (re)configure, and `LspClient` sends them in the
`initialize` request; the config/env/`--lsp` override layers never carry any.
A failed start evicts the session slot so the next `didOpen` relaunches. A
**death** of a server that was up — EOF, a write that cannot land, an
`initialize` unanswered in 30 s — relaunches it after `Support/Backoff` and
re-sends `didOpen` for every file it had open, as they are now; its
diagnostics and `$/progress` (tokens kept per server) are cleared with it.
Both count against three failures per signature, then the failure is sticky
until a reconfigure and said once; only a server up for `STABLE` seconds
earns a fresh budget, so one that falls over at its first file stops.

**Nothing waits on a server forever.** `LspClient` fails every pending
callback, and runs every `whenReady` action, on the next tick after a stop
or death, so their requests fail too; a request unanswered in 30 s fails and
is `$/cancelRequest`ed. A session with no client answers the same way. A
stopped server is sent `shutdown` and `exit` and given `EXIT_WITHIN` (1 s) to
go on its own — saving its index — before it is terminated, then killed
`ProcessReaper::GRACE` later if it ignores that. `reconfigure()` no-ops on an identical
resolved map, so a provider-plugin setting the servers never see does not cost
every language its warm session.

**A message without params has no `params` member.** JSON-RPC allows an object,
an array, or nothing; `null` is none of those, and symfony-lsp answers it with
-32600 — it rejected the `shutdown` and `exit` this client used to send that
way, so it was terminated rather than shut down. An error reply nothing waits
for (a rejected message comes back with `id: null`) is logged to the LSP log
rather than dropped.

**A server hears what changed on disk.** `Lsp/WatchedFiles` speaks
`workspace/didChangeWatchedFiles` for the globs each server registers
(`client/registerCapability`, kept per client until unregistered or stopped).
phpantom indexes once and trusts the client after that: without it, a method
added by a branch switch, `composer fix` or an agent stayed "not found" until
a restart. It is a stat-walk compared sweep to sweep — sliced at 512 entries
per 4Hz tick under its own `PollBackoff`, `vendor/` and `.git` pruned
(`composer.lock` is watched instead), the first sweep a baseline, and nothing
walked while no server has registered a watcher.

**A language can have more than one server.** The map is
`languageId => [its own server, …the ones beside it]`, and which is which comes
from `registerLanguageServer()`'s `ServerRole` rather than from load order —
which was the directory glob, so alphabetical, which is how symfony-lsp lost
`php` to `phpantom` by name. Every session for a language receives the whole
document lifecycle (`didOpen`, `didChange`, `didSave`, `didClose`, and the
flush inside `ready()`); a feature request still goes to the first one only,
because most verbs pick a single answer and asking two would mean inventing a
tie-break for each. Entries with an identical launch signature collapse to one
session, both in `PluginManager` and again in the pool: telling one process a
document opened twice is not a harmless duplicate. `statusFor()` reads
`own +beside`, and names a failed one rather than hiding it behind the
survivor. A language with no server but one a plugin declares and cannot
launch reads `<name> not found` (`LanguageServerProvider::missingServers()`),
not the "enable a server" hint: the plugin is enabled, its binary is not there.

**The verbs whose answers are LISTS are merged.** `requestAll()` asks every
session for the active file whose OWN capabilities advertise the method, and
calls back once per answer as answers arrive — deliberately incremental,
because waiting for the last answer would hold the verb for as long as the
slowest server takes to answer — or to time out. Completion items, code actions and
code lenses merge that way; each carries the server that offered it
(`Lsp/ServerOwner`, a key inside the payload, taken off again before the
payload goes back on the wire), because `completionItem/resolve`,
`codeAction/resolve` and `workspace/executeCommand` are all second round trips
that have to reach the same server. `requestTo()` is that half; an empty owner
means "whoever serves the active file", and a named-but-gone one answers an
error on the next tick. Each merging controller holds a GENERATION, because several servers
answer one keystroke at their own speeds and a late answer to a superseded
request would put a list of the wrong things back on screen.

Everything else stays single-winner, deliberately: hover, rename,
prepareRename, formatting (two formatters' edits over one buffer overlap, and
`WorkspaceEditor` refuses overlapping edits), documentSymbol (two trees for one
file is a duplicated outline) and semantic tokens — whose legend is read out of
the same server's capability that decodes its response, so a merged capability
would decode with the wrong one.

**Published diagnostics are keyed by OWNER.** `DiagnosticsSink::applyDiagnostics()`
takes the server's name (bound per session, like the log and `showMessage`
hooks) or the publishing plugin's, and `Buffer::$diagnostics` is a derived
merge of every owner's slice. Before that it was one slot: a server publishing
on every keystroke and an analyser plugin publishing on every save wiped each
other, so phpstan beside a PHP server showed one set or the other depending on
which had spoken last. It cannot be fixed by ignoring empty publishes, because
LSP requires an empty list to mean "I have cleared mine" — only the owner tells
"nothing to say" from "nothing any more".

**Pulled diagnostics take the same path.** A server advertising
`diagnosticProvider` is asked (`textDocument/diagnostic`, `Lsp/DiagnosticPull`)
on each open and synced change, and each `full` answer is handed to the
session's publish hook as `publishDiagnostics` params, so ownership and the
dead-server sweep need nothing new. phpantom answers only this way.

Feature controllers extend `Lsp/AbstractLspController`.
`NavigationController`'s position-bound verbs ride one private scaffold —
`requestAt` for ready-guard plus position params, `requestForDocument` for
uri-only — with transport-error and nothing-to-show funnelled into a `$notFound`
**closure**, not a message, because the verbs flash through two different sinks.
`send()` is the chaining seam; call hierarchy's inner hop enters there and
deliberately never re-runs `ready()`.

## Debugger

`Debug/DapClient` speaks the Debug Adapter Protocol over a child process's
stdio. The whole wire layer — spawn, non-blocking pipes, watchers, the frame
drain, write-error convergence, teardown — is `Support/JsonRpcTransport`, shared
with `Lsp/LspClient`; each keeps only its envelope. Both keep their unanswered
requests in `Support/PendingRequests`: a request unanswered in 30 s fails, and
when the peer stops or dies every one still waiting fails on the next tick. A
session that ends stops its adapter — given a second to end the debuggee —
and an adapter that dies first is reported as a crash (`onCrashed()`).

`Debug/DapSession` is one launch's order-agnostic state machine: 0-based lines
internally, 1-based on the wire, conditional and exception breakpoints,
run-to-cursor via a wire-level one-shot, evaluate. `Debug/DebugController` owns
the breakpoint, watch and exception-filter stores (persisted and restored before
the first buffer opens, so gutter dots paint at boot), the editor decorations,
the dock panel, and a terminal session for debuggee output — created and made
active but not shown.

Adapters are config-only: `.porta.json` `languages.<id>.debug`, with the
registry in `Debug/DebugAdapters`.

## Git — a bundled plugin, not a subsystem

**All of it lives in `plugins/git/`.** Core keeps no git code: nothing in the
view enum, the menu model, the status bar, the settings nav, or `.porta.json`.
What stays git-named is not the plugin's — the two facts anything may observe
(`Event/GitCommitted`, `Event/GitRemoteCompleted`), the installer's difftool
setup (`Install/GitToolSetup`), and the `.gitignore` pruning the file walks share
(`Support/GitIgnored`). What is written below is still true of the code; it is just not
core's. `docs/internals/decisions.md` has the move and the seams it needed.

The only mutable state in the layer is what is in flight, held in two
`ProcessLane`s (`Process/GitProcesses`): the general one, behind
`GitProcessRunner`, and the remote one a fetch, pull or push runs in — apart so
that "Cancel Remote Operation" stops a fetch without stopping the status poll.
`GitInfo`'s thirty-odd porcelain verbs are stateless argv-builders over them.
Both lanes together are also the **E2e completion barrier**: git mutates the
tree before the exit callback fires, so two empty lanes mean the operation
landed on disk; one lane alone let a test walk out with a fetch in flight.
`RunsIde::awaitGit()` reaches both through `ViewRegistry::find('git')` — the
view is the one plugin-built object core can name.

The runner answers a run that cannot happen as exit 1 with no output. Every
caller already handles that shape — the `Outcome` verbs read the code, and every
parser returns its empty value for an empty string — so that one guard is the
whole availability rule, with one door around it: `runAnywhere()`, which only
the two-file comparison takes (`git diff --no-index` needs no repository).

Availability has **two predicates and they mean different things**:
`isAvailable()` is binary-and-repository, `isRepository()` is repository alone.
Outside a repository `activate()` registers no menu, no branch cell and no
verb — `ide_git` included, which is why that id is `adoptable` — so `MenuModel`
skips the unregistered items and the group is never built. The view and its
comparisons ARE registered there: `porta --diff a b` and an agent's proposed
change open in it, and comparing two files asks no repository. Inside one with no `git` binary the chrome all stays and says so
when run: hiding it there would leave a user plainly inside a repository with no
way to learn why git vanished.

The repository check is `file_exists($rootDir.'/.git')`, not `is_dir`: in a
linked worktree and in a submodule that path is a **file**.

Output parsing lives in the `*Parser` tier. The view's axes are all pure
enums — nothing crosses a persistence boundary, which is what backed enums are
for.

## Agents at work

An agent connected through the mcp plugin is SHOWN by core, told by events:
the plugin emits `AgentActivity` (who, which file, reading or editing, where,
how long to stay) from each tool, and `AgentLeft` when its client goes.
`Workbench/AgentPresence` keeps who is on which file, hands each agent a colour
slot (`Role::Agent1`–`Agent8`) and one fade timer per (agent, file) through the
`Scheduler`. It PUSHES each caret to the editor's decoration store as a report
moves it (`EditorDecorationSink::setRemoteCaret`, keyed by file and agent, not
cleared on a tab switch); in between, `DecorationStore::remapForEdit` shifts
them with the user's own edits by the rule the git gutter marks follow — and
along their line, by how much it grew, once a frame has measured it — and the tab provider and tree decorations PULL `in()`/`files()` when
they render. The editor paints the caret cell last in `LineSpans`, and the name
takes the trailing cell second after a debug value. A timer finds its entry by
id, so a rename that moved the entry still fades it.

An agent's edit never takes the user's screen: `OpenFocus::Background` opens
the file behind the active tab, and `DocumentReplacer::replaceRange` keeps the
buffer's caret and selection, shifted with their text.

## Participants and presence

Other Porta instances on the same files, and a plugin's collaborators, are
one roster: `Presence/Participants`, a `StatusSegment` (`⚇ N`, the names
and "they see you as" on hover, a click lists them, each opening its file).
Each SOURCE replaces its own list whole (`set()`), and the diff is what fires
`ParticipantJoined`/`ParticipantLeft`. `outOfTouch()` keeps a source's people
as last seen (`⌁`, accent tone) and arms a `Scheduler` timer; a `set()` within
`Participants::GRACE` (60 s) calls it off, else the timer empties the source.
What it shows changing dispatches `StatusCellsChanged`, which
`StatusBarRefreshListener` turns into `invalidate()`: a frame skips
`beforeRender()` under a cached subtree, so a bare render request would leave
the cell as it was (`StatusBarRefreshListenerTest` shows the trap). Any cell
whose source changes while nothing else on screen does says it the same way
— `RemoteFilesystem`'s `⇡N` and its last refusal too.
A plugin reaches it through `PluginApi::participants()` →
`Plugin/Api/PluginParticipants` (`set`, `outOfTouch`, `yourName`), under
`plugin:<name>`, which `PluginManager::deactivate()` empties.

`Presence/PresenceSync` is the instances' source. `Ide::run()` starts it
(never in a git tool run) and stops it in the teardown. Each tick it says
where this side is (only on news or a due heartbeat), then reads the board.
`PresenceBoard` is chosen once, like `ProjectFiles`:

- `LocalPresenceBoard`: `<root>/.porta/presence/<id>.json`, written beside
  and renamed over; answers at once. 1 s tick, 5 s heartbeat.
- `RemotePresenceBoard`: the SERVER's `.porta/presence/`, through a transport
  of its own from `RemoteTransportSource` — not `RemoteFilesystem`'s, which
  keeps it private, and an ssh one shares its ControlMaster anyway. One
  listing per look, a fetch only for a file whose `RemoteStamp` moved — and
  once more `SETTLE` (2 s) after a new stamp is first seen: a stamp is whole
  seconds and a size, so a caret one line down within the same second keeps
  it. Functional tests hold both transports to this over real servers
  (`DummyServer`, see `testing.md`). ssh:
  3 s / 15 s; FTP: 10 s / 30 s. No transport yet is "nobody", not "lost".

Liveness reads ONLY this machine's clock: a beacon is alive while it keeps
changing as seen here — its `beat`, or a caret moved within the same beat (`STALE_BEATS` = 3 heartbeats), so skewed clocks
do not matter. A beacon quiet for `FORGET` (600 s) as seen here is withdrawn
by whoever reads it; one seen for the first time counts as seen now, whatever
its `beat` says — a peer whose clock is behind is not wiped. A read that fails
is a lost link: carets go (`AgentLeft`), the roster goes `outOfTouch()`, the
next publish is forced, looks back off (`Support/Backoff`: each is a login),
and the first good read counts every beat as fresh — the silence was this
side's. Carets are `AgentActivity` under `peer:<id>`
with a day-long fade (this class says when they leave), so they render
exactly as agents' do (above). `Beacon::fromJson` trusts nothing: a fixed id
shape (it names a file), names through `Beacon::clean` (no `\p{Cc}\p{Cf}`,
40 characters), and relative paths without `.`/`..`.

On quit, `stop()` withdraws this side's beacon. The loop has already
stopped, so for a remote board `stop()` runs it again — one suspension, for
at most `LEAVE_WAIT` (2 s) — until the board answers. The Tui's ticker is off
by then, so nothing paints meanwhile. A local board answers synchronously and
is never waited for.

## i18n and RTL

`I18n/Translator` wraps `symfony/translation`. **The English source string is
the message id**, so untranslated lookups fall back to English, with XLIFF
catalogs in `translations/` — and each plugin's own in
`plugins/<name>/translations/`, added by the loader through
`addCatalogDirectory()` (see `plugin-system.md`).

Adding a dir **rebuilds** the inner translator instead of adding a resource.
The parsed-catalog dump is named after symfony's `cacheVary` alone and
re-checks only the files it recorded, and the dump dir is shared by every
project on the machine — so a dir added to a live translator was served a dump
made without it. The dir set is part of `cacheVary` now, which gives each
plugin set its own dump. Resources are added plugins first and core last: a
later resource wins a shared id, and core's must.

RTL mirrors the layout (reversed pane order) and, via `Ui/BidiTui`, reorders
each composed row **per pane**: `Ui/PaneSegmenter` splits the row into each
pane's column run, and `I18n/PaneReorder` flips each run within its own span via
`I18n/Bidi`, a UAX#9 subset. The reorder never crosses a pane boundary. Code
panes marked `Ui/LtrPane` stay verbatim, and the set is pinned by a test — the
marker is empty, so nothing else would notice a pane leaving it. Mouse clicks
map visual → logical per pane before hit-testing.

Two limits worth knowing. The marker is whole-pane, so a verbatim pane's own
translated headings render left-to-right beside mirrored chrome; the results and
debug panels carry both. And `Bidi` implements W4 to W7 and N0 (bracket
pairs) but not W1-W3, and has no isolates — so a run whose edge sits between
opposite directions still needs a mark. To check it against the full algorithm,
feed the Hebrew catalog strings through `fribidi --rtl --nopad --nobreak` and
compare with `Bidi::reorder()`: on 2026-09-30 they agreed on 372 of 373 mixed
strings, the one difference being the arrows `Bidi` mirrors on purpose.

Where a run needs pinning, the **directional marks work**: U+200E and U+200F are
classified strong, measure no column, and `Bidi` drops each one on the way out.
A mark never stands in for a space: a gap beside one writes its own. The settings form puts
one either side of a row's CONTROL — a select's box, `[✓]`, a button are machine
data and would otherwise lose a delimiter to the paragraph direction. The detail
clause opens with a right-to-left mark for the same reason from the other side.
A label ending in other punctuation (`vendor/`) closes with a left-to-right
mark (`SettingsRowLayout::label()`); a parenthetical (`עיצוב בעת שמירה (LSP)`)
would need none, since N0 gives both brackets the side of what they hold. The detail
clause past the control is deliberately left OUTSIDE the marks: it is translated
prose and belongs mirrored, and wrapping it is what broke the scope row.

A two-column row needs a mark at BOTH boundaries: one to END the label's run and
one to begin the value's. A label whose own text ends in a Latin run — `שרת LSP`,
`הצג TODO` — is strong left-to-right just as the value beside it is, so without
the first mark the two merge and the value is drawn inside the label, taking the
column with it. `SettingsFormWidget`, `KeybindingsListWidget` and `MenuPanel`
each hand-roll such a row and each carries the pair. A chord, in those rows and
in a picker's hint, is bracketed by left-to-right marks. Without them a chord
ending in punctuation (`Ctrl+,`) lost the comma to the paragraph and read
`,+Ctrl`, and a bare arrow key (`←`, cursor-left) mirrored into the other one.
An arrow that NAMES a key never mirrors; one that POINTS (a rename's `←`, a
tree's `▸`) mirrors with the layout.
