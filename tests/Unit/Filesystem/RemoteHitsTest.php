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
use Porta\Search\ProjectSearch;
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

        $this->files->found(['src/App.php', 'src/App.php', 'mine.php', 'lib/Gone.php', '.porta/history/x.snap'], $this->files->changes());

        $this->assertSame('', \file_get_contents($this->cache->path('src/App.php')), 'a placeholder, its content on the server');
        $this->assertSame('here', \file_get_contents($this->cache->path('mine.php')), 'what is here stays');
        $this->assertFileDoesNotExist($this->cache->path('lib/Gone.php'), 'removed here, its removal on its way');
        $this->assertFileDoesNotExist($this->cache->path('.porta/history/x.snap'), "Porta's own state is never the server's");
        $this->transport->release();
        $this->assertSame("<?php\n", \file_get_contents($this->server->path('lib/Gone.php')), 'theirs, never shown here: not what was removed');
        $this->transport->calls = [];

        $opened = false;
        $this->assertFalse($this->files->available($this->cache->path('src/App.php'), static function () use (&$opened): void {
            $opened = true;
        }), 'opened, it is fetched');
        $this->assertTrue($opened);
        $this->assertSame("<?php // server\n", \file_get_contents($this->cache->path('src/App.php')));
        $this->assertSame(['fetch src/App.php'], $this->transport->calls);
    }

    /** A project no transport serves: a local one ($spec null), or a remote one no enabled plugin opens. */
    private function unserved(string $dir, ?RemoteSpec $spec): RemoteFilesystem
    {
        return new RemoteFilesystem(
            new ProjectLocation($spec),
            $dir,
            new readonly class implements RemoteTransportSource {
                public function remoteTransport(RemoteSpec $spec): ?RemoteTransport
                {
                    return null;
                }
            },
            new Notifier(new StatusBarWidget(), TestTui::create()),
            new Translator('en'),
            new BufferManager(),
            new FileIndex($dir),
            new EventDispatcher(),
        );
    }

    public function testALocalProjectsHitsLandNothingAndWriteNoIndex(): void
    {
        $project = new TempProject(['a.php' => "<?php\n"]);
        $local = $this->unserved($project->dir, null);
        $local->found(['a.php', 'deleted/meanwhile.php'], asked: 0);
        $this->assertFalse(new ProjectSearch($project->dir, $local)->onRemote(), 'its hits are its files: none is a placeholder');

        $this->assertSame("<?php\n", \file_get_contents($project->path('a.php')));
        $this->assertDirectoryDoesNotExist($project->path('deleted'), "a local hit gone since is the user's doing: not made again");
        $this->assertFileDoesNotExist($project->path('.porta/remote-index.json'), 'nothing landed: nothing to write');
    }

    public function testAStaleHitIsNotBroughtBack(): void
    {
        $this->cache->write('blocked', content: 'a file where the server has a folder');
        $before = \file_get_contents($this->cache->path('.porta/remote-index.json'));
        $this->files->found(['blocked'], $this->files->changes());
        $this->assertSame($before, \file_get_contents($this->cache->path('.porta/remote-index.json')), 'nothing landed: nothing written');
        $this->transport->hold = true;
        $this->files->mkdir($this->cache->path('old'));
        $this->files->remove($this->cache->path('old'));

        $this->files->found(['old/x.php', 'deep/er/x.php', 'blocked/x.php'], $this->files->changes());

        $this->assertDirectoryDoesNotExist($this->cache->path('old'), 'a folder removed here, its removal on its way');
        $this->assertSame('a file where the server has a folder', \file_get_contents($this->cache->path('blocked')), 'passed over, the rest still landed');
        $this->assertSame('', \file_get_contents($this->cache->path('deep/er/x.php')));
        $index = $this->cache->path('.porta/remote-index.json');
        $this->assertStringContainsString('deep/er/x.php', (string) \file_get_contents($index), 'what landed is known, whatever came last');
        $this->transport->release();

        // Nothing new: a large index is not written out again for it.
        \unlink($index);
        $this->files->found(['deep/er/x.php'], $this->files->changes());
        $this->assertFileDoesNotExist($index);

        // Moved, or removed and answered, while the server's grep ran: the
        // hit names what was there as the search began.
        $this->files->mkdir($this->cache->path('side')); // there before: a folder made since is listed, not landed in
        $asked = $this->files->changes();
        $this->files->dumpFile($this->cache->path('side/z.php'), content: 'beside a hit: no change to it');
        $this->files->mkdir($this->cache->path('a'));
        $this->files->rename($this->cache->path('a'), $this->cache->path('b'));
        $this->files->mkdir($this->cache->path('gone'));
        $this->files->remove($this->cache->path('gone'));
        $this->files->found(['a/x.php', 'gone/x.php', 'deep/er/y.php', 'side/y.php'], $asked);
        $this->assertSame([false, false, true, true], [
            \is_dir($this->cache->path('a')),
            \is_dir($this->cache->path('gone')),
            \is_file($this->cache->path('deep/er/y.php')),
            \is_file($this->cache->path('side/y.php')),
        ]);

        // The folders it made are the server's as a listing knows them: listed, and gone there, they go here.
        $this->files->listed($this->cache->dir);
        $this->assertDirectoryDoesNotExist($this->cache->path('deep'));
    }

    public function testAHitThatCannotBeMadeIsPassedOver(): void
    {
        $long = \str_repeat('n', times: 300); // past any file system's name, root's too
        \symlink($this->cache->path('nowhere'), $this->cache->path('link'));
        \symlink($this->cache->path('outside.php'), $this->cache->path('cfg.php'));
        $elsewhere = new TempProject();
        \symlink($elsewhere->dir, $this->cache->path('shared'));

        $index = $this->cache->path('.porta/remote-index.json');

        $this->files->found(['deep/'.$long.'/x.php'], $this->files->changes());
        $this->assertDirectoryExists($this->cache->path('deep'), 'made before the name that could not be');
        $this->assertStringContainsString('"deep"', (string) \file_get_contents($index), 'and known');
        \unlink($index);
        $this->files->found([$long.'.php'], $this->files->changes());
        $this->assertFileDoesNotExist($index, 'nothing made: the index is not written out again');
        $this->files->found(['link/x.php', 'cfg.php', 'shared/x.php', 'ok.php'], $this->files->changes());
        $this->assertFileDoesNotExist($elsewhere->path('x.php'), 'a link to a folder is not a folder of the server');

        $this->assertSame('', \file_get_contents($this->cache->path('ok.php')), "the search's end is not where it stops");
        $this->assertFileDoesNotExist($this->cache->path('nowhere'), 'a link stands where a folder would: passed over');
        $this->assertFileDoesNotExist($this->cache->path('outside.php'), 'a link to nothing is not followed out');
    }

    public function testAWatcherIsToldWhenNoServerCanAnswer(): void
    {
        $files = $this->unserved($this->cache->dir, new RemoteSpec('ftp', 'example.org', '/'));
        $files->found(['src/App.php'], $files->changes());
        $answers = [];

        $files->watch($this->cache->path('src/App.php'), static function (bool $here) use (&$answers): void {
            $answers[] = $here;
        });

        $this->assertSame([false], $answers, 'no plugin serves it: not waited for');
    }

    public function testAWatcherIsToldBesideWhoeverElseWaits(): void
    {
        $this->files->found(['src/App.php'], $this->files->changes());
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
        $this->files->found(['lib/Gone.php'], $this->files->changes());
        $this->transport->hold = true;
        $answers = [];
        $this->files->watch($this->cache->path('lib/Gone.php'), static function (bool $here) use (&$answers): void {
            $answers[] = $here;
        });
        $this->files->dumpFile($this->cache->path('lib/Gone.php'), content: 'mine');
        $this->transport->release();
        $this->assertSame([true], $answers);
        $this->assertSame('mine', \file_get_contents($this->cache->path('lib/Gone.php')));

        // A placeholder moved over it meanwhile, its move still on its way: nothing here yet.
        $this->server->write('lib/Other.php', content: "<?php // other\n");
        $this->server->write('lib/Moved.php', content: "<?php // moved\n");
        $this->files->found(['lib/Other.php', 'lib/Moved.php'], $this->files->changes());
        $this->transport->hold = true;
        $answers = [];
        $this->files->watch($this->cache->path('lib/Other.php'), static function (bool $here) use (&$answers): void {
            $answers[] = $here;
        });
        $this->files->rename($this->cache->path('lib/Moved.php'), $this->cache->path('lib/Other.php'), overwrite: true);
        $this->transport->release();
        $this->assertSame([false], $answers);
    }

    public function testATabIsToldWhenAChangeOfOursOvertakesItsFetch(): void
    {
        $this->server->write('lib/Other.php', content: "<?php // other\n");
        $this->server->write('lib/Moved.php', content: "<?php // moved\n");
        $this->server->write('lib/Emptied.php', content: "<?php // emptied\n");
        $this->files->found(['lib/Gone.php', 'lib/Other.php', 'lib/Moved.php', 'src/App.php', 'lib/Emptied.php'], $this->files->changes());
        $told = [];
        $tab = function (string $file) use (&$told): void {
            $this->transport->hold = true;
            $this->files->available(
                $this->cache->path($file),
                static function () use (&$told, $file): void {
                    $told[] = $file.' opens';
                },
                static function () use (&$told, $file): void {
                    $told[] = $file.' gives up';
                },
            );
            // @mago-expect lint:no-boolean-flag-parameter -- watch() answers whether the content is here: that bool is the one fact
            $this->files->watch($this->cache->path($file), static function (bool $here) use (&$told, $file): void {
                $told[] = $file.' is '.($here ? 'here' : 'not');
            });
        };

        $tab('lib/Gone.php');
        $this->files->dumpFile($this->cache->path('lib/Gone.php'), content: 'mine');
        $this->transport->release();
        $tab('lib/Other.php');
        $this->files->rename($this->cache->path('lib/Moved.php'), $this->cache->path('lib/Other.php'), overwrite: true);
        $this->transport->release();
        $tab('src/App.php');
        $this->files->remove($this->cache->path('src/App.php'));
        $this->transport->release();
        $tab('lib/Emptied.php');
        $this->files->dumpFile($this->cache->path('lib/Emptied.php'), content: '');
        $this->transport->release();

        $this->assertSame(
            [
                'lib/Gone.php opens',
                'lib/Gone.php is here',
                'lib/Other.php gives up',
                'lib/Other.php is not', // a placeholder moved over it, its move still on its way: nothing to open yet
                'src/App.php gives up',
                'src/App.php is not', // removed: nothing to open
                'lib/Emptied.php opens',
                'lib/Emptied.php is here', // emptied here: empty is what was written
            ],
            $told,
            'a tab waiting for the fetch is never left blank',
        );
        $this->assertSame('mine', \file_get_contents($this->cache->path('lib/Gone.php')));
    }

    public function testAPlaceholderRenamedAwayWhileItIsFetchedDoesNotComeBack(): void
    {
        $this->files->found(['src/App.php'], $this->files->changes());
        $this->transport->hold = true;
        $told = [];
        $this->files->available(
            $this->cache->path('src/App.php'),
            static function () use (&$told): void {
                $told[] = 'opens';
            },
            static function () use (&$told): void {
                $told[] = 'gives up';
            },
        );
        $this->files->rename($this->cache->path('src/App.php'), $this->cache->path('src/Renamed.php'));
        $this->transport->release(); // the fetch answers first, the old name's bytes

        $this->assertSame(['gives up'], $told, 'not opened at a name it no longer has');
        $this->assertFileDoesNotExist($this->cache->path('src/App.php'), 'nor brought back there, for a save to make again');
        $this->assertFileExists($this->server->path('src/Renamed.php'));
    }

    public function testAFetchAnsweredAfterItsFolderMovedOrItsRenameLandedDoesNotComeBack(): void
    {
        $this->server->write('src/Other.php', content: "<?php // other\n");
        $this->files->found(['src/App.php', 'src/Other.php', 'lib/Gone.php'], $this->files->changes());
        $told = [];
        $tab = function (string $file) use (&$told): void {
            $this->files->available(
                $this->cache->path($file),
                static function () use (&$told, $file): void {
                    $told[] = $file.' opens';
                },
                static function () use (&$told, $file): void {
                    $told[] = $file.' gives up';
                },
            );
        };
        $this->transport->hold = true;
        $this->transport->actNow = true; // the server acts at once; its answers wait

        // Its rename answered first: the old name's bytes come after.
        $tab('lib/Gone.php');
        $this->files->rename($this->cache->path('lib/Gone.php'), $this->cache->path('lib/Kept.php'));
        $this->transport->held = \array_reverse($this->transport->held);
        $this->transport->release();
        // Its folder moved while it was fetched.
        $this->transport->hold = true;
        $tab('src/App.php');
        $this->files->rename($this->cache->path('src'), $this->cache->path('app'));
        $this->transport->release();

        $this->assertSame(['lib/Gone.php gives up', 'src/App.php gives up'], $told, 'not opened at a name it no longer has');
        $this->assertFileDoesNotExist($this->cache->path('lib/Gone.php'));
        $this->assertDirectoryDoesNotExist($this->cache->path('src'), 'nor its old folder made again');
        $this->assertFileExists($this->server->path('app/App.php'));
    }

    public function testAFileOpenedUnderAFolderWhoseRenameIsOnItsWayIsFetched(): void
    {
        $this->files->found(['src/App.php'], $this->files->changes());
        $this->transport->hold = true;
        $this->files->rename($this->cache->path('src'), $this->cache->path('app'));
        $told = [];
        $this->files->available($this->cache->path('app/App.php'), static function () use (&$told): void {
            $told[] = 'opens';
        });

        $this->transport->release(); // the rename's answer, then the fetch's

        $this->assertSame(['opens'], $told, 'asked after the rename was queued: about the file as it is now');
        $this->assertSame("<?php // server\n", \file_get_contents($this->cache->path('app/App.php')));
    }

    public function testAFetchAnsweredAfterASaveThereLandedDoesNotWriteOverIt(): void
    {
        $told = $this->openedThenSaved();
        $this->transport->held = \array_reverse($this->transport->held); // the save's answer first

        $this->transport->release();

        $this->assertSame(['opens'], $told->getArrayCopy());
        $this->assertSame('mine', \file_get_contents($this->cache->path('src/App.php')), 'not the bytes read before the save');
    }

    public function testAListingFindingTheirsNewerWhileAFetchIsOnItsWayKeepsASaveChecked(): void
    {
        $told = $this->openedThenSaved();
        \array_pop($this->transport->held)(); // the save lands first
        $this->server->write('src/App.php', content: "theirs, made after mine\n");
        $this->transport->hold = false;
        $this->files->listed($this->cache->path('src')); // finds theirs while the fetch is on its way

        $this->transport->release(); // the fetch's answer: from before the save
        $this->files->dumpFile($this->cache->path('src/App.php'), content: 'mine, again');

        $this->assertSame(['opens'], $told->getArrayCopy());
        $this->assertSame("theirs, made after mine\n", \file_get_contents($this->server->path('src/App.php')), 'checked against the stamp known here: a conflict, not an overwrite');
    }

    public function testAPlaceholderWrittenWhileItIsFetchedOpensWhatWasWritten(): void
    {
        $this->files->found(['src/App.php'], $this->files->changes());
        $this->transport->hold = true;
        $told = [];
        $this->files->available($this->cache->path('src/App.php'), static function () use (&$told): void {
            $told[] = 'opens';
        });
        $this->files->dumpFile($this->cache->path('src/App.php'), content: 'mine'); // its upload on its way

        $this->transport->release();

        $this->assertSame(['opens'], $told, 'told once: ours is on its way, the server\'s is not asked for again');
        $this->assertCount(1, \array_filter($this->transport->calls, static fn (string $call): bool => 'fetch src/App.php' === $call));
        $this->assertSame('mine', \file_get_contents($this->server->path('src/App.php')));
    }

    public function testAFetchWhoseFileMovedOrWentWhileTheLinkWasDownIsNotAskedAgain(): void
    {
        $this->files->found(['src/App.php', 'lib/Gone.php'], $this->files->changes());
        $this->transport->down = 'connection lost';
        $told = [];
        $this->files->available($this->cache->path('src/App.php'), static fn (): null => null, static function () use (&$told): void {
            $told[] = 'moved: gives up';
        });
        $this->files->available($this->cache->path('lib/Gone.php'), static fn (): null => null, static function () use (&$told): void {
            $told[] = 'gone: gives up';
        });
        $this->files->rename($this->cache->path('src'), $this->cache->path('app')); // while the link is down
        $this->files->remove($this->cache->path('lib'));
        $this->transport->down = null;

        $this->files->reconnect();

        $this->assertSame(['moved: gives up', 'gone: gives up'], $told);
        $this->assertDirectoryDoesNotExist($this->cache->path('src'), 'not landed where it was');
        $this->assertSame('', \file_get_contents($this->cache->path('app/App.php')), 'still a placeholder, fetched when opened again');
    }

    public function testAPlaceholderMovedOverOneBeingFetchedIsFetchedInstead(): void
    {
        $this->server->write('lib/Other.php', content: "<?php // other\n");
        $this->files->found(['src/App.php', 'lib/Other.php'], $this->files->changes());
        $this->transport->hold = true;
        $told = [];
        $this->files->available($this->cache->path('src/App.php'), static function () use (&$told): void {
            $told[] = 'opens';
        });
        $this->files->rename($this->cache->path('lib/Other.php'), $this->cache->path('src/App.php'), overwrite: true);
        \array_pop($this->transport->held)(); // the rename lands first

        $this->transport->release();

        $this->assertSame(['opens'], $told);
        $this->assertSame("<?php // other\n", \file_get_contents($this->cache->path('src/App.php')));
    }

    public function testASaveWhileAListingsFetchOfTheirsIsOnItsWayIsChecked(): void
    {
        $this->files->found(['src/App.php'], $this->files->changes());
        $this->files->available($this->cache->path('src/App.php'), static fn (): null => null);
        $this->server->write('src/App.php', content: "<?php // theirs, longer\n");
        $this->transport->hold = true;
        $this->files->listed($this->cache->path('src'));
        \array_shift($this->transport->held)(); // finds theirs: fetched, the answer held
        $this->files->dumpFile($this->cache->path('src/App.php'), content: 'mine');

        $this->transport->release();

        $this->assertSame("<?php // theirs, longer\n", \file_get_contents($this->server->path('src/App.php')), 'checked against the stamp known: a conflict');
    }

    public function testAFileAListingFindsUnchangedStaysCheckedOnItsNextSave(): void
    {
        $this->files->found(['src/App.php'], $this->files->changes());
        $this->files->available($this->cache->path('src/App.php'), static fn (): null => null);
        $this->files->listed($this->cache->path('src')); // unchanged
        $this->server->write('src/App.php', content: "<?php // theirs, longer\n");

        $this->files->dumpFile($this->cache->path('src/App.php'), content: 'mine');

        $this->assertSame("<?php // theirs, longer\n", \file_get_contents($this->server->path('src/App.php')), 'a conflict, not an overwrite');
    }

    public function testAFileFoundNewerButRefusedIsNotAskedForByEveryListing(): void
    {
        $this->files->found(['src/App.php'], $this->files->changes());
        $this->files->available($this->cache->path('src/App.php'), static fn (): null => null);
        $this->server->write('src/App.php', content: "<?php // theirs, unreadable\n");
        $this->transport->fail['src/App.php'] = 'permission denied';
        $this->files->listed($this->cache->path('src')); // finds theirs: fetched, refused
        $this->transport->calls = [];

        \array_map($this->files->poll(...), \range(1, end: 6));

        $this->assertContains('list src', $this->transport->calls, 'listed again');
        $this->assertNotContains('fetch src/App.php', $this->transport->calls, 'the same stamp: not asked for again');

        $this->server->write('src/App.php', content: "<?php // theirs, readable again and longer\n");
        \array_map($this->files->poll(...), \range(1, end: 6));
        $this->assertSame("<?php // theirs, readable again and longer\n", \file_get_contents($this->cache->path('src/App.php')), 'a newer stamp is');
    }

    public function testAFetchWhoseFileMovedAwayWhileTheLinkWasDownOpensWhatWasWrittenThereSince(): void
    {
        $this->files->found(['src/App.php'], $this->files->changes());
        $this->transport->down = 'connection lost';
        $told = [];
        $this->files->available($this->cache->path('src/App.php'), static function () use (&$told): void {
            $told[] = 'opens';
        });
        $this->files->rename($this->cache->path('src/App.php'), $this->cache->path('src/Old.php'));
        $this->files->dumpFile($this->cache->path('src/App.php'), content: 'new');
        $this->transport->down = null;

        $this->files->reconnect();

        $this->assertSame(['opens'], $told, 'what is there now: what was written');
        $this->assertSame('new', \file_get_contents($this->cache->path('src/App.php')));
    }

    public function testAPlaceholderMovedInWithItsFolderIsNotFetchedBeforeTheMoveLands(): void
    {
        $this->server->write('lib2/Gone.php', content: "<?php // lib2\n");
        $this->files->found(['lib/Gone.php', 'lib2/Gone.php'], $this->files->changes());
        $this->transport->hold = true;
        $told = [];
        $this->files->available($this->cache->path('lib/Gone.php'), static fn (): null => null, static function () use (&$told): void {
            $told[] = 'gives up';
        });
        $this->files->rename($this->cache->path('lib2'), $this->cache->path('lib'), overwrite: true); // queued

        \array_shift($this->transport->held)(); // the fetch answers first: lib's old file

        $this->assertSame(['gives up'], $told, 'not asked for while the server still holds the old one there');
        $this->assertSame('', \file_get_contents($this->cache->path('lib/Gone.php')), 'still the placeholder moved in');
    }

    public function testANewerCopyFoundWhileAnOlderIsFetchedIsAskedForOnceThatLands(): void
    {
        $this->files->found(['src/App.php'], $this->files->changes());
        $this->files->available($this->cache->path('src/App.php'), static fn (): null => null);
        $this->files->listed($this->cache->path('src'));
        $this->files->poll(); // the session's first round: what the walk needs, read once
        $this->server->write('src/App.php', content: "<?php // one, longer\n");
        $this->transport->hold = true;
        $this->transport->actNow = true; // the server reads as it is asked; the answers wait
        $this->files->poll();
        \array_shift($this->transport->held)(); // the listing: theirs, fetched (read now, answer held)
        $this->server->write('src/App.php', content: "<?php // two, longer still\n");
        $this->files->poll();
        \array_pop($this->transport->held)(); // the next listing finds a newer one while that fetch is on its way

        $this->transport->release(); // the older one lands
        $this->transport->actNow = false;
        \array_map($this->files->poll(...), \range(1, end: 3));

        $this->assertSame("<?php // two, longer still\n", \file_get_contents($this->cache->path('src/App.php')));
    }

    public function testACopyRestoredToAStampFetchedBeforeIsFetchedAgain(): void
    {
        $this->files->found(['src/App.php'], $this->files->changes());
        $this->files->available($this->cache->path('src/App.php'), static fn (): null => null);
        $this->files->listed($this->cache->path('src'));
        $this->files->poll(); // the session's first round: what the walk needs, read once
        $this->server->write('src/App.php', content: "<?php // B, longer\n");
        \touch($this->server->path('src/App.php'), mtime: 1_700_000_000);
        \array_map($this->files->poll(...), \range(1, end: 2)); // B, fetched
        $this->files->dumpFile($this->cache->path('src/App.php'), content: 'mine, D'); // lands as D

        $this->server->write('src/App.php', content: "<?php // B, longer\n"); // restored, its time with it
        \touch($this->server->path('src/App.php'), mtime: 1_700_000_000);
        \array_map($this->files->poll(...), \range(1, end: 2));

        $this->assertSame("<?php // B, longer\n", \file_get_contents($this->cache->path('src/App.php')));
    }

    public function testANewerCopyWhoseFetchARenameOvertookIsFetchedUnderItsNewName(): void
    {
        $this->newerOnItsWay();
        $this->files->rename($this->cache->path('src/App.php'), $this->cache->path('src/B.php'));

        $this->transport->release(); // the move, and the fetch it overtook
        \array_map($this->files->poll(...), \range(1, end: 2));

        $this->assertSame("<?php // theirs, longer\n", \file_get_contents($this->cache->path('src/B.php')));
    }

    public function testANewerCopyWhoseFetchARenameAwayAndBackOvertookIsFetched(): void
    {
        $this->newerOnItsWay();
        $this->files->rename($this->cache->path('src/App.php'), $this->cache->path('src/B.php'));
        $this->files->rename($this->cache->path('src/B.php'), $this->cache->path('src/App.php')); // back: the server's keeps its time

        $this->transport->release();
        \array_map($this->files->poll(...), \range(1, end: 2));

        $this->assertSame("<?php // theirs, longer\n", \file_get_contents($this->cache->path('src/App.php')));
    }

    public function testARefusedNewerCopyIsAskedForOnceMoreUnderItsNewName(): void
    {
        $this->files->found(['src/App.php'], $this->files->changes());
        $this->files->available($this->cache->path('src/App.php'), static fn (): null => null);
        $this->files->listed($this->cache->path('src'));
        $this->files->poll(); // the session's first round: what the walk needs, read once
        $this->server->write('src/App.php', content: "<?php // theirs, longer\n");
        $this->transport->fail['src/App.php'] = 'Permission denied';
        \array_map($this->files->poll(...), \range(1, end: 2));
        $this->transport->fail['src/B.php'] = 'Permission denied';

        $this->files->rename($this->cache->path('src/App.php'), $this->cache->path('src/B.php'));
        $this->transport->calls = [];
        \array_map($this->files->poll(...), \range(1, end: 4));

        $this->assertCount(1, \array_filter($this->transport->calls, static fn (string $call): bool => 'fetch src/B.php' === $call), 'once, not on every listing');
    }

    public function testWhatIsMovedOverAFileWhoseNewerCopyWasRefusedIsFetched(): void
    {
        $this->server->write('src/B.php', content: "<?php // b\n");
        $this->files->found(['src/App.php', 'src/B.php'], $this->files->changes());
        $this->files->available($this->cache->path('src/App.php'), static fn (): null => null);
        $this->files->available($this->cache->path('src/B.php'), static fn (): null => null);
        $this->files->listed($this->cache->path('src'));
        $this->files->poll(); // the session's first round: what the walk needs, read once
        // Both changed there, the same size in the same second: the same stamp.
        $this->server->write('src/App.php', content: "<?php // app, theirs\n");
        $this->server->write('src/B.php', content: "<?php // b, theirs!!\n");
        \touch($this->server->path('src/App.php'), mtime: 1_700_000_000);
        \touch($this->server->path('src/B.php'), mtime: 1_700_000_000);
        $this->transport->fail = ['src/App.php' => 'Permission denied', 'src/B.php' => 'Permission denied'];
        \array_map($this->files->poll(...), \range(1, end: 2));

        $this->files->rename($this->cache->path('src/App.php'), $this->cache->path('src/B.php'), overwrite: true);
        \array_map($this->files->poll(...), \range(1, end: 2));

        $this->assertSame("<?php // app, theirs\n", \file_get_contents($this->cache->path('src/B.php')), 'what was refused at B went with it');
    }

    public function testALateListingUnderAFolderMovedSinceIsDropped(): void
    {
        $this->server->write('a/b/c/f.md', content: 'f');
        $this->files->listed($this->cache->dir);
        $this->files->listed($this->cache->path('a'));
        $this->files->listed($this->cache->path('a/b'));
        $this->transport->hold = true;
        $this->files->listed($this->cache->path('a/b/c'));
        $this->files->rename($this->cache->path('a'), $this->cache->path('z'));

        $this->transport->release();

        $this->assertDirectoryDoesNotExist($this->cache->path('a'), 'not put back by an answer about where it was');
        $this->assertFileExists($this->server->path('z/b/c/f.md'));

        $this->transport->calls = [];
        $this->files->poll();
        $this->assertContains('list z/b/c', $this->transport->calls, 'asked again where it is now');
        $this->assertNotContains('list a/b/c', $this->transport->calls, 'not where it was');
    }

    public function testACopyOfWhatWasWrittenHereIsOfItsBytesNotTheServers(): void
    {
        $this->files->found(['src/App.php', 'lib/Gone.php'], $this->files->changes());
        $this->transport->fail['src/App.php'] = 'permission denied';
        $this->files->dumpFile($this->cache->path('src/App.php'), content: 'mine'); // refused: still a placeholder to the index
        $this->files->dumpFile($this->cache->path('lib/Gone.php'), content: '');

        $this->files->copy($this->cache->path('src/App.php'), $this->cache->path('src/Copy.php'));
        $this->files->copy($this->cache->path('lib/Gone.php'), $this->cache->path('lib/Copy.php'));

        $this->assertSame(['mine', 'mine'], [\file_get_contents($this->cache->path('src/Copy.php')), \file_get_contents($this->server->path('src/Copy.php'))]);
        $this->assertSame(['', ''], [\file_get_contents($this->cache->path('lib/Copy.php')), \file_get_contents($this->server->path('lib/Copy.php'))]);
    }

    public function testOneWhoAsksAgainAsAFetchEndsWaitsForTheNextOne(): void
    {
        $this->files->found(['src/App.php'], $this->files->changes());
        $this->transport->fail['src/App.php'] = 'permission denied'; // the first time only
        $answers = [];
        $this->files->available(
            $this->cache->path('src/App.php'),
            static function (): void {},
            function () use (&$answers): void {
                $this->transport->hold = true; // the next fetch is still on its way as this one ends
                $this->files->watch($this->cache->path('src/App.php'), static function (bool $here) use (&$answers): void {
                    $answers[] = $here;
                });
            },
        );
        $this->transport->release();

        $this->assertSame([true], $answers, 'told how the fetch it asked for ended, not the one that was ending');
        $this->assertSame("<?php // server\n", \file_get_contents($this->cache->path('src/App.php')));
    }

    public function testAPlaceholderWrittenEmptyHereIsNoPlaceholder(): void
    {
        foreach (['lib/Refused.php', 'lib/Moving.php', 'lib/Renamed.php', 'lib/Doomed.php', 'lib/Over.php'] as $file) {
            $this->server->write($file, content: "<?php\n");
        }
        $this->files->found(['src/App.php', 'lib/Gone.php', 'lib/Refused.php', 'lib/Moving.php', 'lib/Renamed.php', 'lib/Doomed.php', 'lib/Over.php'], $this->files->changes());
        $this->transport->hold = true;
        $this->files->dumpFile($this->cache->path('lib/Gone.php'), content: 'first in line');
        $this->files->dumpFile($this->cache->path('src/App.php'), content: ''); // queued behind it
        $this->files->dumpFile($this->cache->path('lib/Moving.php'), content: '');
        $this->files->rename($this->cache->path('lib/Moving.php'), $this->cache->path('lib/Moved.php')); // before its upload went
        $this->files->dumpFile($this->cache->path('lib/Doomed.php'), content: '');
        $this->files->remove($this->cache->path('lib/Doomed.php')); // before its upload went

        $queued = $this->files->available($this->cache->path('src/App.php'), static function (): void {});
        $moved = $this->files->available($this->cache->path('lib/Moved.php'), static function (): void {});
        $this->transport->release();
        $this->transport->fail['lib/Refused.php'] = 'permission denied';
        $this->files->dumpFile($this->cache->path('lib/Refused.php'), content: ''); // refused: kept, unsent
        $refused = $this->files->available($this->cache->path('lib/Refused.php'), static function (): void {});

        $this->assertSame([true, true, true], [$queued, $moved, $refused], 'empty is what was written: nothing to fetch');

        // Only renamed, and refused: what is here is still a placeholder.
        $this->transport->fail['lib/Renamed.php lib/Elsewhere.php'] = 'permission denied';
        $this->files->rename($this->cache->path('lib/Renamed.php'), $this->cache->path('lib/Elsewhere.php'));
        $told = [];
        $renamed = $this->files->available(
            $this->cache->path('lib/Elsewhere.php'),
            static function () use (&$told): void {
                $told[] = 'opens';
            },
            static function () use (&$told): void {
                $told[] = 'gives up';
            },
        );
        $this->assertSame([false, ['opens']], [$renamed, $told], 'the server has it by its old name');
        $this->assertSame("<?php\n", \file_get_contents($this->cache->path('lib/Elsewhere.php')));

        // Written and removed before its upload went, then found again: what lands is the server's, to fetch.
        $this->server->write('lib/Doomed.php', content: "<?php // again\n");
        $this->files->found(['lib/Doomed.php'], $this->files->changes());
        $this->transport->hold = true;
        $this->assertFalse($this->files->available($this->cache->path('lib/Doomed.php'), static function (): void {}));
        $this->transport->release();
        $this->assertSame("<?php // again\n", \file_get_contents($this->cache->path('lib/Doomed.php')));

        // Written here — its upload landed under the new name — then changed on the server and listed: fetched.
        $this->server->write('lib/Moved.php', content: "<?php // theirs\n");
        $this->files->listed($this->cache->path('lib'));
        $this->assertSame("<?php // theirs\n", \file_get_contents($this->cache->path('lib/Moved.php')), 'listed anew');

        // A placeholder renamed over what was written: a placeholder, still.
        $this->files->rename($this->cache->path('lib/Over.php'), $this->cache->path('lib/Refused.php'), overwrite: true);
        $this->transport->hold = true;
        $this->assertFalse($this->files->available($this->cache->path('lib/Refused.php'), static function (): void {}), 'renamed over');
        $this->transport->release();
    }

    public function testWhoeverWatchesIsToldEvenWhenTheAskerThrows(): void
    {
        $this->files->found(['src/App.php'], $this->files->changes());
        $this->transport->hold = true;
        $answers = [];
        $this->files->available($this->cache->path('src/App.php'), static function (): never {
            throw new \RuntimeException('the tab broke');
        });
        $this->files->watch($this->cache->path('src/App.php'), static function (): never {
            throw new \RuntimeException('a tool broke');
        });
        $this->files->watch($this->cache->path('src/App.php'), static function (bool $here) use (&$answers): void {
            $answers[] = $here;
        });

        try {
            $this->transport->release();
            $this->fail('the asker threw');
        } catch (\RuntimeException $e) {
            $this->assertSame('the tab broke', $e->getMessage());
        }
        $this->assertSame([true], $answers);
    }

    public function testAWatcherIsToldWhenItWillNotCome(): void
    {
        $this->files->found(['src/App.php', 'lib/Gone.php'], $this->files->changes());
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

    /**
     * A placeholder opened, then saved: the server reads it, then takes the
     * save, and both answers wait.
     *
     * @return \ArrayObject<int, string> what the tab was told
     */
    private function openedThenSaved(): \ArrayObject
    {
        $this->files->found(['src/App.php'], $this->files->changes());
        $this->transport->hold = true;
        $this->transport->actNow = true;
        $told = new \ArrayObject();
        $this->files->available($this->cache->path('src/App.php'), static function () use ($told): void {
            $told[] = 'opens';
        });
        $this->files->dumpFile($this->cache->path('src/App.php'), content: 'mine');

        return $told;
    }

    /** src/App.php found newer on the server by a listing — its fetch sent, the answer held. */
    private function newerOnItsWay(): void
    {
        $this->files->found(['src/App.php'], $this->files->changes());
        $this->files->available($this->cache->path('src/App.php'), static fn (): null => null);
        $this->files->listed($this->cache->path('src'));
        $this->files->poll(); // the session's first round: what the walk needs, read once
        $this->server->write('src/App.php', content: "<?php // theirs, longer\n");
        $this->transport->hold = true;
        $this->files->poll();
        \array_shift($this->transport->held)(); // the listing: theirs newer, its fetch on its way
    }
}
