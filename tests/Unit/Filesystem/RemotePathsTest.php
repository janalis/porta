<?php

declare(strict_types=1);

namespace Porta\Tests\Unit\Filesystem;

use PHPUnit\Framework\TestCase;
use Porta\Filesystem\RemotePaths;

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
}
