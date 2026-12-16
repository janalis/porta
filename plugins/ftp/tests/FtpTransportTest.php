<?php

declare(strict_types=1);

namespace Porta\FtpPlugin\Tests;

use PHPUnit\Framework\TestCase;
use Porta\Filesystem\RemoteEntry;
use Porta\Filesystem\RemoteFile;
use Porta\Filesystem\RemoteSpec;
use Porta\Filesystem\RemoteStamp;
use Porta\FtpPlugin\Credentials;
use Porta\FtpPlugin\FtpTransport;
use Porta\Tests\Support\MeetsTheStructuralVerbs;
use Porta\Tests\Support\TempProject;

/**
 * The curl command lines, run against a fake curl that serves a local
 * directory over the options the transport sends — so the URLs, the quoted
 * FTP commands and the stamps are exercised end to end, minus a server.
 */
final class FtpTransportTest extends TestCase
{
    use MeetsTheStructuralVerbs;

    private const string FAKE_CURL = __DIR__.'/fixtures/fake-curl';

    private TempProject $server;
    private FtpTransport $transport;

    protected function setUp(): void
    {
        $this->server = new TempProject(['README.md' => "# hi\n", 'src/App.php' => "<?php\n", 'a name.txt' => 'spaced']);
        $this->transport = new FtpTransport(new RemoteSpec('ftp', 'example.org', $this->server->dir), null, self::FAKE_CURL);
    }

    private function transportUnderTest(): FtpTransport
    {
        return $this->transport;
    }

    private function serverUnderTest(): TempProject
    {
        return $this->server;
    }

    public function testItListsADirectoryFromMlsd(): void
    {
        $entries = $this->answer(fn (\Closure $done) => $this->transport->list('', $done));

        $this->assertIsArray($entries);
        $byName = [];
        foreach ($entries as $entry) {
            $this->assertInstanceOf(RemoteEntry::class, $entry);
            $byName[$entry->name] = $entry;
        }
        \ksort($byName);
        $this->assertSame(['README.md', 'a name.txt', 'src'], \array_keys($byName), 'not . and ..');
        $this->assertTrue($byName['src']->isDir);
        $this->assertEquals($this->stampOf($this->server, relative: 'README.md'), $byName['README.md']->stamp, 'the same clock a fetch reads');
    }

    public function testListingAMissingDirectorySaysWhy(): void
    {
        $this->assertSame('curl: (9) Server denied you to change to the given directory', $this->answer(fn (\Closure $done) => $this->transport->list('nope', $done)));
    }

    public function testItFetchesAFileWithItsStamp(): void
    {
        $file = $this->answer(fn (\Closure $done) => $this->transport->fetch('a name.txt', $done));

        $this->assertInstanceOf(RemoteFile::class, $file);
        $this->assertSame('spaced', $file->bytes);
        $this->assertEquals($this->stampOf($this->server, relative: 'a name.txt'), $file->stamp);
    }

    public function testItWalksTheTreeOneDirectoryAtATime(): void
    {
        $this->server->write('vendor/x/Skipped.php', content: '');
        $this->server->write('deep/er/Found.php', content: '<?php');

        $entries = $this->answer(fn (\Closure $done): bool => $this->transport->walk('', ['vendor'], $done));

        $this->assertIsArray($entries);
        $byPath = [];
        foreach ($entries as $entry) {
            $this->assertInstanceOf(RemoteEntry::class, $entry);
            $byPath[$entry->name] = $entry;
        }
        \ksort($byPath);
        $this->assertSame(['README.md', 'a name.txt', 'deep', 'deep/er', 'deep/er/Found.php', 'src', 'src/App.php'], \array_keys($byPath));
        $this->assertEquals($this->stampOf($this->server, relative: 'deep/er/Found.php'), $byPath['deep/er/Found.php']->stamp);
    }

    /** A skipped path is never listed; a folder of its name elsewhere is. */
    public function testItNeverListsASkippedPath(): void
    {
        $this->server->write('lib/deps/x/Skipped.php', content: '');
        $this->server->write('src/lib/deps/Kept.php', content: '');

        $entries = $this->answer(fn (\Closure $done): bool => $this->transport->walkSkipping('', [], ['lib/deps'], $done));

        $this->assertIsArray($entries);
        $names = \array_map(static fn (RemoteEntry $entry): string => $entry->name, $entries);
        $this->assertNotContains('lib/deps', $names);
        $this->assertNotContains('lib/deps/x/Skipped.php', $names);
        $this->assertContains('lib', $names);
        $this->assertContains('src/lib/deps/Kept.php', $names);
    }

    /** A folder the server will not open is passed over; the rest of the tree stands. */
    public function testAWalkPassesOverAFolderTheServerWillNotOpen(): void
    {
        if (!$this->server->lock('mysql-data')) {
            $this->markTestSkipped('this user reads every directory');
        }

        $entries = $this->answer(fn (\Closure $done): bool => $this->transport->walk('', [], $done));

        $this->assertIsArray($entries, 'not refused');
        $names = \array_map(static fn (RemoteEntry $entry): string => $entry->name, $entries);
        $this->assertContains('src/App.php', $names);
        $this->assertContains('mysql-data', $names, 'listed by its parent; only its own listing was refused');
    }

    public function testAWalkThatCannotListSaysWhy(): void
    {
        $this->assertIsString($this->answer(fn (\Closure $done): bool => $this->transport->walk('nope', [], $done)));
    }

    /**
     * A password kept while the project is open is used from the next call —
     * the transport is not rebuilt — and a refused login is said, so the
     * plugin can ask for one.
     */
    public function testARefusedLoginIsSaidAndAPasswordKeptSinceIsUsed(): void
    {
        $home = new TempProject();
        $spec = new RemoteSpec('ftp', 'example.org', $this->server->dir, 'me');
        $refusals = 0;
        $transport = new FtpTransport($spec, Credentials::file($home->dir, $spec), self::FAKE_CURL, static function () use (&$refusals): void {
            ++$refusals;
        });
        \putenv('FAKE_FTP_PASSWORD=right');
        try {
            $this->assertSame('curl: (67) Access denied: 530', $this->answer(static fn (\Closure $done) => $transport->list('', $done)));
            $this->assertSame(1, $refusals);

            // @mago-expect lint:no-literal-password -- a test fixture value, named since mago 1.60
            Credentials::store($home->dir, $spec, password: 'right');

            $this->assertIsArray($this->answer(static fn (\Closure $done) => $transport->list('', $done)));
            $this->assertSame(1, $refusals, 'not refused this time');
        } finally {
            \putenv('FAKE_FTP_PASSWORD');
        }
    }

    public function testFetchingAMissingFileSaysWhy(): void
    {
        $this->assertSame('missing is not on the server', $this->answer(fn (\Closure $done) => $this->transport->fetch('missing', $done)));
    }

    /**
     * A fetch whose stamp could not be read says WHY — the server's own words —
     * rather than claiming the file is not there. A refused login is the
     * likeliest reason, and "README.md is not on the server" would send the
     * user looking for a file that is fine.
     */
    public function testAFetchWhoseLookupFailsSaysWhyNotThatTheFileIsMissing(): void
    {
        \putenv('FAKE_FTP_PASSWORD=right');
        try {
            $answer = $this->answer(fn (\Closure $done) => $this->transport->fetch('README.md', $done));
        } finally {
            \putenv('FAKE_FTP_PASSWORD');
        }

        $this->assertSame('curl: (67) Access denied: 530', $answer);
    }

    public function testItWritesThroughAPartialNameAndAnswersTheNewStamp(): void
    {
        $stamp = $this->answer(fn (\Closure $done) => $this->transport->put('deep/new.txt', bytes: "fresh\n", expected: null, done: $done));

        $this->assertSame("fresh\n", \file_get_contents($this->server->path('deep/new.txt')));
        $this->assertEquals($this->stampOf($this->server, relative: 'deep/new.txt'), $stamp);
        $this->assertSame([], \glob($this->server->path('deep/.porta-upload*')));
    }

    public function testAWriteOverTheStampItWasFetchedAtReplacesTheFile(): void
    {
        $this->assertInstanceOf(RemoteStamp::class, $this->answer(fn (\Closure $done) => $this->transport->put(
            'README.md',
            bytes: 'mine',
            expected: $this->stampOf($this->server, relative: 'README.md'),
            done: $done,
        )));
        $this->assertSame('mine', \file_get_contents($this->server->path('README.md')));
    }

    public function testAWriteOverAChangedOrDeletedFileIsRefused(): void
    {
        $stale = new RemoteStamp(1, 1);

        $this->assertNull($this->answer(fn (\Closure $done) => $this->transport->put('README.md', bytes: 'mine', expected: $stale, done: $done)));
        $this->assertNull($this->answer(fn (\Closure $done) => $this->transport->put('gone.txt', bytes: 'mine', expected: $stale, done: $done)));
        $this->assertSame("# hi\n", \file_get_contents($this->server->path('README.md')));
        $this->assertFileDoesNotExist($this->server->path('gone.txt'));
    }

    /** Empty as it was, a file is removed whatever time the listing read for it; written into since, it is refused. */
    public function testAFileEmptyAsItWasIsRemovedWhateverItsTime(): void
    {
        $this->server->write('empty.txt', content: '');
        $this->server->write('filled.txt', content: 'theirs');
        $listed = new RemoteStamp(0, 0); // an MLSD without `modify`

        $this->assertNull($this->answer(fn (\Closure $done) => $this->transport->removeUnchanged('empty.txt', $listed, $done)));
        $this->assertStringContainsString('filled.txt changed on the server', (string) $this->answer(fn (\Closure $done) => $this->transport->removeUnchanged('filled.txt', $listed, $done)));
        $this->server->write('one.txt', content: 'x');
        $this->assertStringContainsString(
            'one.txt changed on the server',
            (string) $this->answer(fn (\Closure $done) => $this->transport->removeUnchanged('one.txt', RemoteStamp::absent(), $done)),
            'no stamp of theirs known: not taken for empty',
        );
        $this->assertFileDoesNotExist($this->server->path('empty.txt'));
        $this->assertFileExists($this->server->path('filled.txt'));
        $this->assertFileExists($this->server->path('one.txt'));
    }

    /** A server that will not say what is there is a failure to say: nothing removed blind. */
    public function testARemovalAgainstAStampTheServerWillNotSayIsAFailure(): void
    {
        \putenv('FAKE_FTP_HEAD_DENIED=1');
        try {
            $answer = $this->answer(fn (\Closure $done) => $this->transport->removeUnchanged('README.md', $this->stampOf($this->server, relative: 'README.md'), $done));
        } finally {
            \putenv('FAKE_FTP_HEAD_DENIED');
        }
        $this->assertSame('curl: (8) Weird server reply', $answer);
        $this->assertFileExists($this->server->path('README.md'));
    }

    /** Against nothing, a write is refused over a file there and made where none is; a server not asked is a failure. */
    public function testAWriteAgainstNothingIsRefusedOverAFileThere(): void
    {
        $this->assertTrue($this->transport->refusesOverwrite());
        $this->assertFalse($this->transport->replacesFolders(), 'RNTO onto a folder is refused, its content kept');

        $this->assertNull($this->answer(fn (\Closure $done) => $this->transport->put('README.md', bytes: 'mine', expected: RemoteStamp::absent(), done: $done)));
        $this->assertSame("# hi\n", \file_get_contents($this->server->path('README.md')));
        $this->assertInstanceOf(RemoteStamp::class, $this->answer(fn (\Closure $done) => $this->transport->put('deep/new.txt', bytes: "fresh\n", expected: RemoteStamp::absent(), done: $done)));
        $this->assertSame("fresh\n", \file_get_contents($this->server->path('deep/new.txt')));
        $this->assertInstanceOf(
            RemoteStamp::class,
            $this->answer(fn (\Closure $done) => $this->transport->put('new/dir/x.txt', bytes: 'x', expected: RemoteStamp::absent(), done: $done)),
            'its folder not there yet: nothing there, made',
        );
        $this->assertSame('x', \file_get_contents($this->server->path('new/dir/x.txt')));

        \putenv('FAKE_FTP_DOWN=1');
        try {
            $answer = $this->answer(fn (\Closure $done) => $this->transport->put('other.txt', bytes: 'mine', expected: RemoteStamp::absent(), done: $done));
        } finally {
            \putenv('FAKE_FTP_DOWN');
        }
        $this->assertSame('curl: (7) Failed to connect to example.org port 21', $answer);
        \putenv('FAKE_FTP_HEAD_DENIED=1');
        try {
            $answer = $this->answer(fn (\Closure $done) => $this->transport->put('other.txt', bytes: 'mine', expected: RemoteStamp::absent(), done: $done));
        } finally {
            \putenv('FAKE_FTP_HEAD_DENIED');
        }
        $this->assertSame('curl: (8) Weird server reply', $answer, 'not told whether one is there: not written');
        $this->assertFileDoesNotExist($this->server->path('other.txt'));
    }

    /**
     * Against nothing, a write is refused over a link there too — one to
     * nothing, to a folder, to a file, in any case — though HEAD sees the
     * first two as nothing and no listing shows any: the link is someone's.
     * A folder that will not be listed is not written into blind.
     */
    public function testAWriteAgainstNothingIsRefusedOverALinkThere(): void
    {
        $shared = new TempProject(['keep.txt' => 'shared']);
        \symlink('/nonexistent', $this->server->path('dangling'));
        \symlink($shared->dir, $this->server->path('lib'));
        \symlink($shared->path('keep.txt'), $this->server->path('keep.txt'));
        \symlink('/nonexistent', $this->server->path('src/Other.php'));

        foreach (['dangling', 'lib', 'keep.txt', 'src/other.php'] as $there) {
            $this->assertNull(
                $this->answer(fn (\Closure $done) => $this->transport->put($there, bytes: 'mine', expected: RemoteStamp::absent(), done: $done)),
                "{$there}: someone's link, not written over",
            );
        }
        $this->assertSame(['/nonexistent', $shared->dir, $shared->path('keep.txt'), '/nonexistent'], \array_map(
            fn (string $link): string => (string) \readlink($this->server->path($link)),
            ['dangling', 'lib', 'keep.txt', 'src/Other.php'],
        ));
        $this->assertSame(['keep.txt'], \array_values(\array_diff((array) \scandir($shared->dir), ['.', '..'])));
        $this->assertSame('shared', \file_get_contents($shared->path('keep.txt')));
        $this->assertSame([], [...((array) \glob($this->server->dir.'/.porta*')), ...((array) \glob($this->server->path('src/.porta*')))]);

        \putenv('FAKE_FTP_MLSD_DENIED=8');
        try {
            $answer = $this->answer(fn (\Closure $done) => $this->transport->put('src/New.php', bytes: 'mine', expected: RemoteStamp::absent(), done: $done));
        } finally {
            \putenv('FAKE_FTP_MLSD_DENIED');
        }
        $this->assertSame('curl: (8) Weird server reply', $answer, 'not told what its folder holds: not written');
        $this->assertFileDoesNotExist($this->server->path('src/New.php'));
    }

    /**
     * On a server that tells case apart, a file of another spelling is
     * another file: written beside it, as over SSH. A folder or a link of
     * another spelling is not written over: a daemon on a disk that ignores
     * case would replace it, and HEAD sees neither. A folder one may write
     * into but not list (MLSD 550: curl's 19) is written into, as HEAD said.
     */
    public function testAWriteAgainstNothingIsMadeBesideAnotherSpellingOfAFileAndIntoAFolderThatWillNotList(): void
    {
        \symlink('/nonexistent', $this->server->path('src/Other.php'));
        $misses = $this->server->dir.'.misses';
        \file_put_contents($misses, data: $this->server->path('src/app.php'));
        \putenv('FAKE_FTP_HEAD_MISSES='.$misses);
        try {
            $app = $this->answer(fn (\Closure $done) => $this->transport->put('src/app.php', bytes: 'mine', expected: RemoteStamp::absent(), done: $done));
        } finally {
            \putenv('FAKE_FTP_HEAD_MISSES');
        }
        $folder = $this->answer(fn (\Closure $done) => $this->transport->put('SRC', bytes: 'mine', expected: RemoteStamp::absent(), done: $done));
        $link = $this->answer(fn (\Closure $done) => $this->transport->put('src/other.php', bytes: 'mine', expected: RemoteStamp::absent(), done: $done));
        $this->assertInstanceOf(RemoteStamp::class, $app, 'another spelling of a file: another file');
        $this->assertFileDoesNotExist($misses, 'its HEAD was asked');
        $this->assertSame('mine', \file_get_contents($this->server->path('src/app.php')), 'beside App.php, or over it where this disk ignores case');
        $this->assertNull($folder, 'another spelling of a folder: not written over');
        $this->assertDirectoryExists($this->server->path('src'));
        $this->assertNull($link, 'another spelling of a link: not written over');
        $this->assertSame('/nonexistent', \readlink($this->server->path('src/Other.php')));

        \putenv('FAKE_FTP_MLSD_DENIED=19');
        try {
            $answer = $this->answer(fn (\Closure $done) => $this->transport->put('src/New.php', bytes: 'mine', expected: RemoteStamp::absent(), done: $done));
        } finally {
            \putenv('FAKE_FTP_MLSD_DENIED');
        }
        $this->assertInstanceOf(RemoteStamp::class, $answer, 'a folder one may not list: written, as before the listing was asked');
        $this->assertSame('mine', \file_get_contents($this->server->path('src/New.php')));

        \putenv('FAKE_FTP_MLSD_DENIED=19');
        try {
            $moved = $this->answer(fn (\Closure $done) => $this->transport->renameOntoNothing('README.md', to: 'src/Moved.md', done: $done));
        } finally {
            \putenv('FAKE_FTP_MLSD_DENIED');
        }
        $this->assertSame('curl: (19) RETR response: 550', $moved, 'a move still asks to see its folder');
        \file_put_contents($misses, data: $this->server->path('README.md'));
        \putenv('FAKE_FTP_HEAD_MISSES='.$misses);
        try {
            $over = $this->answer(fn (\Closure $done) => $this->transport->put('README.md', bytes: 'mine', expected: RemoteStamp::absent(), done: $done));
        } finally {
            \putenv('FAKE_FTP_HEAD_MISSES');
        }
        $this->assertNull($over, 'a file at the very name its listing shows, HEAD missing it: not written over');
        $this->assertSame("# hi\n", \file_get_contents($this->server->path('README.md')));
    }

    /** Onto nothing, a folder is made with those above it, and refused over anything there — someone's folder too. */
    public function testAFolderMadeOntoNothingIsRefusedOverAnythingThere(): void
    {
        $this->server->write('theirs/in.txt', content: 'theirs');
        \symlink('/nonexistent', $this->server->path('dangling'));
        foreach (['theirs', 'README.md', 'dangling'] as $there) {
            $this->assertNotNull($this->answer(fn (\Closure $done) => $this->transport->mkdirOntoNothing($there, $done)), $there);
        }
        $this->assertSame(['in.txt'], \array_values(\array_diff((array) \scandir($this->server->path('theirs')), ['.', '..'])));
        $this->assertSame("# hi\n", \file_get_contents($this->server->path('README.md')));
        $this->assertTrue(\is_link($this->server->path('dangling')));
        $this->assertNull($this->answer(fn (\Closure $done) => $this->transport->mkdirOntoNothing('deep/new', $done)));
        $this->assertDirectoryExists($this->server->path('deep/new'), 'the folder above made too');
        $this->assertNull($this->answer(fn (\Closure $done) => $this->transport->mkdirOntoNothing('deep/other', $done)), 'the folder above there already');
    }

    /** Onto nothing, a move is refused over a file there and made where none is. */
    public function testAMoveOntoNothingIsRefusedOverAFileThere(): void
    {
        $this->server->write('mine.txt', content: 'mine');

        $this->assertSame('README.md is on the server: not moved over', $this->answer(fn (\Closure $done) => $this->transport->renameOntoNothing('mine.txt', to: 'README.md', done: $done)));
        $this->assertSame(["# hi\n", 'mine'], [\file_get_contents($this->server->path('README.md')), \file_get_contents($this->server->path('mine.txt'))]);
        \mkdir($this->server->path('folder'));
        \symlink('/nonexistent', $this->server->path('dangling'));
        $this->server->write('Taken.txt', content: 'theirs');
        foreach (['folder', 'dangling', 'taken.txt'] as $there) {
            $this->assertSame(
                "{$there} is on the server: not moved over",
                $this->answer(fn (\Closure $done) => $this->transport->renameOntoNothing('mine.txt', to: $there, done: $done)),
                'what HEAD cannot see',
            );
        }
        $this->assertNull($this->answer(fn (\Closure $done) => $this->transport->renameOntoNothing('mine.txt', to: 'MINE.txt', done: $done)), 'itself, in another case');
        $this->assertNull($this->answer(fn (\Closure $done) => $this->transport->renameOntoNothing('MINE.txt', to: 'mine.txt', done: $done)));
        $this->assertNull($this->answer(fn (\Closure $done) => $this->transport->renameOntoNothing('mine.txt', to: 'deep/mine.txt', done: $done)));
        $this->assertSame('mine', \file_get_contents($this->server->path('deep/mine.txt')), 'its folder not there yet: nothing there, moved');
        $misses = $this->server->dir.'.misses';
        \file_put_contents($misses, data: 'README.md');
        \putenv('FAKE_FTP_MLSD_MISSES='.$misses);
        \putenv('FAKE_FTP_RNTO_KEEPS=1');
        try {
            $this->assertSame(
                'curl: (21) QUOT command failed with 550',
                $this->answer(fn (\Closure $done) => $this->transport->renameOntoNothing('deep/mine.txt', to: 'README.md', done: $done)),
                'not listed, but there: the server refuses',
            );
            $this->assertFileDoesNotExist($misses, 'the listing missed it');
        } finally {
            if (\is_file($misses)) {
                \unlink($misses);
            } // read by the listing it misses from: gone unless the test failed first
            \putenv('FAKE_FTP_MLSD_MISSES');
            \putenv('FAKE_FTP_RNTO_KEEPS');
        }
        $this->assertSame(["# hi\n", 'mine'], [\file_get_contents($this->server->path('README.md')), \file_get_contents($this->server->path('deep/mine.txt'))], 'never set aside and removed');
        \putenv('FAKE_FTP_DOWN=1');
        try {
            $this->assertSame('curl: (7) Failed to connect to example.org port 21', $this->answer(fn (\Closure $done) => $this->transport->renameOntoNothing(
                'deep/mine.txt',
                to: 'mine.txt',
                done: $done,
            )));
        } finally {
            \putenv('FAKE_FTP_DOWN');
        }
    }

    public function testAFailedUploadSaysWhy(): void
    {
        $this->server->write('file', content: 'x');

        $this->assertIsString($this->answer(fn (\Closure $done) => $this->transport->put('file/under.txt', bytes: 'x', expected: null, done: $done)));
    }

    public function testRemovalsThatFailSayWhy(): void
    {
        $this->assertSame('curl: (21) QUOT command failed with 550', $this->answer(fn (\Closure $done) => $this->transport->remove('missing', isDir: false, done: $done)));
        $this->assertIsString($this->answer(fn (\Closure $done) => $this->transport->remove('missing', isDir: true, done: $done)), 'a directory that cannot be listed');
        \chmod($this->server->path('src'), permissions: 0o500);
        try {
            $this->assertIsString($this->answer(fn (\Closure $done) => $this->transport->remove('src', isDir: true, done: $done)), 'what it holds cannot go');
        } finally {
            \chmod($this->server->path('src'), permissions: 0o755);
        }
    }

    public function testAFileMovedOntoOneAServerKeepsReplacesIt(): void
    {
        \putenv('FAKE_FTP_RNTO_KEEPS=1');
        try {
            $this->assertNull($this->answer(fn (\Closure $done) => $this->transport->rename('a name.txt', to: 'README.md', done: $done)));
        } finally {
            \putenv('FAKE_FTP_RNTO_KEEPS');
        }

        $this->assertSame('spaced', \file_get_contents($this->server->path('README.md')));
        $this->assertSame([], \preg_grep('/^\.porta/', (array) \scandir($this->server->dir)), 'what it replaced removed as a file');
    }

    public function testAMoveRefusedOntoAFileSaysWhyAndLeavesIt(): void
    {
        $log = $this->server->path('curl.log');
        \putenv('FAKE_CURL_LOG='.$log);
        try {
            $this->assertSame('curl: (21) QUOT command failed with 550', $this->answer(fn (\Closure $done) => $this->transport->rename('missing', to: 'README.md', done: $done)));
        } finally {
            \putenv('FAKE_CURL_LOG');
        }

        $this->assertSame("# hi\n", \file_get_contents($this->server->path('README.md')));
        $this->assertStringNotContainsString('replaced-', (string) \file_get_contents($log), 'without a source, nothing is set aside');
    }

    public function testAnAnswerLostOnceTheMoveLandedSetsNothingAside(): void
    {
        $log = $this->server->path('curl.log');
        \putenv('FAKE_CURL_LOG='.$log);
        \putenv('FAKE_FTP_RNTO_LOST=1');
        try {
            $this->assertStringContainsString('(56)', (string) $this->answer(fn (\Closure $done) => $this->transport->rename('a name.txt', to: 'README.md', done: $done)));
        } finally {
            \putenv('FAKE_CURL_LOG');
            \putenv('FAKE_FTP_RNTO_LOST');
        }

        $this->assertSame('spaced', \file_get_contents($this->server->path('README.md')), 'moved: what the user moved stays where it went');
        $this->assertStringNotContainsString('replaced-', (string) \file_get_contents($log));
    }

    public function testDotsTypedAsFoldersAreNeverEntries(): void
    {
        \putenv('FAKE_FTP_DOTS_TYPED=1');
        try {
            $entries = $this->answer(fn (\Closure $done) => $this->transport->list('src', $done));
        } finally {
            \putenv('FAKE_FTP_DOTS_TYPED');
        }

        $this->assertIsArray($entries);
        $this->assertSame(['App.php'], \array_map(static fn (RemoteEntry $e): string => $e->name, $entries));
    }

    public function testAFolderIsRemovedWithItsLinksAndPartialsNotWhatTheyPointAt(): void
    {
        $shared = new TempProject(['keep.txt' => 'shared']);
        $this->server->write('gone/.porta-upload-x-a.txt', content: 'cut');
        \symlink($shared->dir, $this->server->path('gone/link'));

        $this->assertNull($this->answer(fn (\Closure $done) => $this->transport->remove('gone', isDir: true, done: $done)));
        $this->assertDirectoryDoesNotExist($this->server->path('gone'));
        $this->assertSame('shared', \file_get_contents($shared->path('keep.txt')));
    }

    public function testAFolderMovedOntoAFullOneIsRefusedAndBothKept(): void
    {
        $this->server->write('lib/old.txt', content: 'old');

        $this->assertIsString($this->answer(fn (\Closure $done) => $this->transport->rename('src', to: 'lib', done: $done)));
        $this->assertSame('old', \file_get_contents($this->server->path('lib/old.txt')));
        $this->assertFileExists($this->server->path('src/App.php'));
        $this->assertSame([], \glob($this->server->dir.'/.porta*'));
    }

    public function testAFolderMovedOntoALinkIsRefusedNothingRemovedThroughIt(): void
    {
        $shared = new TempProject(['keep.txt' => 'shared']);
        \symlink($shared->dir, $this->server->path('lib'));

        $this->assertIsString($this->answer(fn (\Closure $done) => $this->transport->rename('src', to: 'lib', done: $done)));
        $this->assertTrue(\is_link($this->server->path('lib')));
        $this->assertSame(['keep.txt'], \array_values(\array_diff((array) \scandir($shared->dir), ['.', '..'])));
    }

    public function testAFileMovedOntoALinkReplacesTheLinkNotWhatItPointsAt(): void
    {
        $shared = new TempProject(['keep.txt' => 'shared']);
        \symlink($shared->path('keep.txt'), $this->server->path('lib.txt'));
        \putenv('FAKE_FTP_RNTO_KEEPS=1');
        try {
            $this->assertNull($this->answer(fn (\Closure $done) => $this->transport->rename('a name.txt', to: 'lib.txt', done: $done)));
        } finally {
            \putenv('FAKE_FTP_RNTO_KEEPS');
        }

        $this->assertFalse(\is_link($this->server->path('lib.txt')));
        $this->assertSame('spaced', \file_get_contents($this->server->path('lib.txt')));
        $this->assertSame('shared', \file_get_contents($shared->path('keep.txt')));
        $this->assertSame([], \glob($this->server->dir.'/.porta*'));
    }

    public function testAFileMovedOntoAFolderIsRefusedAndTheFolderKept(): void
    {
        $this->assertIsString($this->answer(fn (\Closure $done) => $this->transport->rename('README.md', to: 'src', done: $done)));
        $this->assertFileExists($this->server->path('src/App.php'));
        $this->assertFileExists($this->server->path('README.md'));
    }

    public function testAFileMoveRefusedAfterSettingAsideWhatIsThereLeavesItAsItWas(): void
    {
        if (0 === \posix_geteuid()) {
            $this->markTestSkipped('run as root: nothing is read-only');
        }
        $this->server->write('locked/new.txt', content: 'new');
        \chmod($this->server->path('locked'), permissions: 0o500); // new.txt cannot leave it
        try {
            $this->assertIsString($this->answer(fn (\Closure $done) => $this->transport->rename('locked/new.txt', to: 'README.md', done: $done)));
        } finally {
            \chmod($this->server->path('locked'), permissions: 0o755);
        }

        $this->assertSame("# hi\n", \file_get_contents($this->server->path('README.md')), 'put back');
        $this->assertSame([], \glob($this->server->dir.'/.porta*'));
    }

    public function testAFileThatCannotBeSetAsideIsLeftAsItWas(): void
    {
        if (0 === \posix_geteuid()) {
            $this->markTestSkipped('run as root: nothing is read-only');
        }
        $this->server->write('locked/a.txt', content: 'a');
        $this->server->write('locked/b.txt', content: 'b');
        \chmod($this->server->path('locked'), permissions: 0o500);
        try {
            $this->assertIsString($this->answer(fn (\Closure $done) => $this->transport->rename('locked/a.txt', to: 'locked/b.txt', done: $done)));
        } finally {
            \chmod($this->server->path('locked'), permissions: 0o755);
        }

        $this->assertSame(['a.txt', 'b.txt'], \array_values(\array_diff((array) \scandir($this->server->path('locked')), ['.', '..'])));
    }

    public function testANameWithALineBreakIsNeverSent(): void
    {
        $this->assertSame('a name with a line break in it cannot be sent over FTP', $this->answer(fn (\Closure $done) => $this->transport->remove("x\r\nDELE README.md", isDir: false, done: $done)));
        $this->assertSame('a name with a line break in it cannot be sent over FTP', $this->answer(fn (\Closure $done) => $this->transport->put(
            "x\nDELE README.md",
            bytes: 'x',
            expected: null,
            done: $done,
        )));
        $this->assertFileExists($this->server->path('README.md'));
    }

    public function testTheCommandLineCarriesCredentialsAndTls(): void
    {
        $home = new TempProject(['x.netrc' => 'machine example.org login me password p']);
        $transport = new FtpTransport(new RemoteSpec('ftps', 'example.org', '/srv/my site', 'me', 2121), $home->path('x.netrc'));

        $this->assertSame(
            [
                'curl',
                '--silent',
                '--show-error',
                '--connect-timeout',
                '10',
                '--speed-limit',
                '1',
                '--speed-time',
                '30',
                '--netrc-file',
                $home->path('x.netrc'),
                '--ssl-reqd',
                '--head',
                '--',
                'ftp://example.org:2121/%2F/srv/my%20site/a.txt',
            ],
            $transport->command(['--head'], $transport->url('a.txt')),
        );
        $this->assertNotContains('--netrc-file', new FtpTransport(new RemoteSpec('ftp', 'h', '/'), $home->path('none.netrc'))->command([], url: 'u'), 'no password kept: anonymous');
    }

    public function testUrlsAreAbsoluteOrRelativeToTheLoginDirectory(): void
    {
        $root = new FtpTransport(new RemoteSpec('ftp', 'h', '/'), null);
        $home = new FtpTransport(new RemoteSpec('ftp', 'h', '.'), null);

        $this->assertSame('ftp://h/%2F/', $root->directoryUrl(''));
        $this->assertSame('ftp://h/%2F/a/b.txt', $root->url('a/b.txt'));
        $this->assertSame('ftp://h/', $home->directoryUrl(''));
        $this->assertSame('ftp://h/site/', $home->directoryUrl('site'));
    }

    public function testAServerThatCannotBeAskedIsAFailureNeverAConflict(): void
    {
        \putenv('FAKE_FTP_DOWN=1');
        try {
            $answer = $this->answer(fn (\Closure $done) => $this->transport->put('README.md', bytes: 'mine', expected: $this->stampOf($this->server, relative: 'README.md'), done: $done));
        } finally {
            \putenv('FAKE_FTP_DOWN');
        }

        $this->assertSame('curl: (7) Failed to connect to example.org port 21', $answer, 'not null: that would have the next save overwrite blind');
        $this->assertSame("# hi\n", \file_get_contents($this->server->path('README.md')));
    }

    public function testALoginRefusalIsKnownForOne(): void
    {
        $this->assertTrue($this->transport->refusesLogin('curl: (67) Access denied: 530'));
        $this->assertFalse($this->transport->refusesLogin('curl: (7) Failed to connect to example.org port 21'));
    }

    public function testAPartialLeftBehindIsNeverListed(): void
    {
        $this->server->write('.porta-upload-0a1b2c3d-README.md', content: 'half');

        $entries = $this->answer(fn (\Closure $done) => $this->transport->list('', $done));

        $this->assertIsArray($entries);
        $this->assertNotContains('.porta-upload-0a1b2c3d-README.md', \array_map(static fn (RemoteEntry $e): string => $e->name, $entries));
    }

    public function testNoMoreThanTwoConnectionsAtOnce(): void
    {
        $log = $this->server->path('curl.log');
        \putenv('FAKE_CURL_LOG='.$log);
        \putenv('FAKE_CURL_TRACK='.$this->server->path('running'));
        try {
            $answers = [];
            foreach (['README.md', 'src/App.php', 'a name.txt', 'README.md'] as $path) {
                $this->transport->fetch($path, static function (mixed $answer) use (&$answers): void {
                    $answers[] = $answer;
                });
            }
            $this->await(static function () use (&$answers): bool {
                return 4 === \count($answers);
            }, what: 'every fetch');
        } finally {
            \putenv('FAKE_CURL_LOG');
            \putenv('FAKE_CURL_TRACK');
        }

        $this->assertContainsOnlyInstancesOf(RemoteFile::class, $answers);
        $this->assertLessThanOrEqual(2, (int) \file_get_contents($this->server->path('running.max')));
    }
}
