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
        $first = $order->walk(['dst', 'moved'], []);
        $this->assertFalse($order->due(0));

        $this->assertTrue($order->heldBack('dst/sub', $first), 'under a folder held');
        $this->assertFalse($order->due(0), 'still landing');
        $order->walkLanded($first);
        $this->assertFalse($order->due(1), 'a change of ours still queued');
        $this->assertTrue($order->due(0));

        $order->walking();
        $order->walkLanded($order->walk([], []));
        $this->assertFalse($order->due(0), 'asked again once, not after every walk');
    }

    public function testEachWalkHoldsBackWhatWasOnItsWayAsItWasAsked(): void
    {
        $order = new ListingOrder();
        $first = $order->walk(['dst'], []);
        $second = $order->walk([], []);

        $this->assertTrue($order->heldBack('dst/sub', $first));
        $this->assertFalse($order->heldBack('dst/sub', $second), 'not the first\'s');
    }

    public function testAFileSavedAsTheWalkWasAskedIsLeftButAsksNoSecondWalk(): void
    {
        $order = new ListingOrder();
        $order->walking();
        $ask = $order->walk(['README.md'], ['README.md']);

        $this->assertTrue($order->heldBack('README.md', $ask));
        $this->assertFalse($order->heldBack('README.md.bak', $ask), 'a name that only begins the same');
        $order->walkLanded($ask);
        $this->assertFalse($order->due(0));
    }

    public function testAFileMovedOrRemovedAsTheWalkWasAskedAsksASecondWalk(): void
    {
        $order = new ListingOrder();
        $order->walking();
        $ask = $order->walk(['old.php', 'saved.php'], ['saved.php']);

        $this->assertTrue($order->heldBack('old.php', $ask), 'the server may refuse the move: asked again');
        $order->walkLanded($ask);
        $this->assertTrue($order->due(0));
    }

    public function testAWalkLostWithTheLinkIsAskedAgain(): void
    {
        $order = new ListingOrder();
        $order->walking();
        $order->walk(['dst'], []);

        $order->walkAgain();

        $this->assertTrue($order->due(1), 'asked once the link is back, whatever is queued');
    }

    public function testAListingAskedAfterAWalkIsNewerThanIt(): void
    {
        $order = new ListingOrder();
        $before = $order->listing();
        $walk = $order->walk([], []);
        $after = $order->listing();
        $order->landed('a', $before);
        $order->landed('b', $after);

        $this->assertFalse($order->newerThan('a', $walk));
        $this->assertTrue($order->newerThan('b', $walk));
        $this->assertFalse($order->newerThan('c', $walk), 'never listed');
    }

    public function testThePollsRotationGoesOnFromWhereItLeftOffAndWrapsAround(): void
    {
        $order = new ListingOrder();

        $this->assertSame(['a', 'b'], $order->poll([], ['a', 'b', 'c'], batch: 2));
        $this->assertSame(['c', 'a'], $order->poll([], ['a', 'b', 'c'], batch: 2), 'on from c, round to a');
        $this->assertSame([], $order->poll([], [], batch: 2));
        $fewer = new ListingOrder();
        $this->assertSame(['a', 'b', 'c'], $fewer->poll([], ['a', 'b', 'c'], batch: 5), 'fewer than a batch: each once');
        $this->assertSame(['a', 'b', 'c'], $fewer->poll([], ['a', 'b', 'c'], batch: 5), 'on after c: round the list');
        $named = new ListingOrder();
        $this->assertSame(['a', 'b'], $named->poll([], ['a', 'b', 'c', 'd', 'e'], batch: 2));
        $this->assertSame(['a', 'c'], $named->poll(['a'], ['a', 'b', 'c', 'd', 'e'], batch: 2), 'on after b by name: a file opened in a skips none');
        $named->poll(['a', 'b', 'c', 'd', 'e'], ['a', 'b', 'c', 'd', 'e'], batch: 2); // all open: nothing rotated
        $this->assertSame(['d', 'e'], $named->poll([], ['a', 'b', 'c', 'd', 'e'], batch: 2), 'a poll that rotated nothing keeps its place');
    }

    public function testWhatIsOpenTakesItsTurnsAndEveryOtherPollLeavesASlotToTheRest(): void
    {
        $order = new ListingOrder();
        $polls = [];
        for ($i = 0; $i < 4; ++$i) {
            $polls[] = $order->poll(['x', 'y'], ['a', 'b', 'x', 'c'], batch: 2);
        }

        $this->assertSame([['x', 'a'], ['y', 'x'], ['y', 'b'], ['x', 'y']], $polls, 'open folders in turn, every other poll a slot to the rest in turn — none skipped');
        $one = new ListingOrder();
        $this->assertSame(['x', 'a'], $one->poll(['x'], ['a', 'b', 'c'], batch: 2));
        $this->assertSame(['x', 'b'], $one->poll(['x'], ['a', 'b', 'c'], batch: 2), 'the rotation on by its own share: b is not skipped');
        $this->assertSame(['x'], new ListingOrder()->poll(['x'], [], batch: 2));
        $this->assertSame(['', 'src'], new ListingOrder()->poll(['', 'src'], ['', 'src'], batch: 2), 'all listed open: nothing else to rotate, no slot kept');
        $counted = new ListingOrder();
        $counted->poll(['x', 'y'], ['x', 'y'], batch: 2); // nothing else listed: not a turn of the rotation's
        $this->assertSame(['x', 'a'], $counted->poll(['x', 'y'], ['x', 'y', 'a'], batch: 2), 'the first with another: its slot kept — one due only every other poll is not starved');
        $contested = new ListingOrder();
        $this->assertSame(['x', 'a'], $contested->poll(['x'], ['x', 'a', 'b'], batch: 2), 'room for both: not a turn counted');
        $this->assertSame(['y', 'b'], $contested->poll(['x', 'y'], ['x', 'y', 'a', 'b'], batch: 2), 'the first poll what is open could fill: the slot kept');
        $more = new ListingOrder();
        $this->assertSame(['w', 'x', 'a'], $more->poll(['x', 'w', 'z', 'y'], ['a'], batch: 3));
        $this->assertSame(['y', 'z', 'w'], $more->poll(['x', 'w', 'z', 'y'], ['a'], batch: 3), 'on after the last of them, all slots theirs this time');
        $this->assertSame([], new ListingOrder()->poll(['x', 'y'], ['a'], batch: 0), 'a batch of none: none');
        $single = new ListingOrder();
        $this->assertSame(['a'], $single->poll(['x'], ['a'], batch: 1), 'a batch of one: the rotation\'s every other poll');
        $this->assertSame(['x'], $single->poll(['x'], ['a'], batch: 1), 'and what is open the next');
    }
}
