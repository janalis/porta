<?php

declare(strict_types=1);

namespace Porta\ReviewPlugin\View;

use Porta\Input\HitTester;
use Porta\Input\MouseEvent;
use Porta\ReviewPlugin\Widget\ChangesetWidget;
use Porta\ReviewPlugin\Widget\ReplyBoxWidget;
use Porta\ReviewPlugin\Widget\ReviewListWidget;
use Porta\Workbench\View\ViewHost;
use Porta\Workbench\View\ViewPointer;
use Porta\Workbench\View\WheelAxis;
use Porta\Workbench\View\WheelGesture;

/**
 * The review view's pointer: a click focuses the pane it lands in and acts
 * there — an entry shows, a row takes the caret, a Viewed box is ticked, the
 * Send button sends — and the pointer tints what a click would act on. The
 * wheel scrolls the pane it is over, and that alone.
 * The divider between the column and the pane is core's, like every view's.
 */
final readonly class ReviewMouseRouter implements ViewPointer
{
    public function __construct(
        private HitTester $hit,
        private ViewHost $host,
        private ReviewListWidget $list,
        private ReplyBoxWidget $reply,
        private ChangesetWidget $content,
    ) {}

    #[\Override]
    public function continueDrag(MouseEvent $mouse): bool
    {
        return false; // nothing here drags
    }

    #[\Override]
    public function cancelDrag(): void
    {
        // Nothing here drags, so a fresh press has nothing to disarm.
    }

    #[\Override]
    public function press(MouseEvent $mouse): bool
    {
        return match (true) {
            null !== ($rel = $this->hit->hit($this->list, $mouse->row, $mouse->col)) => $this->pressList($rel['row'], $rel['col']),
            null !== ($rel = $this->hit->hit($this->reply, $mouse->row, $mouse->col)) => $this->pressReply($rel['row']),
            null !== ($rel = $this->hit->hit($this->content, $mouse->row, $mouse->col)) => $this->pressContent($rel['row'], $rel['col']),
            default => false,
        };
    }

    private function pressList(int $row, int $col): bool
    {
        $this->host->focus($this->list);
        $this->list->handleClick($row, $col);

        return true;
    }

    private function pressReply(int $row): bool
    {
        $this->host->focus($this->reply);
        $this->reply->handleClick($row);

        return true;
    }

    private function pressContent(int $row, int $col): bool
    {
        $this->host->focus($this->content);
        $this->content->handleClick($row, $col);

        return true;
    }

    #[\Override]
    public function hover(MouseEvent $mouse): void
    {
        $rows = $this->hit->hover($mouse->row, $mouse->col, $this->reply, $this->list);
        $rel = $this->hit->hit($this->content, $mouse->row, $mouse->col);
        $toggle = null === $rel ? $this->content->clearHeaderHover() : $this->content->hoverHeader($rel['row'], $rel['col']);
        $onList = $this->hit->hit($this->list, $mouse->row, $mouse->col);
        $button = $this->list->hoverButton(null !== $onList && 0 === $onList['row'] ? $onList['col'] : null);
        if ($rows || $toggle || $button) {
            $this->host->invalidate();
        }
    }

    #[\Override]
    public function wheel(WheelGesture $gesture): bool
    {
        $mouse = $gesture->mouse;
        $sideways = WheelAxis::Horizontal === $gesture->axis;
        // Only the diffs go sideways.
        $scroll = match (true) {
            null !== $this->hit->hit($this->content, $mouse->row, $mouse->col) => $sideways ? $this->content->scrollHBy(...) : $this->content->scrollBy(...),
            !$sideways && null !== $this->hit->hit($this->list, $mouse->row, $mouse->col) => $this->list->scrollBy(...),
            default => null,
        };
        if (null !== $scroll) {
            $scroll($gesture->step);
        }

        return null !== $scroll;
    }
}
