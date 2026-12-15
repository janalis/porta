<?php

declare(strict_types=1);

namespace Porta\Tests\Unit\Filesystem;

use PHPUnit\Framework\TestCase;
use Porta\Filesystem\RemotePaths;
use Porta\Tests\Support\TempProject;

/** Path-keyed maps pruned by what went. */
final class RemotePathsTest extends TestCase
{
    public function testAFolderHasNoStampToTellItBy(): void
    {
        $file = RemotePaths::stampOf(['dir' => false, 'size' => 3, 'mtime' => 7, 'fetched' => false]);

        $this->assertSame([3, 7], [$file?->size, $file?->mtime]);
        $this->assertNull(RemotePaths::stampOf(['dir' => true, 'size' => 0, 'mtime' => 0, 'fetched' => false]));
        $this->assertNull(RemotePaths::stampOf(null));
    }

    public function testWithoutEachDropsWhatIsAtOrUnderAnyOfThemAndNothingBesideThem(): void
    {
        $keyed = ['a' => 1, 'a/b' => 2, 'a/b/c' => 3, 'ab' => 4, 'c/d' => 5, '' => 6, '7' => 7];

        $this->assertSame(['ab' => 4, '' => 6, 7 => 7], RemotePaths::withoutEach($keyed, ['a', 'c']));
        $this->assertSame($keyed, RemotePaths::withoutEach($keyed, []));
        $this->assertSame(['a' => 1, 'a/b' => 2, 'a/b/c' => 3, 'ab' => 4, 'c/d' => 5, 7 => 7], RemotePaths::withoutEach($keyed, ['']), 'the root: only itself, as without() has it');
        $this->assertSame(RemotePaths::without($keyed, ''), RemotePaths::withoutEach($keyed, ['']));
    }

    /** Top down — a folder is made in the one above it, made first — refused ones here above those not here yet; never the file's own name. */
    public function testWhatAWriteMakesAboveItIsTopDown(): void
    {
        $root = new TempProject(['a/b/kept.md' => 'x', 'z.md' => 'x']);
        $refused = static fn (string $folder): bool => \in_array($folder, ['a', 'a/b', 'z.md'], strict: true);

        $this->assertSame(['a', 'a/b', 'a/b/c', 'a/b/c/d'], RemotePaths::above($root->dir, 'a/b/c/d/new.md', $refused));
        $this->assertSame(['a', 'a/b'], RemotePaths::above($root->dir, 'a/b/z.md', $refused));
        $this->assertSame([], RemotePaths::above($root->dir, 'z.md', $refused), 'at the root: nothing above');
        $this->assertSame([], RemotePaths::above($root->dir, null, $refused), 'outside the project');
    }
}
