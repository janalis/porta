<?php

declare(strict_types=1);

namespace Porta\DiffPlugin\Tests\Widget;

use PHPUnit\Framework\TestCase;
use Porta\DiffPlugin\Widget\PaneButton;
use Porta\Ui\Theme\Styles;
use Symfony\Component\Tui\Ansi\AnsiUtils;

final class PaneButtonTest extends TestCase
{
    public function testItEndsTheRowAndGoesWhereItSaysWhileThatPaneIsAway(): void
    {
        $away = null;
        $went = 0;
        $button = new PaneButton(
            static function () use (&$away): ?string {
                return $away;
            },
            static function () use (&$went): void {
                ++$went;
            },
        );
        $styles = Styles::dark();
        $this->assertSame('', $button->render(40, $styles));
        $this->assertFalse($button->press(39), 'nothing to press');

        $away = 'Diff';
        $drawn = $button->render(40, $styles);
        $columns = AnsiUtils::visibleWidth($drawn);
        $this->assertStringContainsString('Diff ›', AnsiUtils::stripAnsiCodes($drawn));
        $this->assertFalse($button->press(39 - $columns), 'the cell before it');
        $this->assertTrue($button->press(40 - $columns));
        $this->assertTrue($button->press(39));
        $this->assertFalse($button->press(40));
        $this->assertSame(2, $went);

        $this->assertTrue($button->hover(39));
        $this->assertFalse($button->hover(38), 'still on it');
        $this->assertNotSame($drawn, $button->render(40, $styles), 'it answers the pointer');
        $this->assertTrue($button->hover(null));
        $this->assertSame($drawn, $button->render(40, $styles));

        $away = null;
        $button->render(40, $styles);
        $this->assertFalse($button->press(39), 'gone with the pane\'s return');
    }
}
