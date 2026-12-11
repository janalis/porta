<?php

declare(strict_types=1);

namespace Porta\Tests\Unit\Search;

use PHPUnit\Framework\TestCase;
use Porta\Search\ProjectSearch;
use Porta\Search\ProjectSearchController;
use Porta\Search\SearchOption;
use Porta\Tests\Support\FakeRemoteTransport;
use Porta\Tests\Support\Probe;
use Porta\Tests\Support\PumpsLoop;
use Porta\Tests\Support\StatusReads;
use Porta\Tests\Support\TempProject;
use Porta\Workbench\Dock\DockToolTab;

/**
 * Find in Files' Replace All on a remote project: what the server's search
 * listed is fetched before it is rewritten, a list that may be short asks
 * first, and what could not be fetched is named, never written.
 */
final class ProjectSearchRemoteReplaceTest extends TestCase
{
    use PumpsLoop;
    use RunsProjectSearch;
    use StatusReads;

    /**
     * A remote project whose server holds $files, none of them here yet, and
     * Find in Files open on it.
     *
     * @param array<string, string> $files
     *
     * @return array{TempProject, TempProject, FakeRemoteTransport, ProjectSearchController} the server, the copy here (held: gone, its folder goes), the transport, the controller
     */
    private function onAServer(array $files): array
    {
        $server = new TempProject($files);
        $cache = new TempProject();
        $transport = new FakeRemoteTransport($server->dir);
        $remote = $transport->filesystem($cache->dir);
        $remote->listed($cache->dir);
        $controller = $this->controller($cache->dir, $remote);
        $controller->open();

        return [$server, $cache, $transport, $controller];
    }

    public function testAReplaceOverFilesNeverFetchedFetchesThemFirst(): void
    {
        [$server, $cache, $transport, $controller] = $this->onAServer(['a.php' => "<?php // needle\n", 'sub/b.php' => "<?php // needle\n"]);
        $controller->search('needle');
        $this->awaitModalShows('b.php');
        $this->assertSame('', \file_get_contents($cache->path('sub/b.php')), 'never listed: a placeholder now');
        $transport->hold = true;

        $controller->replaceAll('found');

        $this->assertSame('', \file_get_contents($cache->path('a.php')), 'not yet: nothing to replace in');
        $this->assertSame('Fetching 2 files from the server — the replace runs once they are here', $this->flashText($this->statusBar));
        $transport->release();

        $this->assertSame("<?php // found\n", \file_get_contents($server->path('a.php')), 'replaced, and sent');
        $this->assertSame("<?php // found\n", \file_get_contents($server->path('sub/b.php')));
        $this->assertCount(1, \array_filter($transport->calls, static fn (string $call): bool => 'put a.php' === $call), 'once');
    }

    public function testAReplaceNeverFetchesASnapshot(): void
    {
        $server = new TempProject(['.porta/history/ab/1.snap' => "<?php // needle\n"]);
        $cache = new TempProject();
        $transport = new FakeRemoteTransport($server->dir);
        $remote = $transport->filesystem($cache->dir);
        $remote->listed($cache->dir);
        $controller = $this->controller($cache->dir, $remote);
        $controller->openInFolder($cache->path('.porta/history'));
        $controller->search('needle');
        $this->awaitModalShows('1.snap');
        $transport->calls = [];

        $controller->replaceAll('found');

        $this->assertSame([], \array_values(\array_filter($transport->calls, static fn (string $call): bool => \str_starts_with($call, 'fetch'))));
        $this->assertStringContainsString('Not replaced in local history', $this->statusRow($this->statusBar, columns: 200));
    }

    public function testARemoteSearchThatMayBeShortSaysSo(): void
    {
        $server = new TempProject(['a.php' => "<?php\n// needle\n"]);
        $cache = new TempProject(['big.php' => "<?php\n// needle\n".\str_repeat('x', times: 1_100_000)]); // opened here, too large for the built-in engine
        $transport = new FakeRemoteTransport($server->dir);
        $remote = $transport->filesystem($cache->dir);
        $remote->listed($cache->dir);
        $controller = $this->controller($cache->dir, $remote);
        $controller->open();

        $controller->search("<?php\n// needle");
        $warned = fn (string $text): bool => \array_any($this->log->entries(), static fn (array $entry): bool => \str_ends_with($entry['text'], $text));
        $this->await(static fn (): bool => $warned(' only the files opened here were'), what: 'the warning');
        $this->assertTrue($warned(' 1 file over 1 MiB was not searched'), 'nor the large one opened here');

        $transport->dropsGrep = true;
        $controller->search('needle');
        $this->awaitModalShows('a.php');
        $this->await(fn (): bool => \str_contains($this->statusRow($this->statusBar, columns: 200), 'some results may be missing'), timeout: 5.0, what: 'the dropped search said');
        $this->assertFalse(Probe::get(Probe::object($controller, 'projectSearch'), property: 'localOnly'), 'the server answered this one');

        $transport->dropsGrep = false;
        $controller->search('needle');
        $this->awaitModalShows('a.php');
        $search = Probe::object($controller, 'projectSearch');
        $this->assertInstanceOf(ProjectSearch::class, $search);
        $this->assertFalse($search->serverSearchFailed(), 'nor failed this one');
    }

    private function shortSearchOnAServer(): array
    {
        [$server, $cache, $transport, $controller] = $this->onAServer(['a.php' => "<?php // needle\n"]);
        $transport->dropsGrep = true; // the server's grep cut short: the list may not be whole
        $controller->search('needle');
        $this->awaitModalShows('a.php');
        $this->await(fn (): bool => \str_contains($this->statusRow($this->statusBar, columns: 300), 'some results may be missing'), timeout: 5.0, what: 'the short search said');

        return [$server, $controller, $cache, $transport];
    }

    private function asked(string $what): int
    {
        return \count(\array_filter($this->log->entries(), static fn (array $entry): bool => \str_ends_with($entry['text'], $what)));
    }

    public function testAConfirmToReplaceDoesNotConfirmADelete(): void
    {
        [$server, $controller, $cache] = $this->shortSearchOnAServer();
        $controller->replaceAll('found');
        $this->assertSame(1, $this->asked('Alt+A again to replace what is listed'));

        $controller->replaceAll('');

        $this->assertSame(1, $this->asked('Alt+A again to DELETE every match listed: the replacement is empty'), 'asked again, for the delete');
        $this->assertSame("<?php // needle\n", \file_get_contents($server->path('a.php')), 'nothing deleted yet');
        $this->assertFileExists($cache->path('a.php'));
    }

    public function testAListTakenBackFromItsTabAsksAsItsSearchDid(): void
    {
        [$server, $controller, $cache, $transport] = $this->shortSearchOnAServer();
        $controller->promoteToPane();
        $short = $this->dock->activeTool();
        $this->assertInstanceOf(DockToolTab::class, $short);
        $controller->open();
        $transport->dropsGrep = false;
        $controller->search('needle'); // the same files, the whole list this time
        $this->awaitModalShows('a.php');
        $controller->replaceAll(''); // asked: a delete
        $this->assertSame(1, $this->asked('Alt+A again to DELETE every match — the replacement is empty'));

        $controller->adopt($short);
        $controller->replaceAll('');

        $this->assertSame(1, $this->asked('Alt+A again to DELETE every match listed: the replacement is empty'), 'the confirm given before it was taken back is not its — and the short list says why');
        $controller->replaceAll('found');
        $this->assertSame(1, $this->asked('Alt+A again to replace what is listed'), 'the short list asks to replace too');
        $this->assertSame("<?php // needle\n", \file_get_contents($server->path('a.php')));
        $this->assertFileExists($cache->path('a.php'));
    }

    public function testATabSearchedAgainWholeNoLongerAsks(): void
    {
        [$server, $controller, $cache, $transport] = $this->shortSearchOnAServer();
        $controller->promoteToPane();
        $transport->dropsGrep = false;
        $greps = static fn (): int => \count(\array_keys($transport->calls, 'run grep', strict: true));
        $before = $greps();

        $controller->rerun(); // into the tab, the modal closed
        $this->await(static fn (): bool => $greps() > $before, what: 'the rerun');
        $this->pump(0.5);
        $tab = $this->dock->activeTool();
        $this->assertInstanceOf(DockToolTab::class, $tab);
        $controller->adopt($tab); // switched away and back
        $controller->replaceAll('found');

        $this->await(static fn (): bool => "<?php // found\n" === \file_get_contents($server->path('a.php')), what: 'replaced at once');
        $this->assertFileExists($cache->path('a.php'));
    }

    public function testANewSearchCancelsAReplaceWaitingOnFetches(): void
    {
        [$server, $cache, $transport, $controller] = $this->onAServer(['a.php' => "<?php // needle\n", 'b.php' => "<?php // other needle\n"]);
        $controller->search('needle');
        $this->awaitModalShows('b.php');
        $transport->hold = true;
        $controller->replaceAll('found');
        $this->await(fn (): bool => \str_contains($this->statusRow($this->statusBar, columns: 300), 'Fetching 2 files'), what: 'the replace waiting');

        $controller->search('other');
        $transport->release();
        $this->awaitModalShows('other needle');
        $this->pump(0.3);

        $this->assertSame(["<?php // needle\n", "<?php // other needle\n"], [\file_get_contents($server->path('a.php')), \file_get_contents($server->path('b.php'))], 'nothing replaced');
        $this->assertSame(0, $this->asked('Replaced in 2 files') + $this->asked('Replaced in 1 file'));
        $this->assertFileExists($cache->path('a.php'));
    }

    public function testAReplaceFetchesAndNamesOnlyTheFilesItRewrites(): void
    {
        [$server, $cache, $transport, $controller] = $this->onAServer(['a.php' => "<?php // needle\n", 'b.php' => "<?php // needle\n"]);
        $controller->search('needle');
        $this->awaitModalShows('b.php');
        $transport->hold = true;
        $transport->fail['a.php'] = 'permission denied';
        $controller->replaceAll('found'); // asks for both…
        $controller->replaceAll('found', excluded: [0]); // …then a.php's match left out: b.php only

        $transport->release();

        $this->await(static fn (): bool => "<?php // found\n" === \file_get_contents($server->path('b.php')), what: 'b.php replaced');
        $this->pump(0.3);
        $this->assertSame(0, $this->asked('Not replaced in a.php: they could not be fetched from the server'), 'the first try\'s refusal is not this one\'s');
        $this->assertSame("<?php // needle\n", \file_get_contents($server->path('a.php')));
        $before = \count(\array_keys($transport->calls, 'fetch a.php', strict: true));
        $transport->fail['a.php'] = 'permission denied';
        $controller->replaceAll('found', excluded: [0]);
        $this->pump(0.3);
        $this->assertCount($before, \array_keys($transport->calls, 'fetch a.php', strict: true), 'a file all left out is not fetched');
        $this->assertSame(0, $this->asked('Not replaced in a.php: they could not be fetched from the server'), 'nor named');
        $this->assertFileExists($cache->path('a.php'));
    }

    public function testAReplaceOverAListThatMayBeShortAsksFirst(): void
    {
        [$server, $controller, $cache] = $this->shortSearchOnAServer();

        $controller->replaceAll('found');

        $asked = fn (): bool => \array_any(
            $this->log->entries(),
            static fn (array $entry): bool => (
                \str_contains($entry['text'], 'The list may be incomplete (The search on the server may not have read everything')
                && \str_ends_with($entry['text'], 'Alt+A again to replace what is listed')
            ),
        );
        $this->await($asked, what: 'the ask, once the file is here');
        $this->assertSame("<?php // needle\n", \file_get_contents($server->path('a.php')), 'not yet');

        $controller->replaceAll('found');

        $this->assertSame("<?php // found\n", \file_get_contents($server->path('a.php')), 'asked again: replaced');
    }

    public function testAnEmptyReplacementOverAListThatMayBeShortAsksOnceForBoth(): void
    {
        [$server, $controller, $cache] = $this->shortSearchOnAServer();

        $controller->replaceAll('');
        $this->await(fn (): bool => \array_any($this->log->entries(), static fn (array $entry): bool => \str_ends_with(
            $entry['text'],
            'Alt+A again to DELETE every match listed: the replacement is empty',
        )), what: 'one ask, both reasons');
        $controller->replaceAll('');

        $this->assertSame("<?php // \n", \file_get_contents($server->path('a.php')), 'asked once: deleted');
    }

    public function testAReplaceWhoseFilesTheServerWouldNotSendWritesNone(): void
    {
        [$server, $cache, $transport, $controller] = $this->onAServer(['a.php' => "<?php // needle\n"]);
        $controller->toggleOption(SearchOption::Regex);
        $controller->search('^(?:<\?php)?');
        $this->awaitModalShows('a.php');
        $transport->fail['a.php'] = 'permission denied';
        $controller->replaceAll('#'); // asks first: the server's grep did not run this one, so the list may be short
        $this->await(fn (): bool => \str_contains($this->statusRow($this->statusBar, columns: 300), 'Alt+A again'), what: 'the ask');
        $transport->fail['a.php'] = 'permission denied'; // a new ask asks for it again: refused again

        $controller->replaceAll('#');

        $this->await(fn (): bool => \str_contains($this->statusRow($this->statusBar, columns: 300), 'Not replaced in a.php: they could not be fetched from the server'), what: 'named');
        $this->assertSame('', \file_get_contents($cache->path('a.php')), 'the placeholder untouched');
        $this->assertSame("<?php // needle\n", \file_get_contents($server->path('a.php')));
    }

    public function testAReplaceRefusedItsOnlyFileNamesItAndTheNextAsksAgain(): void
    {
        [$server, $cache, $transport, $controller] = $this->onAServer(['a.php' => "<?php // needle\n"]);
        $controller->search('needle');
        $this->awaitModalShows('a.php');
        $transport->fail['a.php'] = 'permission denied';

        $controller->replaceAll('found');

        $this->await(fn (): bool => \str_contains($this->statusRow($this->statusBar, columns: 300), 'Not replaced in a.php: they could not be fetched from the server'), what: 'named');
        $this->assertFalse(\array_any($this->log->entries(), static fn (array $entry): bool => \str_ends_with($entry['text'], 'Nothing to replace')), 'not nothing');

        $controller->replaceAll('found'); // the server sends it now

        $this->await(static fn (): bool => "<?php // found\n" === \file_get_contents($server->path('a.php')), what: 'asked for again, and replaced');
    }

    public function testAReplaceRunsOverWhatCameAndNamesWhatTheServerWouldNotSend(): void
    {
        [$server, $cache, $transport, $controller] = $this->onAServer(['a.php' => "<?php // needle\n", 'b.php' => "<?php // needle\n"]);
        $controller->search('needle');
        $this->awaitModalShows('b.php');
        $transport->hold = true;
        $transport->fail['a.php'] = 'permission denied';

        $controller->replaceAll('found');
        $transport->release();

        $this->assertSame("<?php // found\n", \file_get_contents($server->path('b.php')), 'what came: replaced, and sent');
        $this->assertSame("<?php // needle\n", \file_get_contents($server->path('a.php')), 'what did not: left as it is there');
        $this->assertSame('', \file_get_contents($cache->path('a.php')), 'and here, a placeholder still');
        $this->assertStringContainsString('Not replaced in a.php: they could not be fetched from the server', $this->statusRow($this->statusBar, columns: 300));
        $this->assertCount(1, \array_filter($transport->calls, static fn (string $call): bool => 'fetch a.php' === $call), 'not asked for again');
    }

    public function testAReplaceWhoseFetchesAnswerAtOnceRunsOnce(): void
    {
        [$server, $cache, $transport, $controller] = $this->onAServer(['a.php' => "<?php // needle\n"]);
        $controller->search('needle');
        $this->awaitModalShows('a.php');

        $controller->replaceAll('more needle');

        $this->assertSame("<?php // more needle\n", \file_get_contents($server->path('a.php')), 'once — a second pass would say "more more needle"');
        $this->assertSame('Replaced in 1 file', $this->flashText($this->statusBar), 'not a stale "fetching" over it');
    }
}
