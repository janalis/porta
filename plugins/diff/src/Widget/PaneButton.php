<?php

declare(strict_types=1);

namespace Porta\DiffPlugin\Widget;

use Porta\Ui\Glyphs;
use Porta\Ui\Theme\Styles;
use Porta\Widget\Render\FieldBox;
use Porta\Widget\Support\OptionTagState;

/**
 * `Diff ›` at the end of a list's first row, while the list has the window to
 * itself: the pointer's way to the pane that gave way, as that pane's own
 * `‹ Files` ({@see DiffViewWidget::onWayBack()}) is the way back.
 */
final class PaneButton
{
    /** @var array{int, int}|null its columns [start, end) in the last render; null when it was not drawn */
    private ?array $zone = null;

    private bool $hovered = false;

    /**
     * @param \Closure(): ?string $caption the pane's name, or null while it is on screen
     * @param \Closure(): void    $go
     */
    public function __construct(
        private readonly \Closure $caption,
        private readonly \Closure $go,
    ) {}

    /** The button for the end of a row $width wide; '' when there is none. */
    public function render(int $width, Styles $styles): string
    {
        $this->zone = null;
        $caption = ($this->caption)();
        if (null === $caption) {
            return '';
        }
        $caption .= ' '.Glyphs::NAV_FORWARD;
        $this->zone = [$width - FieldBox::toggleWidth($caption, rows: 1), $width];

        return FieldBox::toggle($caption, OptionTagState::of(false, $this->hovered), rows: 1, styles: $styles)[0];
    }

    /** A press on column $col of the row: whether the button took it. */
    public function press(int $col): bool
    {
        $on = $this->isAt($col);
        if ($on) {
            ($this->go)();
        }

        return $on;
    }

    /** The pointer is on column $col of the row, or off the row: whether the tint changed. */
    public function hover(?int $col): bool
    {
        $was = $this->hovered;
        $this->hovered = null !== $col && $this->isAt($col);

        return $was !== $this->hovered;
    }

    private function isAt(int $col): bool
    {
        return null !== $this->zone && $col >= $this->zone[0] && $col < $this->zone[1];
    }
}
