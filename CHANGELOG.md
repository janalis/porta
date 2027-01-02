# Changelog

All notable changes to Porta. Format: [Keep a Changelog](https://keepachangelog.com/en/1.1.0/);
versions follow [Semantic Versioning](https://semver.org/).

## [Unreleased]

## [0.2.8] - 2027-01-02

### Added

- **RHP:** Porta opens [RHP](https://github.com/vuenice/rhp) files: comments,
  indentation, **Run current file**, and colours when the `tempest` plugin is
  on. The new `rhp` plugin, off by default, lints and fixes the file you are
  editing.

## [0.2.7] - 2027-01-01

### Fixed

- **Review:** a forge whose web address has a port can be reviewed: name it with
  the port in `hosts`, `git.corp.com:8443=gitlab`. The port was dropped.

## [0.2.6] - 2027-01-01

### Added

- **Review:** the Review view now starts from the changes. Every changed file is
  in one scroll beside a tree of them, side by side or in one column (`s`), with
  the threads under their lines. Without a review it shows what you have not
  committed, or the last commit, and a comment there starts a local review.
  `n`/`p` step through the files, `]`/`[` through the hunks; `v` marks a file as
  viewed until it changes again, `z` folds it.
- **Review:** `porta review` opens the view from a shell: on this branch, on
  another (`porta review main`), on a commit, or on a pull or merge request by
  its number (`porta review 42`).
- **Review:** `Shift+N`/`Shift+P` go from conversation to conversation, and
  **Choose Review…** offers your local changes beside the branch's review.
- **Git:** in the diff, `]`/`[` step through the hunks and `o` opens the file in
  the editor at that line, from a commit in History where that line is by now;
  `o` opens it from the lists too.

### Changed

- **Review:** `s` is now side by side, as in the git view; showing resolved
  threads moved to `t`.
- Porta paints faster with the tabs in a side strip.

### Fixed

- The notice of a change Claude proposes, with the keys that answer it, is on
  top. It could wait out of sight under older warnings for seconds.
- **Review:** the mouse wheel scrolls both panes, and the selected file is
  shaded.
- **Review**, **Git:** on a narrow terminal the list or the diff takes the whole
  window, whichever has the keys, instead of half each. **Diff ›** and
  **‹ Files** go from one to the other with the mouse, as `Tab` does.
- A notice no longer covers the controls at the top of an open window.
- **Review:** a comment written while someone pushes to the pull or merge
  request goes on the line you were reading, not the one that now has its
  number.
- **Review:** a comment on a GitLab merge request reaches a line nobody changed,
  and a removed line of a renamed file.
- **Review:** on GitLab, a comment on a file that was only renamed, or that the
  merge request does not touch, is sent as one on the file, starting with the
  line. GitLab refused it. More than 100 discussions are all read.
- **Review:** a comment begun on the local changes, when a pull request loads
  meanwhile, is sent on the line that code has there, or not at all. Its number in
  your file was used, which could be another line.
- **Review:** a refresh that fails leaves the pull request on screen, with the
  reason; what you write waits until it can be read again.
- **Review:** opening a file from a pull request, a commit or a branch comparison
  goes to where that line is now in your copy.
- **Review:** a conversation on a file outside the diff is shown among the lines of
  the commit under review, not those of your copy.
- **Review:** `porta review 42` says why the pull request could not be read.
- **Review:** on GitHub, a comment on a line outside the diff is sent as one on
  the file, starting with the line. GitHub refused it. When it refuses a comment,
  the message says what was wrong.
- **Review:** on GitHub, a pull request with more than 100 comments or threads, or
  a thread with more than 100 replies, is read whole.
- **Review:** when a server answers with a web page, the message says so or gives
  the HTTP error, instead of the page's last line.
- **Review:** a comment on a whole file, on GitHub or GitLab, is shown on that
  file. GitHub's were left out, GitLab's were in the conversation.
- **Review:** **Comment on This Line** on a pull request with edits of yours not
  committed goes to the line you mean, not the one with its number. So does an
  agent's `review_comment`.
- Quitting Porta from a shell ends with status 0. It ended as if terminated, so
  `porta && …` never went on.
- Ending `porta assist`, `porta ssh` or `porta ftp` from outside no longer
  leaves the Porta it opened running.

## [0.2.5] - 2026-12-19

### Added

- **Remote projects:** **Take the Server's Copy**, in the command palette and the
  File menu, under Save All. When
  a save is refused because the file changed on the server, it drops your copy
  for the server's, and the tab reloads with it. It asks first: press it twice.
  Before, the only way out of the conflict was to save again and overwrite
  theirs, and the refused save was offered again every session.

### Fixed

- **Remote projects:** deleting a folder no longer deletes, unseen, what
  someone has put in it on the server since you last listed it, or a file in it
  they changed to another size (not one they emptied). Porta lists the folder
  again first; if it holds anything you were never shown, the deletion is
  refused and the folder comes back, with theirs in it. If Porta cannot list it again, the deletion
  is refused too; try again. Not checked: folders inside it that were never
  opened this session, as you never saw what they hold; what the tree never
  shows (links and partial uploads over FTP); and a deletion still unsent when
  Porta quit, sent again next session, as for a file.
- **Remote projects:** over SSH, renaming a file onto a name where someone has
  since made a folder no longer moves your file inside their folder, where the
  tree never showed it. The rename is refused and said, as FTP already did.
  A folder renamed onto a link to a folder (the tree shows one as a folder)
  now replaces the link as asked, instead of moving into the folder it leads
  to; what the link leads to is left alone.
- **Remote projects:** deleting a file no longer deletes someone else's save
  made on the server since the tree was last listed. The deletion is refused
  and said, and the next listing shows their copy. Once the conflict over a
  file has been said, deleting it goes through, as a save then overwrites.
- **Remote projects:** over SSH, deleting a file no longer deletes a folder
  someone put at that name on the server since the tree was last listed, nor
  deleting a folder a file put there. The deletion is refused and said, and the
  next listing shows what is there. FTP already refused both.
- **Remote projects:** a file moved or deleted, or a folder made, is no longer
  forgotten when it cannot reach the server yet — the SSH or FTP plugin not
  active (or disabled), or the connection down when you quit. It waits, and is
  sent once the plugin is active, or the next time the project opens, before
  the saves made after it. Before, the change was dropped: the server kept the
  file under its old name, and the next listing put it back in the tree.
- **Remote projects:** a save that had not reached the server when you quit —
  the connection down, or the server refusing it — is no longer forgotten. The
  next time the project opens, it is sent; if the server's copy changed in the
  meantime, Porta says so instead of writing over it, and keeps yours. Before,
  your edit stayed only in Porta's copy, unsent, and a newer copy from the
  server could replace it unnoticed.
- **Remote projects:** deleting, moving or moving over a folder you had just
  made no longer deletes what someone else put at that name on the server since
  Porta last looked. Making the folder, or saving or copying a file into it,
  quietly reused their folder, and deleting yours then removed theirs with
  everything in it. Now a folder new in Porta is made on the server only where
  nothing is: if the name is taken, Porta says so and leaves theirs alone —
  a file, or a folder Porta may not read, too — and shows what is in it.
- **FTP projects:** making a file at a name where the server has a symbolic
  link — one Porta never shows, whether it points at nothing or at a folder —
  no longer replaces the link, on servers whose folder listings include links
  (some, such as pure-ftpd, leave out a link that points at nothing). The
  write is refused and said, and the file is kept in Porta, unsent, as over
  SSH.

## [0.2.4] - 2026-12-15

### Fixed

- **Remote projects:** a file moved onto a name Porta never saw on the server,
  in a folder never opened or put there since the last look, no longer
  replaces the server's file. Over SSH and FTP the move is refused there, said,
  and the file is kept in Porta, unsent.
- **Remote projects:** after the server refused a move, what you did next with
  that file was done to whatever the server had at the new name. Deleting it,
  or moving it out of the project, deleted someone else's file there; renaming
  it renamed theirs; moving another file onto it replaced theirs. Now theirs is
  left alone, and renaming yours to a free name sends your file there. A folder
  whose move was refused, and which changed since, has to be moved on file by
  file, and a folder holding a file of theirs Porta never showed is not deleted
  until it has. This holds after a restart too, when Porta shows both names as
  the server has them.
- **Remote projects:** a file never opened, whose move the server refused, can
  be opened under its new name.
- **Remote projects:** deleting or renaming a new file the server had refused,
  because someone has a file at that name, deleted or renamed theirs. It is now
  done to yours alone.
- **Remote projects:** "save again to overwrite" counts only for the file it was
  said of. Moved onto a name where the server has another file, yours replaced
  that one at the next save, with no warning.
- **Remote projects:** deleting a new file before it was sent no longer reports
  that the server could not delete it.
- **Remote projects:** a rename the server made, but whose answer was lost with
  the connection, is no longer reported as refused when it is tried again.
- **SSH:** a folder renamed only in case, on a server whose disk ignores case,
  is no longer reported as refused after it was renamed.
- **Language servers:** a numeric key in an `lsp` map, which names no
  language, is skipped, and Settings no longer lists it.
- **Claude Code:** pressing Esc in the CLI while Porta shows its proposed
  change now withdraws the proposal and its question, also while a remote
  file is still being fetched for it. It stayed on screen, and keeping it left
  the change unsaved in its tab with nothing written. A proposal turned down
  any other way no longer leaves its Accept/Reject list open either, and one
  whose session quits while its remote file is fetched is no longer shown.
- **Claude Code:** a change kept with only its line endings different from the
  file is waited for until the CLI writes it. The next proposal for the file
  was shown first, and the write landing under it flagged the file as changed
  on disk under your edits.
- **Claude Code:** a proposal you edit back to the file's own text (or, for a
  new file, empty) and keep is put back, which is how the CLI takes it: it
  writes nothing. On a CRLF file, Porta used to wait for that write, and
  turned down every later proposal for the file until your next prompt.
- **Claude Code:** the count `closeAllDiffTabs` answers includes proposals
  whose remote file was still being fetched; they were turned down uncounted.

### Added

- **Plugin API:** `RemoteTransport::renameOntoNothing()`, a move that is
  refused when anything is at the target. It defaults to a plain rename.

## [0.2.3] - 2026-12-12

### Added

- **Claude Code proposals from several sessions** wait their turn: one is
  shown at a time, in the order they came, and none is answered "rejected"
  unless you rejected it. A proposal whose file changed while it waited is
  turned down with a toast saying so, so Claude asks again against the new
  text.
- **Find in Files** searches a folder named as its scope with every engine,
  skips a vendor folder that `composer.json` moves as it skips `vendor/`, and
  waits for grep in the background instead of on the UI.
- **Project tools** (phpstan, php-cs-fixer, …) are found where the project's
  `composer.json`, or Composer's global config, puts its bin folder.
- **Plugin API:** `PluginApi::projectSearch()` runs Find in Files' engine,
  on the server for a remote project. A `RemoteTransport` can say it
  `refusesOverwrite()` and `replacesFolders()`; SSH does both, FTP the first.

### Changed

- **PHP 8.6** is supported, and CI runs on it. PHP 8.5 still works. On 8.6,
  Porta's event loop waits with kqueue or epoll instead of `select()`, and a
  broken `.porta.json` or plugin manifest names the line and column where the
  JSON goes wrong.
- **The desktop app** bundles PHP 8.6.0.
- **The graph viewer** uses viz 0.2.7: native Graphviz layouts follow `dot`
  more closely (ranks, crossings, edge labels), and `clusterrank` is supported.
- **Replace All** over a list that may be incomplete (the search gave up,
  passed large files, or a server search failed) asks first and says why.
- **Search Everywhere and the TODO scan** say what they did not search, as
  Find in Files does.

### Fixed

- **Remote projects:**
  - A file made here is no longer written over one someone made at that
    name on the server meanwhile.
  - Copies, moves and folder replaces no longer empty or overwrite the
    server's own files.
  - A folder the server keeps refusing is retried less and less often and
    reported once.
  - A name the cache cannot write is reported once, not on every poll.
  - Answers about a path moved or removed since they were asked land nowhere.
- **Find in Files:**
  - A CRLF line's CR counts as its ending, so `foo$` finds `foo` there.
  - Lookbehinds, counts and `\p{…}` classes match the same with every grep
    and PCRE version.
  - Preserve Case leaves a replacement as typed when the match has no
    letters.
  - A grep that stops at a PCRE limit, prints only a login banner, or fails
    halfway hands the search to the built-in engine, or says its results may
    be incomplete.
- **Desktop:**
  - On macOS the bundled PHP runs PCRE's JIT.
  - On Windows the WSL relay ends a command whose window went away.

## [0.2.2] - 2026-11-22

### Changed

- **Settings › Command line** reads your global git config in the
  background instead of making the IDE wait for git each time the page is
  drawn. The git row says **Checking…** until git first answers, then shows
  the last answer while a fresh one comes in, so a change made from a shell
  still shows.

### Fixed

- **Sort lines, join lines and toggle case** (Ctrl+Shift+S, J and U) did
  nothing from their keys.
- **Code lenses**: a plain click on one never ran it. It now runs when the
  button is released on the lens; dragging off it selects text instead.
- **Open as Text** on a picture closed the picture and opened nothing. The
  picture now stays, and Porta says the file is not UTF-8 text.
- **A run's tab** showed its exit code only at the next repaint.
- **A menu item that moves the focus**, like Focus Project Tree, lost it again
  as the menu closed.
- **A command bound to a key** showed its effect a key late when it had no
  message of its own, like a bookmark's mark in the gutter.
- **Esc on a project tree prompt** (New File, Rename…) left the keys in the
  editor instead of giving them back to the tree.
- **`porta --diff a b`** in a folder git does not track showed no comparison.
- **The Git view** at 120×32 listed none of the changed files: a view window
  that would be too short now takes the whole height.
- **The status bar** dropped a long contributed cell, like an agent at work,
  at 120 columns while the key legend kept its place.
- **PHP 8.6** no longer reports a deprecation from Porta's code-scope enum.

## [0.2.1] - 2026-11-22

### Added

- **Desktop application, first screen**: a window opened with no project
  shows a card with one field instead of a bare path prompt. A name narrows
  the recent projects, then the PHP projects found on this computer (the
  folders holding a `composer.json` one level down in `~/Sites`, `~/Projects`,
  `~/code` and the like). A path starting with `~`, `/` or `.` lists the
  folders it could go on to name, and Tab completes it as a shell does.
  The **Choose a folder…** row opens the system's folder dialog, **Open remote…**
  takes an SSH, SFTP or FTP location, and a click or the wheel works on the
  list. A folder dropped on the window, chosen with Open Folder… or Open
  Recent, or opened with Porta from the file manager now goes to the window
  waiting for a project instead of opening a second one beside it.

### Changed

- **Desktop application**: the IDE starts in the system's light or dark look
  when no theme was chosen, instead of drawing its first frame dark and
  switching a moment later. Settings shows that look as the theme's default,
  follows it when the system switches, and Reset returns to it. A project
  opened next in the same window, or Porta restarted after an update, starts
  in the look the window has now.

### Fixed

- **Linux desktop application**: a file dropped on Porta's window under GNOME
  on Wayland opened, but GNOME also said "Porta is ready": the window asked to
  come forward without the token Wayland requires. A drop no longer asks; a
  file of another project still brings that project's window forward.

## [0.2.0] - 2026-11-20

### Added

- **Desktop application**: Porta in a window of its own, opened from an icon,
  on macOS, Linux and Windows (through WSL), with PHP included. The `porta`
  command is unchanged. Closing a window with unsaved work asks first, one
  window opens per project, and on macOS Porta's menus live in the system menu
  bar. It updates itself the way it was installed: disk image, tarball,
  `.deb`/`.rpm` through the package manager, or the Windows installer. See
  `docs/desktop.md`, and the new Download page.
- **Desktop application, as an application of the system**: unsaved work
  shows in the window (the dot in the close button on macOS, a `•` before the
  title elsewhere); projects join the system's recent items; a file opened with
  Porta goes to its project's window; light and dark follow the system until a
  theme is chosen; a run that ends while you are elsewhere is notified; and a
  window whose Porta stopped offers to reopen it, show the error log, or close.
  On macOS, projects can share a window as tabs, as the system prefers, and
  VoiceOver reads the window's text, the cursor's line as its insertion point.
  Windows on Arm gets the window's own arm64 build rather than x64 emulation.
  A permissions sheet says what Porta may ask the system for (notifications and
  protected folders on macOS, WSL on Windows) and how to allow it; on Windows
  it names what is missing, WSL or a Linux distribution in it, or shows what
  WSL said when Linux does not start.
  On macOS a build without a Developer ID still notifies, through Script Editor.
  **Font…** picks the window's font in the system's own dialog: the Window menu
  on macOS, the title bar's menu button on Linux, the system menu on Windows.
- **Help → Check for Updates…**: asks for a newer release now, whatever the
  cadence set in Settings.
- **Help → Install the porta Command…**: the Command line page of the settings,
  where the `porta` command is linked, updated or removed.

### Fixed

- **Freezes under WSL**: looking for a tool that is not installed searched every
  folder of Windows' own PATH, each one slow to reach from WSL, and froze the
  IDE for several seconds after it opened, dropping what was typed meanwhile.
  Those folders are no longer searched for programs; a terminal in Porta keeps
  the whole PATH. Which plugins are on is also decided in one look at what is
  installed, rather than once per plugin, which was slow on a Windows drive.
- **Composer scripts on Linux**: a run in the terminal panel had no controlling
  terminal on Linux, so anything that opens `/dev/tty` failed there. Composer
  stopped every script with "Unable to launch a new process". A run now has
  its terminal as on macOS, and Ctrl+C reaches it from the kernel. As on
  macOS, a job a run leaves in the background is hung up when the run ends.
- **Linux desktop application**: the font dialog offered 14.67 for the
  default 11 pt (pixels, not points) until a font was saved, so **Select**
  grew the font by a third; and after the title bar's menu or the font dialog
  closed, keys went to the menu button instead of Porta until a click.

## [0.1.9] - 2026-11-19

### Fixed

- **Crashes on thread-safe PHP**: on a ZTS build (Homebrew's `php-zts`, for
  one), Porta could abort with `zend_mm_heap corrupted`, crash, or hang with
  the CPU busy. The freeze watchdog's 5-second alarm caused it: macOS can
  deliver that signal to a thread PHP's pcntl extension cannot handle it on.
  The alarm is now off on ZTS builds. A hard hang there leaves only a
  `loop stalled` line in `.porta/freeze.log`, without the backtrace; see
  `docs/troubleshooting.md`.
- **Rendering**: a truncated hint keeps its dim color through the ellipsis,
  and a tinted gutter keeps its color over its padding (symfony/tui fixes).

## [0.1.8] - 2026-11-13

### Added

- **Automatic IDE updates**: the General settings page can check for stable
  Porta releases daily or weekly and opt into automatic updates for PHAR,
  Homebrew and global Composer installations. Source checkouts and project
  Composer installations remain manual.
- **Session recovery after updates**: when an update needs a fresh process,
  Porta waits for terminal jobs, debugging, installs and remote writes, then
  restores unsaved text, open tabs, cursors, pinning and preview arrangements.
  Recovery never overwrites project files. Disk conflicts are reported, and a
  failed relaunch retains the snapshot with a command to resume it.

### Changed

- **Plugin updates**: background checks now default to daily. Automatic updates
  keep to stable releases within the installed version's caret range and the
  existing Composer requirement; major upgrades and exact pins remain manual.
  Anonymous entrypoints reload live. Loaded named classes or functions,
  including shared dependencies, trigger a fresh process instead.

### Fixed

- **Update safety**: installation locks prevent competing Composer updates.
  Restricted projects cannot override your global update policy, and restart
  recovery variables stay out of tool, terminal and language-server processes.

## [0.1.7] - 2026-11-10

### Changed

- **Plugin store**: the store is now the **Settings → Plugins** page itself,
  laid out like the App Store. **Discover** opens on a banner of featured
  plugins, then a shelf of tiles per category with **See all**; **Categories**
  lists every category; **Updates** has **Update all**; **Installed** lists
  every installed plugin and holds the install scope and the install-from-URL
  field that the Plugins page used to have. A plugin's page opens with a strip
  of its downloads, category, developer, version and license. The arrow keys
  move through the grid, and `]` / `[` switch tabs (`c` / `Shift+C` are gone).
  See [The plugin store](docs/plugin-store.md).
- **Plugin store pictures**: each plugin shows its icon on its tile and on its
  page. In the banner, a row of featured plugins shows their screenshots over
  their tiles when each has one. A plugin's page shows its screenshots side by
  side, and ← → scrolls them. A plugin that publishes no `icon` or
  `screenshots` gets them from its README, and from the README of the tool it
  drives (on GitHub, Packagist or Homebrew), so the bundled `phpstan` plugin
  shows PHPStan's logo beside its own screenshot. With no square logo, the
  first picture is the icon, shrunk to fit. A picture may weigh up to 16 MB (Mago's banner is an 8.6 MB SVG); only the PNG made of it is kept. Every bundled plugin's README
  shows its screenshot. The store never draws an icon for a plugin. On the
  shelves, ↑ ↓ pass a **See all** that isn't above or below the selection.
  Pictures can be PNG, JPEG, GIF, WebP or SVG. With the image viewer
  plugin on, an SVG is drawn by its converter (the **SVG converter path**
  setting, otherwise `rsvg-convert`, `magick` or `convert`). Without it, an
  SVG needs `rsvg-convert`.

### Added

- **Plugin store pages**: their links work. **Tab** / **Shift+Tab** move
  through them, Enter follows one in the browser, and a click does too. A
  README's link to another file opens it on GitHub.
- **Plugin pages link to the store**: a plugin's page under **Settings →
  Plugins** has an **In the store** row that opens its page in the store.
- **SVG pictures in the docs and the Markdown preview**: a local SVG is drawn
  like a PNG, with the image viewer's converter when that plugin is on. In the
  documentation, `/screenshots/…` is read from `docs/public/`, so the
  screenshots on plugin pages show.
- **Plugin API**: `PluginApi::provide(Capability, Closure)` lets a plugin give
  core a feature that core uses only when one is there. The first is
  `Capability::SvgRasterizer`, which the image viewer provides. See
  [Lending core a feature](docs/plugins.md#lending-core-a-feature).

## [0.1.6] - 2026-11-09

### Added

- **Plugin store**: **Settings → Plugins → Store** (or **Plugins: Open Store**,
  also in the File menu) lists every Porta plugin published on Packagist. Browse
  the Discover and Updates tabs by category or name. Each plugin has a page
  with its screenshots, what changed in its newest release, its README and its
  details, and one button: Get, Update, Open, Built-in or Enable. A plugin Porta
  has not verified asks twice before it installs, since it runs as PHP with
  your permissions. See [The plugin store](docs/plugin-store.md).
- **Plugin updates**: Porta checks for newer releases of the plugins you
  installed from the store, weekly by default (`pluginUpdateCheck`), and can
  install them as soon as it finds them (`pluginAutoUpdate`). An updated plugin
  that is running reloads at once, without a restart. If it had already loaded
  some of its own code, the update says a restart finishes it. An outdated
  plugin's Settings page has its own Update button too.
- **Publishing a plugin**: register yours in the store with a pull request
  adding it to `store/plugins.json`; CI checks that you own the package. The
  owner of a tool a bundled plugin drives (mago, phpstan, symfony-lsp, …) can
  publish their own plugin in its place. The store then offers theirs, and the
  bundled plugin's Settings page points to it.

- `porta --self-update` (and **Settings → Command line → Porta itself**) now
  updates every install: through `brew upgrade` for Homebrew and `composer
  global update` for a global Composer install. A checkout or a project's
  dependency is told the command to run. Before, only a downloaded phar could
  update itself.

### Fixed

- Installing a plugin under the name of one that was running — a copy of a
  bundled plugin, say — failed with "duplicate plugin name". It now replaces
  the running one at once.
- `porta --self-update` from Homebrew replaced the phar in brew's Cellar behind
  brew's back. Through a `porta` that is a link to the phar, it replaced the
  link with a plain file. It now leaves Homebrew's phar to brew and updates the
  file a link points to.

## [0.1.5] - 2026-11-08

### Security

- **Assist**: a guest could open any file under the shared project, including
  ones the share leaves out (a gitignored `.env`), and a guest who may edit
  could rewrite it. A guest now opens and saves only what the host shares.
- **Assist**: a guest's language-server session could point the host's server
  at any folder on the host's disk and read it back through hover and symbol
  search. The host's server now always works on the host's project.
- **Assist**: a guest could freeze the host by asking for the file list many
  times at once; each ask ran a full project scan.

### Fixed

- **Data loss**: renaming or moving a file whose unsaved edits could not be
  saved first — the file had changed on disk — went ahead and lost the edits.
  It now stops and says the file changed. Trying again at once no longer
  overwrites the other program's changes.
- **Data loss**: discarding a renamed file in the git view restored the old
  name over a file you had written there since. Discarding a copy no longer
  touches the file it was copied from.
- **Data loss**: keeping a Claude Code proposal after its tab was closed
  emptied the file.
- **Data loss**: the stash picker could drop or apply a different stash than
  the one picked, when the list changed in a terminal while it was open.
- **Format on save**: saving a second file while the first was still being
  formatted silently cancelled the first file's save.
- **Symbolic links**: deleting or renaming a link in the tree, or by a
  language server, acted on the file it points to — closing its tabs and
  forgetting its bookmarks and history.
- **Line endings**: a language-server rename, and a Claude Code proposal,
  rewrote a CRLF file as LF and dropped its byte-order mark; a proposal's
  side-by-side comparison showed every line of such a file as changed.
- **Language servers**: a rename onto an existing file marked "ignore if it
  exists" overwrote it; a create marked "overwrite" kept the old text; an
  operation the disk refused stopped the IDE mid-edit instead of saying which
  files were not written.
- **Search and replace**: a replace limited to comments and strings wrote `$1`
  literally and ignored Preserve Case, landed three characters late in files
  with a byte-order mark, and rewrote files with unsaved edits; a multi-line
  replace now leaves those alone too, and names them.
- **Files changed elsewhere**: a file rewritten by another program into
  something Porta cannot show (not UTF-8, or over 2 MB) is now flagged as
  changed, so the next save warns before overwriting it.
- A `.porta.json` saved with a byte-order mark was ignored as invalid, and
  set aside at the next settings change.
- A project folder moved or deleted while open was recreated by the next
  layout save.
- Stopping a run in a terminal tab could freeze the IDE when its process was
  slow to exit.
- Claude Code: one session quitting turned down another session's waiting
  proposals; a session that closed without reading its replies could freeze
  the IDE.
- Git: comparing two binary files that differ said they were identical; a
  failed discard of an untracked file said "Deleted".
- Local History: restoring from the tree failed in a project opened through a
  symbolic link; a comparison git could not make said the snapshot matched
  the file.
- TODO: a scan started while another ran could leave the older results in
  the tab.
- Review: the IDE could crash when a review disappeared while its view was
  closed.

## [0.1.4] - 2026-11-06

### Added

- **The phpunit plugin**: run the test at the caret (`Ctrl+Shift+F10`), a
  file's tests, the whole suite, or the tests that failed last time. Failures
  are diagnostics on their assertion, each test method is marked passed or
  failed, and the status bar counts the failures. Pest projects run with Pest.
  **Run All Tests with Coverage** marks what ran and what no test reached in
  the change strip. Off by default.
- **The xdebug plugin**: PHP debugging with Xdebug in one step. It uses the
  vscode-php-debug adapter from VS Code, Cursor or VSCodium, or installs it
  (checked against a pinned SHA-256): `Shift+F9` debugs the PHP file in front,
  and **Xdebug: Start Listening for Connections** debugs web requests and
  anything else started with Xdebug. Off by default.
- **The composer plugin**: direct dependencies with newer releases — within
  your constraint, past it, or abandoned — listed in the dock and marked in
  `composer.json`. Install, update, require and remove run in a terminal tab
  of their own. Off by default.
- **Moving a PHP file moves its namespace**: with a language server that
  offers it (phpactor), a file moved or renamed in the tree has its namespace
  and every `use` of its class updated, as one step Undo Last Refactoring
  takes back.

### Changed

- **Git: Push** is `Alt+K` on every platform. Its `Ctrl+Shift+K` is the
  editor's Delete Line, and in a terminal that reports the chord (kitty,
  Ghostty, WezTerm) deleting a line pushed.
- Plugin authors: a plugin is named by its folder, whatever `name()` returns;
  a core key a plugin adopts must be one core skips; an IDE action called in
  `activate()` fails the plugin when it is turned on live, as it does at
  startup; `projectTrusted()` answers as the project stands now.

### Fixed

- **Editor**: a caret placed by a reload, a selection or a click lands on a
  character, never inside one; typing at several carets keeps them in step
  and stays fast; typing somewhere else, or through an auto-pair, is one undo
  step; words are letters of any script, Latin-1 lines included, and `Home`
  stops after tabs; uncomment takes the space commenting added, not the
  indent; occurrence carets match whole identifiers; a CRLF or BOM file keeps
  its line endings through whole-text edits and no longer looks changed on
  disk after a formatter; a double or triple click keeps its word or line;
  blame and other notes at the end of a line survive a jump within the file.
- **Find and replace**: a regex replace expands its references in place,
  however far into a long line; a multi-line query matches a CRLF file and
  replaces with the file's own line ending. In Find in Files, `Alt+A` waits
  for the search to land and replaces only the results shown; a buffer with
  unsaved edits is left alone and named; local history in `.porta/` is no
  longer searched, nor offered by Go to File.
- **Files and local history**: rename takes a name, never a path, and renames
  across case or Unicode spellings; New Folder over a taken name says so; a
  copy pasted into its own folder takes a free name; deleting or renaming a
  folder keeps its files' history; deleting a link to a folder leaves the
  target alone; Compare with Snapshot works under a coloured git config and
  with binary files. A `.markdown` file is Markdown everywhere.
- **Git**: a conflict is never discarded, and discard never deletes a nested
  repository or worktree; discarding a staged change goes back to HEAD; a
  refused commit says why in one line; a file name is never read as a
  pattern; commands that write the index take turns; a first push goes to the
  repository's only remote and its offer names that remote; a project below
  the repository's root is told which folder to open; reverting a deletion or
  a CRLF change works; a changed binary file says the files differ; the last
  line of a file without a final newline diffs correctly.
- **Run and terminal**: a run saves the edited buffers first, and runs
  nothing if a save is refused; a run is its own process group — `Ctrl+C`
  interrupts it and closing its tab stops what it started; progress bars
  redraw in place; a colour lasts until a reset; a 9 MB paste no longer stalls.
- **Language servers**: phpantom's errors and warnings show — Porta asks for
  them, as phpantom only reports when asked — and its call hierarchy
  (`Ctrl+Shift+H`) works. Rename, reformat and code actions never land on
  text typed since, edits apply in the order sent and to the right file, and
  a completion replaces the whole range its server gives.
- **Debugger**: a breakpoint moves with its line as you edit; a stack or a
  *Paused* answered after you resumed is not painted; an inline value after
  an emoji shows; a plugin's adapter keeps the language's launch config.
- **Plugins**: enabling or disabling one respects the other config file and
  the plugins it requires; a plugin whose requirement is not running is not
  loaded, and removing one stops those that need it; a plugin switched off
  takes back what it showed and stops its timers; installing a
  language-server plugin starts its server; php-cs-fixer's extra arguments
  keep their quoting; a restricted project can still turn graph-viewer's
  PlantUML preview off.
- **Remote projects (SSH, FTP)**: a plugin's create, move and delete, and an
  undone refactoring, reach the server; a listing older than your own change
  is dropped; one folder the server refuses no longer empties the tree; a new
  file gets the server's usual mode, and a link is written through; a typed
  FTP password is used by its own server only.
- **Agents (MCP)**: Claude Code's save obeys *Let agents save files*; undo
  after an agent's edit returns to your version.
- **Settings and session**: writing a setting keeps the file's formatting;
  two windows on one project keep each other's bookmarks, breakpoints and
  session; a copied project reopens its own files.

### Security

- graph-viewer asks whether the project is trusted at each Mermaid render,
  not once when it starts.

## [0.1.3] - 2026-11-03

### Added

- **Screenshots in the docs**: the guide and every bundled plugin's page open
  on a screenshot of the IDE, drawn from Porta itself each time the site is
  built, so they always show the current version.

### Fixed

- The cursor no longer jumps past a popup's shadow: typing with the
  completion popup open, its shadow cast along the caret's row put the
  terminal cursor at the shadow's far end instead of after what you typed.
- The numeric keypad types its digits and operators under the Kitty keyboard
  protocol, where they used to be read as keys with no name and typed nothing.

## [0.1.2] - 2026-11-02

### Added

- **Diagrams without their tools**: with no `dot` or `plantuml` installed,
  Graphviz and PlantUML diagrams — in their tab, in Markdown fences and in
  exports — are drawn natively by janalis/viz 0.2. A DOT tab drawn this way is
  the picture alone: node selection, the counts and the cell rendering come
  from `dot`'s layout. What viz leaves to PlantUML, such as an `!include` of a
  file or a URL, is refused with the reason in the banner.

### Changed

- A PlantUML document opens beside its preview whenever *Preview PlantUML
  beside its source* is on, no longer only when `plantuml` is found.
- A Mermaid ER relationship is labelled with its role alone, as Mermaid draws
  it (janalis/viz 0.2.2).

## [0.1.1] - 2026-11-02

### Added

- **Agents (MCP)**: an MCP server inside the IDE (`porta mcp`). Agents read
  buffers, diagnostics and the selection, ask the language server
  (definition, references, hover, symbols, outline, rename, format), search
  the project, make undoable edits behind the user's tab, create, move and
  delete files (local history takes any of it back), and run tasks and tests.
  An agent at work shows its caret, its name and its files; any plugin can
  offer tools of its own.
- **Claude Code** connects as the IDE: it sees the open file and the selected
  lines, and its proposed edits are shown in Porta — inline, as a diff in the
  dock, or side by side in the git view — to accept or reject.
- **Assist**: work on one project together, live. Guests join with a code,
  the session is encrypted, and a relay carries it when guests cannot reach
  the host. Follow each other, share terminals, language servers, run
  configurations, a dev server and the debugger.
- **Code review**: pull and merge request threads, and local reviews from an
  agent, in a view, in the diff and in the editor; `porta review` writes and
  reads local reviews from a shell.
- **Remote projects**: open a project on a server over SSH or FTP — browse,
  edit, save, with unsent changes listed and the link restored on its own.
  Presence shows who else is at work on the same project.
- **Live preview**: Markdown, SVG and diagrams open as text beside a preview
  that follows the caret; a click in the preview puts the caret on its
  source. A CommonMark 0.31.2 + GFM parser lays out the preview and the F1
  help as GitHub draws them. A native Mermaid renderer, and Mermaid, Graphviz
  and PlantUML fences previewed in Markdown.
- **Git**: a view after GitHub Desktop — toolbar, three-column History,
  worktrees, merges and rebases in progress (continue, skip, abort), and a
  three-way merge view (ours | result | theirs). `porta diff A B` and
  `porta merge L R B M` as git's difftool and mergetool.
- **Editor**: PhpStorm-style problem cards on hover, inlay hints as pills, a
  severity-tinted gutter and marker stripe; soft wrap as a setting, followed
  by the diffs; drop files and folders in from outside the IDE.
- **Tools**: plugins declare the tools they run; Settings installs, updates
  and removes them (and Porta's own), with an update check.
- **custos** plugin: PHP inspections and quick-fixes beside the language
  server, and Fix File.
- **Debugger**: pause a running program.
- Views open in movable windows; file-tree verbs (create, rename, delete)
  from the keyboard; each platform's own keys (Cmd on a Mac).
- Search folds every letter when ignoring case (`été` finds `ÉTÉ`), in the
  find bar, Find in Files, Go to File and the pickers.
- The UI language follows the system by default; plugins carry their own
  translations and their own guide.

### Changed

- Bundled plugins are published as `janalis/porta-<name>`, each from a
  read-only split repository. A plugin package's leading `porta-` is dropped
  from the directory it installs into, so `janalis/porta-todo` installs as
  `todo` and shadows the bundled copy.
- A plugin's entry file is `porta.php`, not `plugin.php`: in a plugin's own
  repository it says whose plugin it is. Rename it in a plugin of your own.
- Opening a project no longer runs it: an untrusted project opens restricted.

### Fixed

- Language servers, debug adapters, git remotes and assist links that die,
  hang or wedge never leave the IDE waiting, and no child process outlives it.
- Many rendering fixes for right-to-left (Hebrew) layouts, wide graphemes,
  tabs and malformed escapes in terminal output.
- Regex search reads PCRE where grep can; the PHP search walk no longer
  freezes the UI.

### Security

- A restricted project starts no language server, runs no git program, mago
  or mmdc it names, installs or removes no plugin, cannot pick assist's relay,
  and reopens only its own files from `.porta/session.json`.
- An agent runs no task or test in a project not trusted, and publishes
  nothing to a forge until the user turns `allowPublish` on.
- What Porta keeps in `.porta/` is never written through a link; the MCP
  socket pointer is believed only for the user's own socket.
- A forge token goes only to a host the user named; downloads refuse a
  downgrade to plain http; the image viewer refuses decompression bombs;
  shown text from a peer can never reach the terminal as escapes.

## [0.1.0] - 2026-09-29

First release: the editor, LSP client, syntax highlighting, autocompletion,
integrated terminal, run configurations, git integration, DAP debugger,
plugin system, and `porta --self-update`.
