# Code review

The bundled `review` plugin shows what changed — every file in one scroll, with
the conversations about it under their lines — and lets you answer without
leaving Porta. The changes are a branch's, a commit's, or the ones you have not
committed yet; the conversations come from one of three sources:

![A review: the changed files with their counts, and their diffs with the comments under their lines](/screenshots/plugin-review.svg)

- a **GitHub pull request**;
- a **GitLab merge request**;
- a **local review** that an agent (Claude Code, a script, a colleague's tool)
  writes into the working copy.

Bundled with Porta and off by default — turn it on under **Settings → Plugins
→ review**. It needs the `git` plugin, which is turned on with it.

## Where the review comes from

The plugin looks for the review of the **current branch**:

1. **A local review**, when one is on disk under `.porta/reviews/`. If there
   are several, the most recently written one is used.
2. Otherwise, the **forge the branch's remote lives on**. That remote is the
   branch's upstream, or `origin` when the branch has none. The pull or merge
   request is the open one whose source branch is the upstream's name.

`github.com` and `gitlab.com` are recognised on their own. For anything else,
name the host in the `hosts` setting — the forge's token goes to that host, so
Porta never guesses one from its name:
`ghe.corp.com=github, git.corp.com=gitlab`. A forge whose web address has a
port is named with it, `git.corp.com:8443=gitlab`, whatever port an SSH remote
uses. Of several on one host, an HTTPS remote's port tells which; an SSH remote takes
the one named without a port, else the first. `glab` must be logged in with that
port, `glab auth login --hostname git.corp.com:8443`; after a login with
`--api-host`, name the host without it. `gh` has no login for a port: set
`GH_ENTERPRISE_TOKEN`. The `provider` setting pins one
source instead of choosing — the forge, not the host: a token still goes only
to one of those.

**Review → Choose Review…** switches between the branch's pull or merge
request, the local reviews on disk, and your **local changes** — which are
otherwise shown only while the branch has no review. A comment on them starts a
local review of their own.

### Signing in

The plugin uses the forge's own command-line tool, `gh` or `glab`, and so
whatever login you already gave it. It never stores a token. Without the tool,
it falls back to `curl` with a token from the environment:

| Forge | Variables, first set wins |
| --- | --- |
| github.com | `GH_TOKEN`, `GITHUB_TOKEN` |
| GitHub Enterprise | `GH_ENTERPRISE_TOKEN`, `GITHUB_ENTERPRISE_TOKEN` |
| GitLab | `GITLAB_TOKEN` |

The token goes to `curl` on its standard input, never on the command line.

## The Review view

Open it with **Review → Show Review**, or **Show Review** in the command palette.

It shows the branch's review when there is one. Without one it shows your
**local changes**, and on a clean tree the **last commit** — so there is
always something to read. [`porta review`](#porta-review-the-view-from-a-shell)
opens it on something else.

- **Left — the changed files**, by folder: production code first, then tests,
  then the rest, each with its `+` and `-` counts and its open threads. Above
  them, the **Conversation** (review-level comments); below, the totals, on a
  terminal tall enough. The column is resizable: drag the separator. Its width
  is kept per project, like the git view's.
  In a window too narrow for both (a terminal under about 120 columns) the
  one with the keys has it to itself: `Tab` goes from one to the other, as does
  a click on **Diff ›** or **‹ Files**, and `Enter` or a click on a file goes
  to its diff.
- **Right — their diffs**, all in one scroll, in the same order, drawn as the
  git view draws one: syntax colours, green and red bands, the changed words a
  shade stronger. Each thread is written under the line it is about. A thread
  on a line the diff does not show stands at the end of its file, and a file
  that only has threads is listed too. Resolved threads are hidden unless
  `showResolved` is on. Under core's soft wrap (`Alt+Z`) a long code line
  continues on the rows below, and a key on any of them acts on that line.
- **The reply box** appears under the files while there is something to write.
  Its legend says where the words will go before you type them. `Ctrl+Enter`
  sends. If another review has loaded since — a pull request where there was
  none — Porta says where the comment would go now, and sends it only when you
  ask again. If the review could not be read just now, what you wrote stays in
  the box until it can.

**Viewed.** `v` marks a file as read: it folds away and the next unread one
comes up. The mark is kept in `.porta/review-viewed.json`, with the diff as it
was, so a file that changes again is unread again. Porta ignores that file if
the repository tracks it, or `.porta/` is a link, or a branch could show its own changes as read.

**Commenting without a review.** `c` on local changes starts a
[local review](#local-reviews-the-format-an-agent-writes) under your name. A
commit or a branch comparison has nowhere to keep a comment, and says so.

Where the forge takes no comment on the line, yours goes on the whole file and
starts with the line (`L7`). On GitHub that is any line outside the diff; on
GitLab, one in a file only renamed or not in the merge request. GitHub takes none
at all on a file the pull request does not change. A comment on a whole file is
shown on its first line.

A reply, a resolve and a new comment go to the forge, or to the local review's
files. The review is then read again, so what you see is what the forge
recorded.

## Keys

The Review view (**Review → Show Review**). The letters work in both panes: in
the list they act on the file, in the diffs on the line or thread the caret is
in. `Tab` cycles the panes.

| Key | Action |
| --- | --- |
| `n` / `p` | Next / previous file |
| `]` / `[`, `Shift+J` / `Shift+K` | Next / previous hunk |
| `Shift+N` / `Shift+P` | Next / previous conversation, opening the file it is in |
| `v` | Mark the file as viewed, or not; marking moves to the next unread one |
| `z` | Fold or unfold the file |
| `c` | Start a thread on the caret's line. In the list, or on a file's header, comment on the review itself |
| `r` | Reply to the thread — on a file, to its first open one |
| `x` | Resolve or reopen that thread |
| `o` / `Enter` | Open the file in the editor, at the caret's line |
| `s` | Side by side or one column, kept as `diffSplit` |
| `t` | Show or hide resolved threads, kept as `showResolved` |
| `F5` / `Shift+R` | Read the review and the changes again |
| `Ctrl+Enter` | Send what the reply box holds |
| `Esc` | Close the view. In the reply box, go back, keeping what is written |

Everything answers the mouse too: the wheel over either pane, a click on a
file, its `▾`, its **Viewed** box, or the tags on the title row. Side by side,
the half you click is the side a comment goes on.

## `porta review`: the view from a shell

`porta review` opens Porta on the Review view, whether or not the plugin is on
in your settings. `Esc` leaves you in the IDE.

| Command | Shows |
| --- | --- |
| `porta review` | This branch's review, else local changes, else the last commit |
| `porta review main` | What this branch has that `main` does not (a tag works too) |
| `porta review a1b2c3d` | One commit; `HEAD~2` and the like work too |
| `porta review 42`, `pr 42`, `mr 42` | That pull or merge request, whatever branch you are on; a bare number as long as a short hash (seven digits) is the commit or tag git knows by it, if any |
| `porta review --target=list` | A branch or commit whose name the command would read as something else: an action, or a number |

A pull request's commits are fetched when you do not have them. Your branches
and your working tree are left alone. Without a terminal the command stops with
an error, so a script never waits for it; the
[agent's commands](#porta-review-add-the-same-from-a-shell) work anywhere.

## In the editor

A thread shows on the line it is about **now**:
- For a forge review, the line is translated from the reviewed commit to your
  working copy through `git diff <head> -- <file>`. A thread whose line you
  have since rewritten is not placed; the view still lists it.
- A local thread carries its line's text, and is found by that text nearest
  to where it was.

How much it shows is the `editorDisplay` setting:

| Value | Shows |
| --- | --- |
| `off` | Nothing in the editor |
| `gutter` (default) | `✎` in the gutter's marker column and on the scrollbar stripe. The pointer over it reads the thread in the status bar |
| `summary` | The mark, and the first comment dimmed after the line, beside any blame note |
| `inline` | The mark, and the whole conversation as rows under the line |

The editor's right-click menu adds **Show Conversation on This Line**, which
opens the view on that thread. It also adds **Comment on This Line**, which
opens the view with the reply box aimed at the caret's line. A pull or merge
request takes comments on the lines of the commit under review, so the line is
translated to that commit: one you have changed since is refused, and a file
with unsaved edits asks to be saved first.

The status bar shows the review and how many threads are open: `✎ PR #12 · 3`.

## Local reviews: the format an agent writes

A local review is a directory. Nobody rewrites anybody else's file: a comment
is a new file, and resolving a thread adds a marker file. So an agent and the
IDE can write at the same time with plain file tools.

```text
.porta/reviews/<review>/review.json                  {"title": "…", "base": "main"}   optional
.porta/reviews/<review>/<thread>/thread.json         {"path": "src/A.php", "line": 12, "lineText": "…"}
.porta/reviews/<review>/<thread>/<stamp>--<author>.md one comment; the file is its text
.porta/reviews/<review>/<thread>/resolved            present while the thread is resolved
.porta/reviews/<review>/conversation/<stamp>--<author>.md   review-level comments
```

- `path` is relative to the project root, and `line` is 1-based in the working
  copy. `lineText` is the line's text, which lets the thread follow the line
  when edits move it. `side` may be `"old"` for a line the diff removed; it
  defaults to `"new"`.
- Comments sort by file name, so start the name with a sortable stamp, for
  example `20260929T101500Z--claude.md`.
- `base` is what the view diffs the files against. It defaults to `HEAD`, which
  is what a review of uncommitted work wants.
- Your replies are signed with git's `user.name`.

The IDE notices new files within two seconds. An agent reads your replies back
by listing the thread's directory.

### `porta review add`: the same, from a shell

An agent need not write the files itself:

| Command | Does |
| --- | --- |
| `porta review add src/Cart.php:9 "Use array_sum here." --author=claude` | Start a thread on a line — its text recorded for you — and print the thread's id |
| `porta review reply <thread> "Done."` | Answer a thread |
| `porta review resolve <thread>` / `reopen <thread>` | Resolve it, or undo that |
| `porta review comment "Overall fine."` | Comment on the review itself |
| `porta review list` | Every thread and its answers; `--json` for a program to read |

A message of `-` is read from stdin. `--review <name>` picks the review — by
default the newest on disk, and a first one is named after its author;
`--title` names it in the IDE. Comments are signed with `--author`, else
`$PORTA_REVIEW_AUTHOR`, else git's `user.name`. It finds the project from any
directory inside it. A name that is not one directory under the reviews
directory — a `/`, a `..` — is refused.

A prompt that has an agent review your uncommitted changes this way:

> Review my uncommitted changes. For each finding, run
> `porta review add <file>:<line> "<comment>" --author=claude`. When I say I
> have answered, run `porta review list --json` and act on my replies.

### Through the IDE, with the mcp plugin

With the [mcp plugin](../../mcp/docs/README.md) on, an agent connected to the running IDE
has `review_threads`, and with mcp's `allowPublish` on, `review_reply`,
`review_resolve` and `review_comment`. The line `review_comment` takes is the
file's as it is on disk; on a pull or merge request it is matched to the
reviewed commit's, and refused when you have changed it since, have not saved
the file, or have not fetched that commit (opening the review does).
They work on whichever review the IDE shows — a pull or merge request as
well as a local one — and go through the same path as the view, so a reply
posts as you. A call made while the review is loading waits for it, for up
to thirty seconds.

## Settings

| Key | Default | Meaning |
| --- | --- | --- |
| `provider` | `auto` | `auto`, `github`, `gitlab` or `local` |
| `editorDisplay` | `gutter` | `off`, `gutter`, `summary` or `inline` (above) |
| `showResolved` | `false` | Show resolved threads |
| `diffSplit` | `false` | The old text beside the new, rather than above it |
| `refreshSeconds` | `0` | Re-read a forge review this often; `0` only on demand, on opening the view, after a push or fetch, and on a branch switch |
| `hosts` | — | Self-hosted forges, `host=github` or `host=gitlab`, comma-separated |
| `ghBinary`, `glabBinary` | — | The CLI's path when it is not on `PATH` |
