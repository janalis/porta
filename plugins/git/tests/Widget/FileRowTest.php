<?php

declare(strict_types=1);

namespace Porta\GitPlugin\Tests\Widget;

use PHPUnit\Framework\TestCase;
use Porta\GitPlugin\Widget\FileRow;
use Porta\Ui\Theme\Styles;
use Symfony\Component\Tui\Ansi\AnsiUtils;

/** One changed file's row: what gives way, and in what order, as the width runs out. */
final class FileRowTest extends TestCase
{
    /** Narrower than the letter: the letter cut to the width, not the row past it. */
    public function testNarrowerThanTheLetterIsTheLetterCut(): void
    {
        $this->assertSame(' …', self::row('src/a.php', width: 2));
    }

    /** Two columns of folder are room for the ellipsis and the slash; one is not. */
    public function testTwoColumnsOfFolderStillSayThereIsOne(): void
    {
        $this->assertSame('…/x.php M ', self::row('abc/x.php', width: 10));
        $this->assertSame('abc/x.php M ', self::row('abc/x.php', width: 12), 'the folder whole once it fits');
        $this->assertSame('x.php  M ', self::row('abc/x.php', width: 9), 'one column: the name alone');
    }

    /** The folder's end is kept by character, never by byte. */
    public function testAFoldersTailIsCutByCharacter(): void
    {
        $this->assertSame('…sé/x.php M ', self::row('dossé/x.php', width: 12));
    }

    /** A detail stands before the letter, and it is the path that gives way. */
    public function testADetailStandsBeforeTheLetter(): void
    {
        $this->assertSame('abc/x.php     +5 -3 M ', self::row('abc/x.php', width: 22, detail: '+5 -3'));
        $this->assertSame('…/x.php +5 -3 M ', self::row('abc/x.php', width: 16, detail: '+5 -3'));
    }

    private static function row(string $path, int $width, string $detail = ''): string
    {
        return AnsiUtils::stripAnsiCodes(FileRow::render($path, status: 'M', width: $width, styles: Styles::dark(), detail: $detail));
    }
}
