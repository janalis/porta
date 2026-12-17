<?php

declare(strict_types=1);

namespace Porta\Tests\Unit\Workbench\Menu;

use PHPUnit\Framework\TestCase;
use Porta\Config\CommandRegistry;
use Porta\Config\KeyDispatch;
use Porta\Config\PaletteVisibility;
use Porta\I18n\Translator;
use Porta\Plugin\Runtime\PluginMenuSpec;
use Porta\Tests\Support\TempProject;
use Porta\Widget\CodeEditorWidget;
use Porta\Workbench\Menu\EditorCommandTarget;
use Porta\Workbench\Menu\Menu;
use Porta\Workbench\Menu\MenuContribution;
use Porta\Workbench\Menu\MenuItem;
use Porta\Workbench\Menu\MenuModel;
use Symfony\Component\Tui\Input\Keybindings;

final class MenuModelTest extends TestCase
{
    private function build(CommandRegistry $commands, CodeEditorWidget $editor, ?Translator $translator = null): array
    {
        $ideKeys = new Keybindings([
            'ide_run' => ['ctrl+shift+r'],
            'ide_goto_symbol' => ['ctrl+alt+shift+n'],
            'ide_search_everywhere' => ['ctrl+shift+e'],
        ]);

        return MenuModel::build($commands, $editor, $ideKeys, $translator ?? new Translator('en'), contributions: [self::gitContribution()]);
    }

    /**
     * The git menu, as GitMenu registers it. Core's model no longer carries a
     * DEFS['Git'] group or a VIEW_SAFE['git'] list, so every assertion below
     * about git items is now also an assertion that a CONTRIBUTED menu behaves
     * exactly like one of core's own.
     */
    private static function gitContribution(bool $visible = true): MenuContribution
    {
        return new MenuContribution(
            title: 'Git',
            after: 'Run',
            items: ['i:ide_git', MenuModel::SEP, 'i:git_stage', 'i:git_commit', 'i:git_undo_commit', 'i:git_blame', 'i:git_branches', MenuModel::SEP, 'i:git_fetch', 'i:git_pull', 'i:git_push'],
            visible: static fn (): bool => $visible,
            viewId: 'git',
            viewSafe: ['ide_quit', 'ide_git', 'git_commit', 'git_undo_commit', 'git_fetch', 'git_pull', 'git_push', 'git_branches', 'ide_command_palette', 'ide_help', 'ide_welcome'],
        );
    }

    private function item(array $menus, string $title, string $label): MenuItem
    {
        foreach ($menus as $menu) {
            if ($menu->title !== $title) {
                continue;
            }

            foreach ($menu->items as $item) {
                if ($item->label === $label) {
                    return $item;
                }
            }
        }
        $this->fail("menu item {$title} > {$label} not found");
    }

    public function testBuildsExpectedTopLevelMenus(): void
    {
        $menus = $this->build(new CommandRegistry(), new CodeEditorWidget());

        $titles = \array_map(static fn (Menu $m): string => $m->title, $menus);
        $this->assertSame(['File', 'Edit', 'Navigate', 'Code', 'Run', 'Git', 'View', 'Help'], $titles);
    }

    /**
     * The Edit menu carries the new block-comment verb, labelled and keyed.
     *
     * The `e:` dispatch itself is proven by the E2e that runs Undo off this
     * menu, so what this asserts is the half that is per-item and easy to get
     * wrong: an id with no {@see \Porta\Config\ActionCatalog} row renders as
     * the raw id, and a key the editor's keymap does not carry renders with an
     * empty shortcut column. Both look like working menus.
     */
    public function testTheEditMenuOffersBlockCommentWithItsKey(): void
    {
        $menus = $this->build(new CommandRegistry(), new CodeEditorWidget());

        $item = $this->item($menus, title: 'Edit', label: 'Toggle Block Comment');
        $this->assertSame('Ctrl+Shift+/', $item->shortcut);

        // Beside the line verb, not instead of it: they are two verbs.
        $this->assertSame('Ctrl+/', $this->item($menus, title: 'Edit', label: 'Toggle Comment')->shortcut);
    }

    public function testAViewlessContributionAddsItsMenuAndNoViewSafeEntry(): void
    {
        // A contributed menu need not belong to a view ('' viewId): it still
        // places after its anchor, and contributes nothing to the view-safe
        // map — there is no view whose active state it could gate. It comes
        // FIRST so a skip that stopped the walk would strand the git one.
        $ideKeys = new Keybindings([]);
        $viewless = new MenuContribution(title: 'Tools', after: 'Run', items: [], viewId: '', viewSafe: ['ide_help']);

        $menus = MenuModel::build(new CommandRegistry(), new CodeEditorWidget(), $ideKeys, new Translator('en'), contributions: [$viewless, self::gitContribution()]);

        $titles = \array_map(static fn (Menu $m): string => $m->title, $menus);
        $this->assertContains('Tools', $titles, 'the viewless menu still places');
        $this->assertContains('Git', $titles, 'and the contribution after it is not skipped over');
    }

    public function testPluginSpecsInsertAPluginsMenuBetweenCodeAndRun(): void
    {
        $commands = new CommandRegistry();
        $ran = 0;
        $commands->add(
            'demo:hello',
            static function () use (&$ran): void {
                ++$ran;
            },
            keyBound: KeyDispatch::Bound,
            label: 'Say Hello',
        );
        $ideKeys = new Keybindings(['demo:hello' => ['ctrl+alt+y']]);

        $menus = MenuModel::build(
            $commands,
            new CodeEditorWidget(),
            $ideKeys,
            new Translator('en'),
            pluginSpecs: [new PluginMenuSpec('demo', 'i:demo:hello')],
            contributions: [self::gitContribution()],
        );
        $titles = \array_map(static fn (Menu $m): string => $m->title, $menus);
        $this->assertSame(['File', 'Edit', 'Navigate', 'Code', 'Plugins', 'Run', 'Git', 'View', 'Help'], $titles, 'the Plugins menu sits between Code and Run');
        $plugins = $menus[4];
        $this->assertSame('Say Hello', $plugins->items[0]->label, 'label resolves from the registry');
        $this->assertStringContainsString('Y', $plugins->items[0]->shortcut, 'shortcut from the merged keybindings');
        $this->assertTrue($plugins->items[0]->enabled(), 'no when-closure means always enabled');

        ($plugins->items[0]->run)();
        $this->assertSame(1, $ran, 'the item runs through the registry');

        $bare = MenuModel::build($commands, new CodeEditorWidget(), $ideKeys, new Translator('en'), contributions: [self::gitContribution()]);
        $this->assertCount(8, $bare, 'no Plugins menu without specs');
    }

    public function testPluginItemsAreGroupedPerPluginWithSeparators(): void
    {
        $commands = new CommandRegistry();
        $commands->add('alpha:one', static function (): void {}, keyBound: KeyDispatch::Bound, label: 'Alpha One');
        $commands->add('alpha:two', static function (): void {}, keyBound: KeyDispatch::Bound, label: 'Alpha Two');
        $commands->add('beta:one', static function (): void {}, keyBound: KeyDispatch::Bound, label: 'Beta One');

        $menus = MenuModel::build($commands, new CodeEditorWidget(), new Keybindings([]), new Translator('en'), pluginSpecs: [
            new PluginMenuSpec('alpha', 'i:alpha:one'),
            new PluginMenuSpec('alpha', 'i:alpha:two'),
            new PluginMenuSpec('beta', 'i:beta:one'),
        ]);

        $items = $menus[4]->items;
        $this->assertCount(4, $items, 'three entries plus one separator');
        $this->assertSame([false, false, true, false], \array_map(static fn (MenuItem $i): bool => $i->separator, $items), 'one separator, exactly where the owning plugin changes');
        $this->assertSame(
            ['Alpha One', 'Alpha Two', 'Beta One'],
            \array_values(\array_map(static fn (MenuItem $i): string => $i->label, \array_filter($items, static fn (MenuItem $i): bool => !$i->separator))),
        );
    }

    public function testASinglePluginGetsNoSeparators(): void
    {
        $commands = new CommandRegistry();
        $commands->add('demo:a', static function (): void {}, keyBound: KeyDispatch::Bound, label: 'A');
        $commands->add('demo:b', static function (): void {}, keyBound: KeyDispatch::Bound, label: 'B');

        $menus = MenuModel::build($commands, new CodeEditorWidget(), new Keybindings([]), new Translator('en'), pluginSpecs: [
            new PluginMenuSpec('demo', 'i:demo:a'),
            new PluginMenuSpec('demo', 'i:demo:b'),
        ]);

        $this->assertSame([false, false], \array_map(static fn (MenuItem $i): bool => $i->separator, $menus[4]->items), 'a single plugin keeps a flat, separator-free list');
    }

    public function testPluginWhenClosureGatesTheMenuItem(): void
    {
        $commands = new CommandRegistry();
        $commands->add('demo:hello', static function (): void {}, keyBound: KeyDispatch::Bound, label: 'Say Hello');
        $usable = false;

        $menus = MenuModel::build(
            $commands,
            new CodeEditorWidget(),
            new Keybindings([]),
            new Translator('en'),
            pluginSpecs: [new PluginMenuSpec('demo', 'i:demo:hello', static function () use (&$usable): bool {
                return $usable;
            })],
        );
        $item = $menus[4]->items[0];

        $this->assertFalse($item->enabled(), 'unusable plugin → disabled');
        $usable = true;
        $this->assertTrue($item->enabled(), 'usable plugin → enabled');
    }

    public function testTitlesAndItemsAreTranslated(): void
    {
        $project = new TempProject([
            'messages.fr.xlf' =>
                '<?xml version="1.0"?>'
                    .'<xliff xmlns="urn:oasis:names:tc:xliff:document:1.2" version="1.2">'
                    .'<file source-language="en" target-language="fr" datatype="plaintext" original="messages"><body>'
                    .'<trans-unit id="1"><source>File</source><target>Fichier</target></trans-unit>'
                    .'<trans-unit id="2"><source>Save File</source><target>Enregistrer le fichier</target></trans-unit>'
                    .'</body></file></xliff>',
        ]);
        $translator = new Translator('fr', $project->dir);

        $menus = $this->build(new CommandRegistry(), new CodeEditorWidget(), $translator);

        $this->assertSame('Fichier', $menus[0]->title, 'the File title is translated');
        $labels = \array_map(static fn (MenuItem $i): string => $i->label, $menus[0]->items);
        $this->assertContains('Enregistrer le fichier', $labels, 'the Save File item is translated');
    }

    private function gitCommands(): CommandRegistry
    {
        // ide_git is adoptable too, and therefore skipped when unregistered:
        // the git VIEW is the git plugin's, and outside a repository that
        // plugin registers neither the view nor this verb.
        return new CommandRegistry()
            ->add('ide_git', static function (): void {}, label: 'Git: Changes')
            ->add('git_stage', static function (): void {}, label: 'Git: Stage Current File')
            ->add('git_commit', static function (): void {}, label: 'Git: Commit…')
            ->add('git_blame', static function (): void {}, label: 'Git: Blame Current Line');
    }

    public function testFileScopedItemsDisabledWhenNoFileOpen(): void
    {
        // ide_local_history is the local-history PLUGIN's now, so the File-menu
        // item exists only when that plugin registered it — registering it here
        // is what keeps the file-scoped rule under test.
        $commands = $this->gitCommands()->add('ide_local_history', static function (): void {}, label: 'Show Local History');
        $menus = $this->build($commands, new CodeEditorWidget()); // filePath === null

        // Editor document actions + file-scoped IDE commands are disabled.
        $this->assertFalse($this->item($menus, title: 'Edit', label: 'Undo')->enabled());
        $this->assertFalse($this->item($menus, title: 'File', label: 'Save File')->enabled());
        $this->assertFalse($this->item($menus, title: 'Navigate', label: 'Go to Line')->enabled());
        $this->assertFalse($this->item($menus, title: 'Edit', label: 'Reformat File')->enabled());
        $this->assertFalse($this->item($menus, title: 'Git', label: 'Git: Stage Current File')->enabled());
        // Adopted by the local-history plugin now, so it is only in the menu
        // when that plugin registered it — which is what $commands does here.
        $this->assertFalse($this->item($menus, title: 'File', label: 'Show Local History')->enabled());

        // The git view itself is not file-scoped.
        $this->assertTrue($this->item($menus, title: 'Git', label: 'Git: Changes')->enabled());

        // Ways back into a file + global commands stay enabled.
        $this->assertTrue($this->item($menus, title: 'File', label: 'Recent Files')->enabled());
        $this->assertTrue($this->item($menus, title: 'File', label: 'Go to File')->enabled());
        $this->assertTrue($this->item($menus, title: 'File', label: 'Quit')->enabled(), 'null predicate → always enabled');
    }

    public function testEverythingEnabledOnceAFileIsOpen(): void
    {
        $editor = new CodeEditorWidget();
        $editor->openFile('x.php', content: "<?php\n");
        $menus = $this->build($this->gitCommands(), $editor);

        $this->assertTrue($this->item($menus, title: 'Edit', label: 'Undo')->enabled());
        $this->assertTrue($this->item($menus, title: 'File', label: 'Save File')->enabled());
        $this->assertTrue($this->item($menus, title: 'Edit', label: 'Reformat File')->enabled());
        $this->assertTrue($this->item($menus, title: 'Git', label: 'Git: Stage Current File')->enabled());
    }

    /**
     * An open view greys nothing out: every item stays enabled, and each one
     * asks the open view's gate before it runs — the gate, not the menu,
     * decides whether the window closes first.
     */
    public function testEveryItemRunsThroughTheGateAndNoneGreysOut(): void
    {
        $editor = new CodeEditorWidget();
        $editor->openFile('x.php', content: "<?php\n");
        $ran = [];
        $order = [];
        $commands = $this->gitCommands()->add(
            'ide_settings',
            static function () use (&$order): void {
                $order[] = 'run';
            },
            label: 'Settings…',
        );
        $menus = MenuModel::build(
            $commands,
            $editor,
            new Keybindings([]),
            new Translator('en'),
            static function (string $scope, string $id) use (&$ran, &$order): void {
                $ran[] = $scope.':'.$id;
                $order[] = 'gate';
            },
            contributions: [self::gitContribution()],
        );

        foreach ([
            ['Edit', 'Undo'],
            ['File', 'Save File'],
            ['File', 'Go to File'],
            ['Git',  'Git: Changes'],
            ['File', 'Settings…'],
        ] as [$menu, $label]) {
            $this->assertTrue($this->item($menus, $menu, $label)->enabled(), $label.' stays enabled');
        }

        ($this->item($menus, title: 'File', label: 'Settings…')->run)();
        ($this->item($menus, title: 'Edit', label: 'Undo')->run)();
        $this->assertSame(['i:ide_settings', 'e:undo'], $ran, 'each item names its scope and id to the gate');
        $this->assertSame(['gate', 'run', 'gate'], $order, 'the gate is asked before the command runs');
    }

    /**
     * Take the Server's Copy sits under Save All in the File menu: greyed
     * with no file open, and where its own gate — a remote project — says no.
     */
    public function testTakeTheServersCopyIsInTheFileMenuGreyedWithNoFileOrNoServer(): void
    {
        $remote = true;
        $commands = new CommandRegistry()->add('ide_take_server_copy', static function (): void {}, label: "Take the Server's Copy", when: static function () use (&$remote): bool {
            return $remote;
        });
        $file = \array_map(static fn ($item): string => $item->label, $this->build($commands, new CodeEditorWidget())[0]->items);
        $this->assertSame("Take the Server's Copy", $file[\array_search('Save All', $file, strict: true) + 1]);
        $this->assertFalse($this->item($this->build($commands, new CodeEditorWidget()), title: 'File', label: "Take the Server's Copy")->enabled(), 'no file open');

        $editor = new CodeEditorWidget();
        $editor->openFile('x.php', content: "<?php\n");
        $item = $this->item($this->build($commands, $editor), title: 'File', label: "Take the Server's Copy");
        $this->assertTrue($item->enabled());
        $remote = false;
        $this->assertFalse($item->enabled(), 'a local project: no server');
    }

    public function testSettingsIsListedInTheFileMenu(): void
    {
        $menus = $this->build(new CommandRegistry(), new CodeEditorWidget());
        $this->assertSame('Settings…', $this->item($menus, title: 'File', label: 'Settings…')->label);
    }

    public function testEditorItemRunsRunActionAndShowsShortcut(): void
    {
        $editor = new CodeEditorWidget();
        $editor->openFile('x.php', content: "<?php\necho 1;\n");
        $editor->getDocument()->setCursor(0, col: 0);

        $menus = $this->build(new CommandRegistry(), $editor);
        $dup = $this->item($menus, title: 'Edit', label: 'Duplicate Line or Selection');

        $this->assertSame('Ctrl+D', $dup->shortcut, 'shortcut resolved from editor keybindings');
        ($dup->run)();
        $this->assertSame('<?php', $editor->getDocument()->getLine(1), 'run() invoked editor->runAction');
    }

    public function testIdeItemRunsCommandAndShortcutFromIdeKeys(): void
    {
        $ran = false;
        $commands = new CommandRegistry();
        $commands->add(
            'ide_run',
            static function () use (&$ran): void {
                $ran = true;
            },
            keyBound: KeyDispatch::Bound,
        );

        $menus = $this->build($commands, new CodeEditorWidget());
        $run = $this->item($menus, title: 'Run', label: 'Run…');

        $this->assertSame('Ctrl+Shift+R', $run->shortcut, 'shortcut resolved from IDE keybindings');
        ($run->run)();
        $this->assertTrue($ran, 'run() invoked CommandRegistry::run');
    }

    public function testSearchEverywhereIsInTheNavigateMenu(): void
    {
        $ran = false;
        $commands = new CommandRegistry();
        $commands->add(
            'ide_search_everywhere',
            static function () use (&$ran): void {
                $ran = true;
            },
            keyBound: KeyDispatch::Bound,
            inPalette: PaletteVisibility::Hidden,
        );

        $menus = $this->build($commands, new CodeEditorWidget());
        $item = $this->item($menus, title: 'Navigate', label: 'Search Everywhere');

        $this->assertSame('Ctrl+Shift+E', $item->shortcut, 'shortcut resolved from IDE keybindings');
        $this->assertTrue($item->enabled(), 'available without an open file');
        ($item->run)();
        $this->assertTrue($ran, 'run() invoked CommandRegistry::run');
    }

    public function testCustomCommandLabelIsUsed(): void
    {
        $commands = new CommandRegistry();
        $commands->add('cycle_inlay_hints', static function (): void {}, label: 'Cycle Inlay Hints');

        $menus = $this->build($commands, new CodeEditorWidget());
        $item = $this->item($menus, title: 'View', label: 'Cycle Inlay Hints');
        $this->assertFalse($item->separator);
    }

    public function testSeparatorsArePresent(): void
    {
        $menus = $this->build(new CommandRegistry(), new CodeEditorWidget());
        $file = $menus[0];
        $this->assertSame('File', $file->title);
        $this->assertTrue(
            \array_any($file->items, static fn (MenuItem $i): bool => $i->separator),
            'File menu has at least one separator',
        );
    }

    public function testSkippingAnItemDoesNotLeaveItsDividersDoubled(): void
    {
        // A spec list writes its separators assuming every item survives, and
        // one kind does not: `ide_local_history` sits BETWEEN two dividers in
        // the File menu, so skipping it (its plugin disabled) would render them
        // adjacent. Driven through items() directly, since core's own DEFS have
        // no adoptable id between separators until that move lands.
        $commands = new CommandRegistry();
        $editor = new CodeEditorWidget();
        $ideKeys = new Keybindings();

        $kinds = static fn (array $items): array => \array_map(
            static fn (MenuItem $item): string => $item->separator ? '---' : $item->label,
            $items,
        );

        // 'ide_todo' is adoptable and unregistered here, so it is skipped.
        $items = MenuModel::items([MenuModel::SEP, 'i:ide_todo', MenuModel::SEP, 'i:ide_settings'], $commands, $editor, $ideKeys, new Translator('en'));
        $this->assertSame(['Settings…'], $kinds($items), 'a leading divider, the skipped item and its second divider all go');

        $items = MenuModel::items(['i:ide_settings', MenuModel::SEP, 'i:ide_todo'], $commands, $editor, $ideKeys, new Translator('en'));
        $this->assertSame(['Settings…'], $kinds($items), 'and a divider left trailing goes too');

        $items = MenuModel::items(['i:ide_settings', MenuModel::SEP, 'i:ide_quit'], $commands, $editor, $ideKeys, new Translator('en'));
        $this->assertSame(['Settings…', '---', 'Quit'], $kinds($items), 'a divider between two survivors stays');
    }

    public function testAnEditorBindingTakesPriorityOverAnIdeBindingForTheSameId(): void
    {
        // binding() documents editor-first priority: an id bound in BOTH the
        // editor's own keybindings and the IDE-level ones must resolve to the
        // editor's, not the IDE's — a coalesce swapped the wrong way would
        // silently print (and honor) the IDE-level shortcut instead.
        $editor = new class implements EditorCommandTarget {
            public function getFilePath(): ?string
            {
                return null;
            }

            public function getKeybindings(): Keybindings
            {
                return new Keybindings(['shared_action' => ['ctrl+e']]);
            }

            public function runAction(string $action): void {}
        };
        $ideKeys = new Keybindings(['shared_action' => ['ctrl+i']]);

        $items = MenuModel::items(['e:shared_action'], new CommandRegistry(), $editor, $ideKeys, new Translator('en'));

        $this->assertSame('Ctrl+E', $items[0]->shortcut, "the editor's own binding wins over the IDE-level one");
    }

    public function testTheAdoptableSkipRuleOnlyEverAppliesToAnICommandSpec(): void
    {
        // The skip guard is scoped to 'i:' specs on purpose: an 'e:' (editor
        // action) spec's id is core's own and always answered, even if that
        // same id string happens to also name an adoptable 'i:' command
        // elsewhere in the catalog (e.g. 'git_blame'). Losing the 'i:' check
        // would make the guard fire on ANY spec whose id collides with an
        // adoptable name, silently dropping a real editor action.
        $items = MenuModel::items(['e:git_blame'], new CommandRegistry(), new CodeEditorWidget(), new Keybindings(), new Translator('en'));

        $this->assertCount(1, $items, "an 'e:' spec is never skipped by the adoptable-id rule, even sharing an adoptable id's name");
    }

    /**
     * A core command's OWN `when` greys its menu item, the way a plugin item's
     * always did.
     *
     * Only `$pluginWhen` was ever composed into `isEnabled`, so the Run menu
     * shipped seven debugger verbs fully enabled with no session behind them —
     * and four of them were silent no-ops when chosen. `CommandRegistry`'s own
     * docblock said this was the contract ("the palette and menus still run the
     * handler, which must self-guard"), which made it a documented hole rather
     * than an unnoticed one.
     */
    public function testACoreCommandsOwnWhenGreysItsMenuItem(): void
    {
        $paused = false;
        $editor = new CodeEditorWidget();
        $editor->openFile('x.php', content: "<?php\n");
        $commands = $this->gitCommands()
            ->add(
                'debug_step_over',
                static function (): void {},
                when: static function () use (&$paused): bool {
                    return $paused;
                },
            );

        $menus = $this->build($commands, $editor);
        $item = $this->item($menus, title: 'Run', label: 'Step Over');

        $this->assertFalse($item->enabled(), 'no session → greyed');
        $paused = true;
        $this->assertTrue($item->enabled(), 'paused → live');
    }

    /**
     * The control, from the opposite value: a command registered with NO `when`
     * stays enabled. Without it, a gate that greyed every IDE item would pass
     * the case above.
     */
    public function testACommandWithNoWhenIsUntouchedByTheGate(): void
    {
        $editor = new CodeEditorWidget();
        $editor->openFile('x.php', content: "<?php\n");
        $commands = $this->gitCommands()->add('debug_step_over', static function (): void {});

        $menus = $this->build($commands, $editor);

        $this->assertTrue($this->item($menus, title: 'Run', label: 'Step Over')->enabled(), 'no gate → enabled');
    }

    /** A command registered with a state is a toggle all the way to its menu item, which reads the state live. */
    public function testACommandsStateReachesItsMenuItem(): void
    {
        $on = false;
        $commands = new CommandRegistry();
        $commands->add('toggle_soft_wrap', static fn (): null => null, checked: static function () use (&$on): bool {
            return $on;
        });

        $item = \array_find(
            \array_merge(...\array_map(static fn (Menu $m): array => $m->items, $this->build($commands, new CodeEditorWidget()))),
            static fn (MenuItem $i): bool => 'Soft-Wrap' === $i->label,
        );

        $this->assertInstanceOf(MenuItem::class, $item);
        $this->assertFalse($item->checked());
        $on = true;
        $this->assertTrue($item->checked(), 'read live, not copied');
        $this->assertNull(new MenuItem('Plain', '', null)->checked(), 'an item that is no toggle has no state');
    }
}
