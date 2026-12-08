<?php

declare(strict_types=1);

namespace Porta\Tests\Unit\Search;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Porta\Search\GrepHits;

/** Which of grep's output lines are its hits: each it prints begins with a path from what it was handed. */
final class GrepHitsTest extends TestCase
{
    /** @return iterable<string, array{list<string>, string, ?string}> */
    public static function lines(): iterable
    {
        yield 'the root' => [['.'], './src/a.php:1:x', 'src/a.php'];
        yield 'the root, with the NUL' => [['.'], "./src/a.php\0001:x", 'src/a.php'];
        yield "a login's banner" => [['.'], 'Last login: Tue Dec  8 12:22:55 2026', null];
        yield 'not from the root as handed' => [['.'], 'src/a.php:1:x', null];
        yield 'the root, as ugrep names it, with the NUL' => [['.'], "src/a.php\0001:x", 'src/a.php'];
        yield 'a folder' => [['src'], 'src/a.php:1:x', 'src/a.php'];
        yield 'a folder, with the NUL' => [['src'], "src/d/a.php\0001:x", 'src/d/a.php'];
        yield 'a sibling sharing its start' => [['src'], 'src2/a.php:1:x', null];
        yield 'a file' => [['src/a.php'], 'src/a.php:1:x', 'src/a.php'];
        yield 'a file, with the NUL' => [['src/a.php'], "src/a.php\0001:x", 'src/a.php'];
        yield 'a folder handed whole' => [['vendor/.'], 'vendor/./b.php:1:x', 'vendor/b.php'];
        yield 'the root, as ./' => [['./'], './src/a.php:1:x', 'src/a.php'];
        yield 'a folder, as ./src/' => [['./src/'], './src/a.php:1:x', 'src/a.php'];
        yield 'one of several' => [['src', 'lib'], 'lib/c.php:1:x', 'lib/c.php'];
        yield 'a banner, among several' => [['src', 'lib'], 'Welcome: 1:2:3', null];
        yield 'a fake printing ./ before a folder' => [['src'], './src/a.php:1:x', 'src/a.php'];
        yield 'none handed: no check' => [[], 'Last login: Tue Dec  8 12:22:55 2026', 'Last login: Tue Dec  8 12'];
    }

    /** @param list<string> $operands */
    #[DataProvider('lines')]
    public function testALineIsAHitOnlyFromWhatGrepWasHanded(array $operands, string $line, ?string $path): void
    {
        $hits = new GrepHits(\sys_get_temp_dir(), $operands);

        $this->assertSame($path, $hits->hit($line)['path']);
        $this->assertSame(null !== $path, $hits->anyHit("nothing here\n".$line));
    }
}
