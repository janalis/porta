<?php

declare(strict_types=1);

namespace Porta\Tests\Unit\Filesystem;

use PHPUnit\Framework\TestCase;
use Porta\Filesystem\ListingOrder;

/** Listings and walks numbered as they are asked, and when the walk is asked again. */
final class ListingOrderTest extends TestCase
{
    public function testAWalkIsAskedAgainOnlyOnceItLandedAndNothingOfOursIsQueued(): void
    {
        $order = new ListingOrder();
        $this->assertTrue($order->due(0), 'never asked');
        $order->walking();
        $first = $order->walk(['dst', 'moved']);
        $this->assertFalse($order->due(0));

        $this->assertTrue($order->heldBack('dst/sub', $first, here: false), 'under a folder held');
        $this->assertFalse($order->due(0), 'still landing');
        $order->walkLanded($first);
        $this->assertFalse($order->due(1), 'a change of ours still queued');
        $this->assertTrue($order->due(0));

        $order->walking();
        $order->walkLanded($order->walk([]));
        $this->assertFalse($order->due(0), 'asked again once, not after every walk');
    }

    public function testEachWalkHoldsBackWhatWasOnItsWayAsItWasAsked(): void
    {
        $order = new ListingOrder();
        $first = $order->walk(['dst']);
        $second = $order->walk([]);

        $this->assertTrue($order->heldBack('dst/sub', $first, here: false));
        $this->assertFalse($order->heldBack('dst/sub', $second, here: false), 'not the first\'s');
    }

    public function testAFileSavedAsTheWalkWasAskedIsLeftButAsksNoSecondWalk(): void
    {
        $order = new ListingOrder();
        $order->walking();
        $ask = $order->walk(['README.md']);

        $this->assertTrue($order->heldBack('README.md', $ask, here: true));
        $this->assertFalse($order->heldBack('README.md.bak', $ask, here: true), 'a name that only begins the same');
        $order->walkLanded($ask);
        $this->assertFalse($order->due(0));
    }

    public function testAFileMovedOrRemovedAsTheWalkWasAskedAsksASecondWalk(): void
    {
        $order = new ListingOrder();
        $order->walking();
        $ask = $order->walk(['old.php', 'saved.php']);

        $this->assertTrue($order->heldBack('old.php', $ask, here: false), 'the server may refuse the move: asked again');
        $order->walkLanded($ask);
        $this->assertTrue($order->due(0));
    }

    public function testAWalkLostWithTheLinkIsAskedAgain(): void
    {
        $order = new ListingOrder();
        $order->walking();
        $order->walk(['dst']);

        $order->walkAgain();

        $this->assertTrue($order->due(1), 'asked once the link is back, whatever is queued');
    }

    public function testAListingAskedAfterAWalkIsNewerThanIt(): void
    {
        $order = new ListingOrder();
        $before = $order->listing();
        $walk = $order->walk([]);
        $after = $order->listing();
        $order->landed('a', $before);
        $order->landed('b', $after);

        $this->assertFalse($order->newerThan('a', $walk));
        $this->assertTrue($order->newerThan('b', $walk));
        $this->assertFalse($order->newerThan('c', $walk), 'never listed');
    }
}
