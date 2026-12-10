<?php

declare(strict_types=1);

namespace Porta\Tests\Unit\Filesystem;

use PHPUnit\Framework\TestCase;
use Porta\Editor\BufferManager;
use Porta\Filesystem\LocalFilesystem;
use Porta\Filesystem\ProjectFiles;
use Porta\Filesystem\ProjectLocation;
use Porta\Filesystem\RemoteFilesystem;
use Porta\Filesystem\RemoteSpec;
use Porta\Filesystem\RemoteStamp;
use Porta\Filesystem\RemoteTransport;
use Porta\Filesystem\RemoteTransportSource;
use Porta\I18n\Translator;
use Porta\Search\FileIndex;
use Porta\Tests\Support\FakeRemoteTransport;
use Porta\Tests\Support\TempProject;
use Porta\Tests\Support\TestTui;
use Porta\Widget\StatusBarWidget;
use Porta\Workbench\Notifier;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\Filesystem\Exception\IOException;
use Symfony\Component\Filesystem\Exception\IOExceptionInterface;

/** A project on this machine: everything is here, and every verb is the disk's. */
final class LocalFilesystemTest extends TestCase
{
    public function testEverythingIsAlreadyHere(): void
    {
        $files = new LocalFilesystem();

        $this->assertTrue($files->available('/anything', function (): never {
            $this->fail('nothing to wait for');
        }));
        $this->assertTrue($files->listed('/anywhere'));
        $this->assertSame(0, $files->pending());
    }

    public function testTheVerbsActOnTheDisk(): void
    {
        $project = new TempProject(['a.txt' => 'a', 'dir/b.txt' => 'b']);
        $files = new LocalFilesystem();

        $files->dumpFile($project->path('new/c.txt'), content: 'c');
        $files->mkdir($project->path('empty'));
        $files->copy($project->path('a.txt'), $project->path('a2.txt'));
        $files->copy($project->path('dir'), $project->path('dir2'));
        $files->rename($project->path('a2.txt'), $project->path('a3.txt'));
        $files->remove($project->path('a.txt'));

        $this->assertSame('c', \file_get_contents($project->path('new/c.txt')));
        $this->assertDirectoryExists($project->path('empty'));
        $this->assertSame('a', \file_get_contents($project->path('a3.txt')));
        $this->assertSame('b', \file_get_contents($project->path('dir2/b.txt')));
        $this->assertFileDoesNotExist($project->path('a.txt'));
    }

    public function testACopyOntoItselfUnderAnotherSpellingIsLeftWhole(): void
    {
        $project = new TempProject(['src/a.txt' => 'a']);
        $alias = $project->dir.'-alias';
        \symlink($project->dir, $alias);
        \link($project->path('src/a.txt'), $project->path('src/b.txt'));
        $files = new ProjectFiles(new ProjectLocation(), new FakeRemoteTransport($project->dir)->filesystem($project->dir), new LocalFilesystem());

        try {
            $files->copy($project->path('src'), $alias.'/src'); // through a link
            $files->copy($project->path('src/a.txt'), $project->path('src/b.txt')); // its other hard link
            $files->copy($project->path('src/a.txt'), $project->path('src/A.txt')); // another case: one file where the disk ignores case (macOS), a new file where it does not
        } finally {
            \unlink($alias);
        }

        $this->assertSame('a', \file_get_contents($project->path('src/a.txt')), 'not emptied');
        $project->write('src/c.txt', content: 'c');
        $files->copy($project->path('src/a.txt'), $project->path('src/c.txt'));
        $this->assertSame('a', \file_get_contents($project->path('src/c.txt')), 'a copy over another file on the disk is made');
        $this->expectException(IOExceptionInterface::class); // the copy's own error, not a warning from looking
        $files->copy($project->path('src/gone.txt'), $project->path('src/c.txt'));
    }

    public function testACopyReplacesANewerTargetAndARenameRefusesATakenNameUnlessAllowed(): void
    {
        $project = new TempProject(['old.txt' => 'old', 'new.txt' => 'new']);
        \touch($project->path('old.txt'), \time() - 100);
        $files = new LocalFilesystem();

        $files->copy($project->path('old.txt'), $project->path('new.txt'));
        $this->assertSame('old', \file_get_contents($project->path('new.txt')), 'the caller decided the target may go');
        $project->write('src/a.txt', content: 'src');
        $project->write('dst/a.txt', content: 'dst, newer');
        \touch($project->path('src/a.txt'), \time() - 100);
        $files->copy($project->path('src'), $project->path('dst'));
        $this->assertSame('src', \file_get_contents($project->path('dst/a.txt')), 'a folder copied over one: its files too');

        $project->write('x.txt', content: 'x');
        try {
            $files->rename($project->path('x.txt'), $project->path('new.txt'));
            $this->fail('a taken name is an error');
        } catch (IOExceptionInterface $error) {
            $this->assertStringContainsString('already exists', $error->getMessage());
        }
        $files->rename($project->path('x.txt'), $project->path('new.txt'), overwrite: true);
        $this->assertSame('x', \file_get_contents($project->path('new.txt')));
    }

    public function testTheOpenProjectsFilesystemIsTheServersOnlyForARemoteProject(): void
    {
        $server = new TempProject(['a.txt' => 'served']);
        $cache = new TempProject();
        $transport = new FakeRemoteTransport($server->dir);
        $remote = static fn (?RemoteSpec $spec): RemoteFilesystem => new RemoteFilesystem(
            new ProjectLocation($spec),
            $cache->dir,
            new readonly class($transport) implements RemoteTransportSource {
                public function __construct(
                    private RemoteTransport $transport,
                ) {}

                public function remoteTransport(RemoteSpec $spec): RemoteTransport
                {
                    return $this->transport;
                }
            },
            new Notifier(new StatusBarWidget(), TestTui::create()),
            new Translator('en'),
            new BufferManager(),
            new FileIndex($cache->dir),
            new EventDispatcher(),
        );
        $spec = new RemoteSpec('ssh', 'h', '/srv');
        $files = new ProjectFiles(new ProjectLocation($spec), $remote($spec), new LocalFilesystem());

        $this->assertFalse($files->listed($cache->dir));
        $this->assertFalse($files->available($cache->path('a.txt'), static fn (): null => null), 'a placeholder: fetched first');
        $this->assertSame('served', \file_get_contents($cache->path('a.txt')));
        $transport->hold = true;
        $files->dumpFile($cache->path('b.txt'), content: 'b');
        $files->mkdir($cache->path('d'));
        $files->copy($cache->path('b.txt'), $cache->path('c.txt'));
        $files->rename($cache->path('c.txt'), $cache->path('e.txt'));
        $files->remove($cache->path('e.txt'));
        $this->assertSame(5, $files->pending());
        $transport->release();
        $this->assertSame(['list ', 'fetch a.txt', 'put b.txt', 'mkdir d', 'put c.txt', 'rename c.txt e.txt', 'remove e.txt'], $transport->calls);
        $this->assertEquals(new RemoteStamp(1, (int) \filemtime($server->path('b.txt'))), $transport->stamp('b.txt'));

        $local = new ProjectFiles(new ProjectLocation(), $remote(null), new LocalFilesystem());
        $this->assertTrue($local->listed('/x'));
        $this->assertSame(0, $local->pending());
    }

    public function testALocalLinkIsNotMovedOntoTheFolderItPointsAt(): void
    {
        $project = new TempProject(['b/dir/f.md' => 'precious']);
        \symlink('../b/dir', $project->path('dir'));

        try {
            new LocalFilesystem()->rename($project->path('dir'), $project->path('b/dir'), overwrite: true);
            $this->fail('refused: Symfony would mirror the folder onto itself, emptying each file');
        } catch (IOException $e) {
            $this->assertStringContainsString('it is not moved onto a folder', $e->getMessage());
        }

        $this->assertSame('precious', \file_get_contents($project->path('b/dir/f.md')));
    }

    public function testANameRespelledInAnotherUnicodeFormIsRenamed(): void
    {
        $nfd = "cafe\u{301}.md";
        $nfc = "caf\u{e9}.md";
        $project = new TempProject([$nfd => 'here']);

        new LocalFilesystem()->rename($project->path($nfd), $project->path($nfc), overwrite: true);

        $this->assertContains($nfc, (array) \scandir($project->dir), 'spelled as asked, not refused as \'already there\'');
    }

    public function testANameRespelledInAnotherCaseThroughAnotherSpellingOfItsFolderIsRenamed(): void
    {
        $project = new TempProject(['a.md' => 'here']);
        if (!\file_exists($project->path('A.md'))) {
            $this->markTestSkipped('a case-sensitive disk: A.md is another name');
        }
        $real = (string) \realpath($project->dir); // /private/var… where the project says /var…

        new LocalFilesystem()->rename($project->path('a.md'), $real.'/A.md', overwrite: true);

        $this->assertContains('A.md', (array) \scandir($project->dir));
    }

    public function testALinkIsNotRenamedOntoTheFileItPointsAt(): void
    {
        $project = new TempProject(['x.md' => 'precious']);
        \symlink('x.md', $project->path('l'));

        try {
            new LocalFilesystem()->rename($project->path('l'), $project->path('x.md'), overwrite: true);
            $this->fail('refused: the link would take its place, and what it held is gone');
        } catch (IOException $e) {
            $this->assertStringContainsString('what it points at', $e->getMessage());
        }

        $this->assertSame('precious', \file_get_contents($project->path('x.md')));
    }

    public function testAFolderMovedIntoAFolderNotThereYetIsMovedWholeNotCopied(): void
    {
        $project = new TempProject(['f/a.md' => 'here']);
        $inode = \fileinode($project->path('f'));

        new LocalFilesystem()->rename($project->path('f'), $project->path('no/such/f'));

        $this->assertSame($inode, \fileinode($project->path('no/such/f')), 'moved by rename(2): the same folder, no copy');
        $this->assertDirectoryDoesNotExist($project->path('f'));
    }

    public function testANameRespelledWithItsFolderSpelledInAnotherCaseIsRenamed(): void
    {
        $project = new TempProject(['Src/a.md' => 'here']);
        if (!\file_exists($project->path('src/A.md'))) {
            $this->markTestSkipped('a case-sensitive disk: src/A.md is another name');
        }

        new LocalFilesystem()->rename($project->path('Src/a.md'), $project->path('src/A.md'), overwrite: true);

        $this->assertSame(['A.md'], \array_values(\array_diff((array) \scandir($project->path('Src')), ['.', '..'])));
    }

    public function testANameTheDiskFoldsAsPhpDoesNotIsRenamed(): void
    {
        $project = new TempProject(["\u{3bf}\u{3b4}\u{3bf}\u{3c3}.md" => 'here']); // οδοσ: APFS folds ς to σ, mb_strtolower makes a final Σ ς
        if (!\file_exists($project->path("\u{39f}\u{394}\u{39f}\u{3a3}.md"))) {
            $this->markTestSkipped('a case-sensitive disk: ΟΔΟΣ is another name');
        }

        new LocalFilesystem()->rename($project->path("\u{3bf}\u{3b4}\u{3bf}\u{3c3}.md"), $project->path("\u{39f}\u{394}\u{39f}\u{3a3}.md"), overwrite: true);

        $this->assertContains("\u{39f}\u{394}\u{39f}\u{3a3}.md", (array) \scandir($project->dir));
    }

    public function testAHardLinkMovedOntoAnotherOfTheSameFileIsRefusedAsNothingMoved(): void
    {
        $project = new TempProject(['a.md' => 'one file']);
        \link($project->path('a.md'), $project->path('b.md'));

        try {
            new LocalFilesystem()->rename($project->path('a.md'), $project->path('b.md'), overwrite: true);
            $this->fail('refused: rename(2) did nothing, and the caller would record a move');
        } catch (IOException $e) {
            $this->assertStringContainsString('already there', $e->getMessage());
        }

        $this->assertFileExists($project->path('a.md'));
    }

    public function testAFolderNotMovedLeavesNoFolderMadeForIt(): void
    {
        if (0 === \posix_geteuid()) {
            $this->markTestSkipped('run as root: nothing is read-only');
        }
        $project = new TempProject(['locked/f/a.md' => 'here']);
        \chmod($project->path('locked'), permissions: 0o500); // f cannot leave it
        try {
            new LocalFilesystem()->rename($project->path('locked/f'), $project->path('no/such/f'));
            $this->fail('not moved');
        } catch (IOException $e) {
            $this->assertStringContainsString('Cannot rename', $e->getMessage());
        } finally {
            \chmod($project->path('locked'), permissions: 0o755);
        }

        $this->assertDirectoryDoesNotExist($project->path('no'), 'made for it, removed with it');
    }

    public function testALinkThatCannotMoveIsNotCopiedThroughInstead(): void
    {
        if (0 === \posix_geteuid()) {
            $this->markTestSkipped('run as root: nothing is read-only');
        }
        $project = new TempProject(['big/a.md' => 'what it points at', 'locked/keep.md' => '']);
        \symlink($project->path('big'), $project->path('locked/lib'));
        \chmod($project->path('locked'), permissions: 0o500); // the link cannot leave it
        try {
            new LocalFilesystem()->rename($project->path('locked/lib'), $project->path('lib'));
            $this->fail('not moved');
        } catch (IOException) {
            $this->assertFileDoesNotExist($project->path('lib'), 'nothing it points at copied in');
        } finally {
            \chmod($project->path('locked'), permissions: 0o755);
        }
    }

    public function testALinkToNothingIsNotReplacedWithoutOverwrite(): void
    {
        $project = new TempProject(['a.md' => 'mine']);
        \symlink('gone.md', $project->path('b.md'));

        try {
            new LocalFilesystem()->rename($project->path('a.md'), $project->path('b.md'));
            $this->fail('refused: something is there');
        } catch (IOException $e) {
            $this->assertStringContainsString('already exists', $e->getMessage());
        }

        $this->assertSame('gone.md', \readlink($project->path('b.md')));
        $this->assertFileExists($project->path('a.md'));
    }

    public function testAFolderIsNotMergedIntoOneThatCannotBeReadWithoutOverwrite(): void
    {
        if (0 === \posix_geteuid()) {
            $this->markTestSkipped('run as root: nothing is unreadable');
        }
        $project = new TempProject(['src/a.md' => 'mine', 'dst/x.md' => 'theirs']);
        \chmod($project->path('dst'), permissions: 0o333);
        try {
            new LocalFilesystem()->rename($project->path('src'), $project->path('dst'));
            $this->fail('refused: something is there');
        } catch (IOException $e) {
            $this->assertStringContainsString('already exists', $e->getMessage());
        } finally {
            \chmod($project->path('dst'), permissions: 0o755);
        }

        $this->assertFileExists($project->path('src/a.md'));
        $this->assertFileDoesNotExist($project->path('dst/a.md'), 'not mirrored in');
    }

    public function testANameRespelledInAFolderThatCannotBeListedIsRenamedWithoutAWarning(): void
    {
        if (0 === \posix_geteuid()) {
            $this->markTestSkipped('run as root: nothing is unreadable');
        }
        $project = new TempProject(['box/a.md' => 'here']);
        if (!\file_exists($project->path('box/A.md'))) {
            $this->markTestSkipped('a case-sensitive disk: A.md is another name');
        }
        \chmod($project->path('box'), permissions: 0o300); // a drop box: written, not listed
        try {
            new LocalFilesystem()->rename($project->path('box/a.md'), $project->path('box/A.md'), overwrite: true);
        } finally {
            \chmod($project->path('box'), permissions: 0o755);
        }

        $this->assertContains('A.md', (array) \scandir($project->path('box')));
    }

    public function testALinkThatCannotMoveLeavesWhatItWouldHaveReplaced(): void
    {
        if (0 === \posix_geteuid()) {
            $this->markTestSkipped('run as root: nothing is read-only');
        }
        $project = new TempProject(['big/a.md' => '', 'locked/keep.md' => '', 'lib.md' => 'theirs']);
        \symlink($project->path('big'), $project->path('locked/lib'));
        \chmod($project->path('locked'), permissions: 0o500);
        try {
            new LocalFilesystem()->rename($project->path('locked/lib'), $project->path('lib.md'), overwrite: true);
            $this->fail('not moved');
        } catch (IOException) {
            $this->assertSame('theirs', \file_get_contents($project->path('lib.md')));
        } finally {
            \chmod($project->path('locked'), permissions: 0o755);
        }
    }

    public function testAFolderThatCannotBeRespelledKeepsWhatItHolds(): void
    {
        if (0 === \posix_geteuid()) {
            $this->markTestSkipped('run as root: nothing is read-only');
        }
        $project = new TempProject(['locked/F/a.md' => 'kept']);
        if (!\file_exists($project->path('locked/f'))) {
            $this->markTestSkipped('a case-sensitive disk: f is another name');
        }
        \chmod($project->path('locked'), permissions: 0o500);
        try {
            new LocalFilesystem()->rename($project->path('locked/F'), $project->path('locked/f'), overwrite: true);
            $this->fail('not moved');
        } catch (IOException) {
            $this->assertSame('kept', \file_get_contents($project->path('locked/F/a.md')), 'the same folder: no half copy to remove');
        } finally {
            \chmod($project->path('locked'), permissions: 0o755);
        }
    }

    public function testALinkMovedOverwritingAFileReplacesIt(): void
    {
        $project = new TempProject(['big/a.md' => '', 'lib.md' => 'theirs']);
        \symlink('big', $project->path('lib'));

        new LocalFilesystem()->rename($project->path('lib'), $project->path('lib.md'), overwrite: true);

        $this->assertSame('big', \readlink($project->path('lib.md')));
        $this->assertSame(['big', 'lib.md'], \array_values(\array_diff((array) \scandir($project->dir), ['.', '..'])), 'what it replaced removed, not left aside');
    }
}
