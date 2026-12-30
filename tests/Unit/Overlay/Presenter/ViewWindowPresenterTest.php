<?php

declare(strict_types=1);

namespace Porta\Tests\Unit\Overlay\Presenter;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Porta\Layout\ViewRegion;
use Porta\Overlay\Presenter\OverlayDelivery;
use Porta\Overlay\Presenter\ToastPresenter;
use Porta\Overlay\Presenter\ViewWindowPresenter;
use Porta\Overlay\Region\DropdownRegion;
use Porta\Overlay\Region\ModalBox;
use Porta\Overlay\State\MenuOverlayPanes;
use Porta\Overlay\State\ToastCenter;
use Porta\Overlay\State\ToastSeverity;
use Porta\Tests\Support\BuildsLayoutController;
use Porta\Tests\Support\FakeScheduler;
use Porta\Tests\Support\TestOverlayPane;
use Porta\Ui\Markup\Markup;
use Porta\Widget\Render\ModalFrame;
use Porta\Workbench\View\ViewRegistry;
use Porta\Workbench\View\ViewWindow;
use Symfony\Component\Tui\Ansi\AnsiUtils;
use Symfony\Component\Tui\Render\RenderContext;
use Symfony\Component\Tui\Render\WidgetRect;
use Symfony\Component\Tui\Style\Style;
use Symfony\Component\Tui\Widget\AbstractWidget;
use Symfony\Component\Tui\Widget\ContainerWidget;
use Symfony\Component\Tui\Widget\TextWidget;

/**
 * The view window's per-frame funnel, below the E2e level: what it does
 * before there is anything to lay out against, and once there is.
 */
final class ViewWindowPresenterTest extends TestCase
{
    use BuildsLayoutController;

    private TestOverlayPane $pane;

    private ViewWindow $window;

    private function presenter(): ViewWindowPresenter
    {
        $layout = $this->controller();
        $this->pane = new TestOverlayPane();
        $this->tui->add($this->pane);
        $this->window = new ViewWindow(new ContainerWidget());

        return new ViewWindowPresenter(
            $this->window,
            new ViewRegistry(),
            new OverlayDelivery($this->renderer, new MenuOverlayPanes([$this->pane]), $this->tui),
            $this->renderer,
            $this->tui,
            $layout,
        );
    }

    public function testNothingIsDrawnBeforeTheFirstFrameLaysTheWorkspaceOut(): void
    {
        $presenter = $this->presenter();
        $this->window->open($this->regions->mint('settings'), id: 'settings');

        $presenter->compose();

        $this->assertNull($presenter->box(), 'no pane has a rect yet: there is nothing to centre against');
        $this->assertSame([], $this->pane->windowSpans);
    }

    public function testOnceAFrameHasLandedTheWindowIsDrawnAndClosingClearsIt(): void
    {
        $presenter = $this->presenter();
        $this->tui->requestRender(force: true);
        $this->tui->processRender();
        $this->window->open($this->regions->mint('settings'), id: 'settings');

        $presenter->compose();
        $this->assertInstanceOf(ModalBox::class, $presenter->box());
        $this->assertNotSame([], $this->pane->windowSpans, 'the window reached the pane beneath it');

        $this->window->close();
        $presenter->compose();
        $this->assertNull($presenter->box());
        $this->assertSame([], $presenter->regions());
    }

    /**
     * A fresh window covers its share of the screen — unless that share is
     * too short for the tallest view, the Git view's changes column with its
     * boxed commit form, which then listed none of the changes it counted.
     * Then it takes the whole height. Here the bounds are the whole terminal.
     *
     * @return iterable<string, array{int, int, int}>
     */
    public static function heights(): iterable
    {
        yield 'a short screen: the whole height' => [30, 0, 30];
        yield 'one row short of the share: still the whole height' => [33, 0, 33];
        yield 'a share of exactly the floor is kept' => [34, 3, 27];
        yield 'a tall screen: its share, centred' => [60, 6, 48];
    }

    #[DataProvider('heights')]
    public function testAFreshWindowTakesItsShareOrTheWholeHeight(int $terminalRows, int $top, int $rows): void
    {
        $presenter = $this->hosted(new TestOverlayPane(), rows: $terminalRows);

        $presenter->compose();
        $box = $presenter->box();

        $this->assertInstanceOf(ModalBox::class, $box);
        $this->assertSame([$top, $rows], [$box->startRow, $box->rows]);
    }

    /**
     * The IDE's hosting, by hand: the frame inside a hidden host, a first
     * frame landed, and a region with $leaf as its content and $side as its
     * sidebar, arranged and open in the window.
     */
    private function hosted(TestOverlayPane $leaf, ?TestOverlayPane $side = null, int $rows = 30): ViewWindowPresenter
    {
        $layout = $this->controller(rows: $rows);
        $this->pane = new TestOverlayPane();
        $this->tui->add($this->pane);
        $host = new ContainerWidget();
        $host->setStyle(new Style(hidden: true));
        $frame = new ContainerWidget();
        $host->add($frame);
        $this->tui->add($host);
        $window = new ViewWindow($frame);
        $presenter = new ViewWindowPresenter(
            $window,
            new ViewRegistry(),
            new OverlayDelivery($this->renderer, new MenuOverlayPanes([$this->pane]), $this->tui),
            $this->renderer,
            $this->tui,
            $layout,
            frameHooks: $this->tui,
        );
        $this->tui->keepRectsOf($frame); // as Ide does
        $this->tui->requestRender(force: true);
        $this->tui->processRender();
        $region = $this->regions->mint('demo');
        $region->content()->add($leaf);
        if (null !== $side) {
            $region->sidebar()->add($side);
        }
        foreach ($region->panes() as $pane) {
            $region->area()->add($pane); // what PaneLayout::arrangeViewAreas() does in the IDE
        }
        $window->open($region, id: 'demo');

        return $presenter;
    }

    /**
     * The two premises the hosting rests on, pinned so a symfony/tui bump
     * that breaks either fails here first: rendered before the frame through
     * the tree renderer, a region's widget records its rect at the cell it is
     * drawn at; and the frame itself, which skips the hidden host, never
     * draws the region.
     */
    public function testTheRegionsWidgetsHitTestAtTheirScreenCellsAndTheFrameNeverDrawsThem(): void
    {
        $leaf = new TestOverlayPane();
        $presenter = $this->hosted($leaf);

        $presenter->compose();
        $box = $presenter->box();
        $this->assertInstanceOf(ModalBox::class, $box);
        $rect = $this->renderer->getWidgetRect($leaf);
        $this->assertInstanceOf(WidgetRect::class, $rect, 'the leaf recorded a rect');
        $this->assertSame($box->startRow + ModalFrame::CHROME_ROWS_TOP, $rect->row, 'on the window\'s first content row');
        $this->assertGreaterThan($box->col, $rect->col, 'inside the window, past its rail');
        $this->assertLessThanOrEqual($box->col + $box->width - 2, $rect->col + $rect->columns, 'and short of its far rail');

        $this->tui->requestRender(force: true);
        $this->tui->processRender();
        $this->assertSame([$rect->row, $rect->col], [$this->renderer->getWidgetRect($leaf)?->row, $this->renderer->getWidgetRect($leaf)?->col], 'a frame does not move it: the host is never laid out');
    }

    /**
     * A flush region's content takes the frame's padding row, right under the
     * title bar; its sidebar and separator keep it as an inset, so they stay
     * where an ordinary region draws them, and the window is no taller.
     */
    public function testAFlushRegionsContentTakesThePaddingRowAndItsSidebarKeepsIt(): void
    {
        $leaf = new TestOverlayPane();
        $side = new TestOverlayPane();
        $presenter = $this->hosted($leaf, $side);
        $region = $this->regions->find('demo');
        $this->assertInstanceOf(ViewRegion::class, $region);
        $region->flushContentTop();

        $presenter->compose();
        $box = $presenter->box();
        $this->assertInstanceOf(ModalBox::class, $box);
        $this->assertSame($box->startRow + ModalFrame::CHROME_ROWS_TOP - 1, $this->renderer->getWidgetRect($leaf)?->row, 'the content starts on the padding row');
        $this->assertSame($box->startRow + ModalFrame::CHROME_ROWS_TOP, $this->renderer->getWidgetRect($side)?->row, 'the sidebar keeps the padding as its inset');
        $rows = \array_values(\array_unique(\array_column($this->pane->windowSpans, 'row')));
        // The box's rows, then the shadow band under them.
        // The box's rows, and the shadow band under them where the screen has a row for it
        $this->assertSame(\range($box->startRow, $box->startRow + $box->rows - 1), \array_slice($rows, offset: 0, length: $box->rows), 'the window is exactly its box: no row added for the content');
        $this->assertLessThanOrEqual($box->startRow + $box->rows, \max($rows));
        $padding = AnsiUtils::stripAnsiCodes(\implode('', \array_column(\array_filter($this->pane->windowSpans, static fn (array $span): bool => $span['row'] === ($box->startRow + 1)), 'segment')));
        $sideRect = $this->renderer->getWidgetRect($side);
        $this->assertInstanceOf(WidgetRect::class, $sideRect);
        $this->assertStringContainsString('.', $padding, 'the content is drawn on the padding row');
        $this->assertSame(\str_repeat(' ', $sideRect->columns), \mb_substr($padding, $sideRect->col - $box->col, $sideRect->columns), 'the sidebar is not');
        $this->assertSame(2, \mb_substr_count($padding, needle: '│'), 'nor the separator: the padding row has only the rails');
    }

    /**
     * A header row spans the window above the sidebar, separator and content:
     * it takes the padding row, as a flush pane would, and the panes start
     * under it with no inset of their own.
     */
    public function testAHeaderTakesThePaddingRowAndThePanesStartUnderIt(): void
    {
        $leaf = new TestOverlayPane();
        $side = new TestOverlayPane();
        $presenter = $this->hosted($leaf, $side);
        $region = $this->regions->find('demo');
        $this->assertInstanceOf(ViewRegion::class, $region);
        $this->assertFalse($region->contentFlushTop(), 'an empty header leaves the padding row to the frame');
        $toolbar = new class extends AbstractWidget {
            public function render(RenderContext $context): array
            {
                return [\str_repeat('=', $context->getColumns())];
            }
        };
        $region->header()->add($toolbar);

        $presenter->compose();
        $box = $presenter->box();
        $this->assertInstanceOf(ModalBox::class, $box);
        $this->assertTrue($region->contentFlushTop());
        $toolbarRect = $this->renderer->getWidgetRect($toolbar);
        $this->assertInstanceOf(WidgetRect::class, $toolbarRect);
        $this->assertSame($box->startRow + ModalFrame::CHROME_ROWS_TOP - 1, $toolbarRect->row, 'the header is on the padding row');
        $this->assertSame($box->startRow + ModalFrame::CHROME_ROWS_TOP, $this->renderer->getWidgetRect($leaf)?->row, 'the content starts under it');
        $this->assertSame($box->startRow + ModalFrame::CHROME_ROWS_TOP, $this->renderer->getWidgetRect($side)?->row, 'and so does the sidebar, with no inset');
        $padding = AnsiUtils::stripAnsiCodes(\implode('', \array_column(\array_filter($this->pane->windowSpans, static fn (array $span): bool => $span['row'] === ($box->startRow + 1)), 'segment')));
        $this->assertStringContainsString(\str_repeat('=', $toolbarRect->columns), $padding, 'the header spans the window');
    }

    /** The view's controls are in the window's first rows: a card goes under them, unless it would not fit there. */
    public function testAToastDoesNotCoverTheHeadOfAnOpenWindow(): void
    {
        $presenter = $this->hosted(new TestOverlayPane(), rows: 12);
        $toasts = new ToastCenter(new FakeScheduler(), $this->tui);
        $cards = new ToastPresenter(new OverlayDelivery($this->renderer, new MenuOverlayPanes([$this->pane]), $this->tui), $toasts, window: $presenter);
        $rows = static function () use ($cards): array {
            $cards->sync();

            return \array_map(static fn (DropdownRegion $card): int => $card->top, $cards->regions());
        };
        $this->assertNull($presenter->underHead());
        $toasts->push(Markup::literal('older'), ToastSeverity::Info);
        $this->assertSame([1], $rows(), 'no window drawn');

        $presenter->compose();
        $head = ModalFrame::CHROME_ROWS_TOP + 1;
        $this->assertSame($head, $presenter->underHead(), 'the window is the whole height here');
        $this->assertSame([$head], $rows());
        $toasts->push(Markup::literal('newer'), ToastSeverity::Info);
        $this->assertSame([$head, $head + 4], $rows(), 'the next card follows');

        $region = $this->regions->find('demo');
        $region?->flushContentTop();
        $presenter->compose();
        $this->assertSame($head, $presenter->underHead(), 'a flush pane opens a row higher, but not the sidebar beside it');
        $region?->header()->add(new TextWidget("two\nrows"));
        $presenter->compose();
        $this->assertSame($head + 1, $presenter->underHead(), 'and the toolbar comes first');

        $toasts->dismissAll();
        $toasts->push(Markup::literal(\str_repeat('a long story ', times: 45)), ToastSeverity::Error);
        $this->assertSame([1], $rows(), 'covered controls rather than an error not shown');
    }

    /** A card ending on the row above the window would lay its shadow over the title. */
    public function testAToastsShadowDoesNotCoverTheTitleEither(): void
    {
        $presenter = $this->hosted(new TestOverlayPane(), rows: 40);
        $presenter->compose();
        $this->assertSame(4, $presenter->box()?->startRow);
        $toasts = new ToastCenter(new FakeScheduler(), $this->tui);
        $cards = new ToastPresenter(new OverlayDelivery($this->renderer, new MenuOverlayPanes([$this->pane]), $this->tui), $toasts, window: $presenter);
        $toasts->push(Markup::literal('three rows'), ToastSeverity::Info);
        $cards->sync();

        $this->assertSame($presenter->underHead(), $cards->regions()[0]->top);
    }
}
