# RHP

[RHP](https://github.com/vuenice/rhp) is a compiled, statically typed language
of the PHP family, in alpha. This plugin runs its linter and its fixer on the
file you are editing. Bundled with Porta and off by default — turn it on under
**Settings → Plugins → rhp**.

![The rhp page in Settings → Plugins](/screenshots/plugin-rhp.svg)

Porta opens `.rhp` files without it: comment toggling, statement completion and
indentation, colours when the [Tempest](../../tempest/docs/README.md) plugin is
on, and **Run current file** in the Run menu (`Ctrl+Shift+R`). That one uses the `rhp` on your `PATH`, or the **Run/debug
command** under **Settings → Languages → RHP**.

- **RHP: Lint Current File** runs `rhp lint --check`. Type errors, syntax
  errors and style findings are published as editor diagnostics — inline
  messages, gutter and stripe marks, and the Problems panel (`Alt+6`) — and a
  clean run clears them.
- **RHP: Fix Current File** runs `rhp lint`, which reformats the file, applies
  the fixes it knows **and writes the types it infers into the code**. The
  result goes into the open buffer, one `Ctrl+Z` away. It never renames
  anything: over one file, that would break the callers in the others. A file
  with unsaved edits or a syntax error is left alone.

Both also read Rade templates (`.rade`, `.rade.rhp`), and both work in a project
you have not trusted: they run none of its code.

The plugin finds `rhp` through its **rhp binary** setting when you set one, then
your `PATH`. Porta does not install it; get a build from
[RHP's releases](https://github.com/vuenice/rhp/releases), or build it with
cargo. The language still changes its syntax between builds, so a file can
parse with one and not with another.

## Language server

With **Language server** on, Porta starts `rhp lsp` for `.rhp` files: errors as
you type, **Reformat File**, and the file's symbols. It needs an `rhp` that has
that command, which no release does yet. Lint on save then stays quiet, as the
server reports the same errors.

## Settings

| Setting | Default | What it does |
| --- | --- | --- |
| rhp binary | empty | The executable to run; empty finds it on the `PATH` |
| Lint on save | off | Lint each RHP file when you save it (**RHP: Toggle Lint on Save**) |
| Language server | off | Start `rhp lsp` for RHP files |
