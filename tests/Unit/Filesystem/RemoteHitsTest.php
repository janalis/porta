<?php

declare(strict_types=1);

namespace Porta\Tests\Unit\Filesystem;

use PHPUnit\Framework\TestCase;
use Porta\Editor\BufferManager;
use Porta\Filesystem\ProjectLocation;
use Porta\Filesystem\RemoteFilesystem;
use Porta\Filesystem\RemoteSpec;
use Porta\Filesystem\RemoteTransport;
use Porta\Filesystem\RemoteTransportSource;
use Porta\I18n\Translator;
use Porta\Search\FileIndex;
use Porta\Tests\Support\FakeRemoteTransport;
use Porta\Tests\Support\PumpsLoop;
use Porta\Tests\Support\TempProject;
use Porta\Tests\Support\TestTui;
use Porta\Ui\Glyphs;
use Porta\Widget\StatusBarWidget;
use Porta\Workbench\Notifier;
use Symfony\Component\EventDispatcher\EventDispatcher;

/**
 * What the server's grep finds and a tool waits for: a hit in a folder never
 * listed here lands as a placeholder, and whoever watches its fetch is told
 * beside whoever else waits for it — never in their place.
 */
final class RemoteHitsTest extends TestCase
{
    use PumpsLoop;

    /** Held for the test's length: dropped, a TempProject deletes its tree. */
    private TempProject $server;
    private TempProject $cache;
    private FakeRemoteTransport $transport;
    private RemoteFilesystem $files;

    protected function setUp(): void
    {
        $this->server = new TempProject(['src/App.php' => "<?php // server\n", 'lib/Gone.php' => "<?php\n"]);
        $this->cache = new TempProject();
        $this->transport = new FakeRemoteTransport($this->server->dir);
        $this->files = $this->transport->filesystem($this->cache->dir);
    }

    public function testAHitInAFolderNeverListedLandsAsAPlaceholder(): void
    {
        $this->cache->write('mine.php', content: 'here');
        $this->transport->hold = true;
        $this->files->dumpFile($this->cache->path('lib/Gone.php'), content: 'x');
        $this->files->remove($this->cache->path('lib/Gone.php'));

        $this->files->found(['src/App.php', 'src/App.php', 'mine.php', 'lib/Gone.php', '.porta/history/x.snap']);

        $this->assertSame('', \file_get_contents($this->cache->path('src/App.php')), 'a placeholder, its content on the server');
        $this->assertSame('here', \file_get_contents($this->cache->path('mine.php')), 'what is here stays');
        $this->assertFileDoesNotExist($this->cache->path('lib/Gone.php'), 'removed here, its removal on its way');
        $this->assertFileDoesNotExist($this->cache->path('.porta/history/x.snap'), "Porta's own state is never the server's");
        $this->transport->release();
        $this->assertFileDoesNotExist($this->server->path('lib/Gone.php'), 'and it landed');
        $this->transport->calls = [];

        $opened = false;
        $this->assertFalse($this->files->available($this->cache->path('src/App.php'), static function () use (&$opened): void {
            $opened = true;
        }), 'opened, it is fetched');
        $this->assertTrue($opened);
        $this->assertSame("<?php // server\n", \file_get_contents($this->cache->path('src/App.php')));
        $this->assertSame(['fetch src/App.php'], $this->transport->calls);
    }

    public function testALocalProjectsHitsLandNothingAndWriteNoIndex(): void
    {
        $project = new TempProject(['a.php' => "<?php\n"]);
        $local = new RemoteFilesystem(
            new ProjectLocation(),
            $project->dir,
            new readonly class implements RemoteTransportSource {
                public function remoteTransport(RemoteSpec $spec): ?RemoteTransport
                {
                    return null;
                }
            },
            new Notifier(new StatusBarWidget(), TestTui::create()),
            new Translator('en'),
            new BufferManager(),
            new FileIndex($project->dir),
            new EventDispatcher(),
        );
        $local->found(['a.php']);

        $this->assertSame("<?php\n", \file_get_contents($project->path('a.php')));
        $this->assertFileDoesNotExist($project->path('.porta/remote-index.json'), 'nothing landed: nothing to write');
    }

    public function testAWatcherIsToldBesideWhoeverElseWaits(): void
    {
        $this->files->found(['src/App.php']);
        $this->transport->hold = true;
        $told = [];
        $this->files->available($this->cache->path('src/App.php'), static function () use (&$told): void {
            $told[] = 'the tab';
        });

        // @mago-expect lint:no-boolean-flag-parameter -- watch() answers whether the content is here: that bool is the one fact
        $this->files->watch($this->cache->path('src/App.php'), static function (bool $here) use (&$told): void {
            $told[] = 'the tool: '.($here ? 'here' : 'not');
        });
        $this->transport->release();

        $this->assertSame(['the tab', 'the tool: here'], $told, 'the tab that asked first still opens');
        $this->assertCount(1, \array_filter($this->transport->calls, static fn (string $call): bool => 'fetch src/App.php' === $call), 'one fetch');

        $answers = [];
        $this->files->watch($this->cache->path('src/App.php'), static function (bool $here) use (&$answers): void {
            $answers[] = $here;
        });
        $this->files->watch($this->cache->path('src'), static function (bool $here) use (&$answers): void {
            $answers[] = $here;
        });
        $this->assertSame([true, true], $answers, 'what is here is said at once');

        // Changed here while its fetch is on its way: ours is the latest, and here.
        $this->files->found(['lib/Gone.php']);
        $this->transport->hold = true;
        $answers = [];
        $this->files->watch($this->cache->path('lib/Gone.php'), static function (bool $here) use (&$answers): void {
            $answers[] = $here;
        });
        $this->files->dumpFile($this->cache->path('lib/Gone.php'), content: 'mine');
        $this->transport->release();
        $this->assertSame([true], $answers);
        $this->assertSame('mine', \file_get_contents($this->cache->path('lib/Gone.php')));
    }

    public function testAWatcherIsToldWhenItWillNotCome(): void
    {
        $this->files->found(['src/App.php', 'lib/Gone.php']);
        $this->transport->fail['src/App.php'] = 'permission denied';
        $answers = [];
        $watch = static function (bool $here) use (&$answers): void {
            $answers[] = $here;
        };

        $this->files->watch($this->cache->path('src/App.php'), $watch);
        $this->assertSame([false], $answers, 'refused');

        $this->transport->down = 'Network is unreachable';
        $this->files->listed($this->cache->path('src'));
        $this->await(fn (): bool => \str_contains($this->files->statusCells()[0]->text, Glyphs::OUT_OF_TOUCH), what: 'the link to be seen down');
        $this->files->watch($this->cache->path('lib/Gone.php'), $watch);
        $this->assertSame([false, false], $answers, 'out of reach: not waited for');
    }
}
