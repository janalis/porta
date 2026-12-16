<?php

declare(strict_types=1);

namespace Porta\Tests\Unit\Filesystem;

use PHPUnit\Framework\TestCase;
use Porta\Filesystem\ChangeQueue;

/** One change at a time, in order, each waiting for the server's answer to the last. */
final class ChangeQueueTest extends TestCase
{
    public function testTheChangesUnderAFolderAreItsOwnAndNoSiblings(): void
    {
        $queue = new ChangeQueue();
        $queue->add(['docs/a.md', 'docs2/b.md'], static function (\Closure $next): void {});
        $queue->add(['0', 'docs'], static function (\Closure $next): void {});

        $this->assertSame(['docs/a.md', 'docs'], $queue->touchedUnder('docs'), 'docs2 is not under docs');
        $this->assertSame(['0'], $queue->touchedUnder('0'), 'a name PHP keys as an int');
        $this->assertSame([], $queue->touchedUnder('doc'));
    }

    public function testChangesRunOneAtATimeInOrder(): void
    {
        $queue = new ChangeQueue();
        $ran = [];
        /** @var list<\Closure(): void> $nexts */
        $nexts = [];
        foreach (['a', 'b', 'a'] as $i => $path) {
            $queue->add([$path], static function (\Closure $next) use (&$ran, &$nexts, $i): void {
                $ran[] = $i;
                $nexts[] = $next;
            });
        }

        $this->assertSame([0], $ran, 'the second waits for the first to be answered');
        $this->assertSame(3, $queue->pending());
        $this->assertTrue($queue->touches('a'));
        $this->assertTrue($queue->touches('b'));
        $this->assertFalse($queue->touches('c'));

        $nexts[0]();
        $nexts[0](); // answered twice: ignored
        $this->assertSame([0, 1], $ran);
        $this->assertSame(2, $queue->pending());
        $this->assertTrue($queue->touches('a'), 'the third still touches it');

        $nexts[1]();
        $this->assertFalse($queue->touches('b'));
        $nexts[2]();

        $this->assertSame([0, 1, 2], $ran);
        $this->assertSame(0, $queue->pending());
        $this->assertFalse($queue->touches('a'));
    }

    public function testAChangeTouchesEachOfItsPaths(): void
    {
        $queue = new ChangeQueue();
        $nexts = [];
        $queue->add(['from', 'to'], static function (\Closure $next) use (&$nexts): void {
            $nexts[] = $next;
        });

        $this->assertSame([true, true], [$queue->touches('from'), $queue->touches('to')]);
        $nexts[0]();
        $this->assertSame([false, false], [$queue->touches('from'), $queue->touches('to')]);
    }

    public function testAChangeAnsweredAtOnceLetsTheNextRun(): void
    {
        $queue = new ChangeQueue();
        $ran = 0;

        $queue->add(['a'], static function (\Closure $next) use (&$ran): void {
            ++$ran;
            $next();
        });
        $queue->add(['a'], static function (\Closure $next) use (&$ran): void {
            ++$ran;
            $next();
        });

        $this->assertSame(2, $ran);
        $this->assertSame(0, $queue->pending());
    }

    /** Held, a change waits — and every change behind it — till resumed: then it runs again, and goes on as any. */
    public function testAChangeHeldRunsAgainWhenResumedAndTheRestWaitForIt(): void
    {
        $queue = new ChangeQueue();
        $ran = [];
        $ready = false;
        $queue->add(['a'], static function (\Closure $next) use ($queue, &$ran, &$ready): void {
            $ran[] = 'a';
            $ready ? $next() : $queue->hold();
        });
        $queue->add(['b'], static function (\Closure $next) use (&$ran): void {
            $ran[] = 'b';
            $next();
        });

        $this->assertSame(['a'], $ran);
        $this->assertSame(2, $queue->pending(), 'held, not let go');
        $this->assertTrue($queue->touches('a'));

        $queue->resume(); // still nothing to send it by: held again
        $this->assertSame(['a', 'a'], $ran);
        $ready = true;
        $queue->resume();

        $this->assertSame(['a', 'a', 'a', 'b'], $ran);
        $this->assertSame(0, $queue->pending());
        $queue->resume();
        $this->assertSame(['a', 'a', 'a', 'b'], $ran, 'nothing held: nothing run again');
    }

    /** A change that is not held — waiting on the server's answer — is not run twice by a resume. */
    public function testAResumeRunsOnlyAChangeThatWasHeld(): void
    {
        $queue = new ChangeQueue();
        $ran = 0;
        $queue->hold(); // nothing running: holds nothing
        $queue->add(['a'], static function (\Closure $next) use (&$ran): void {
            ++$ran;
        });

        $queue->resume();

        $this->assertSame(1, $ran);
        $this->assertSame(1, $queue->pending());
    }

    /** Resumed, a change on its way to the server waits for its answer: a second resume does not send it twice. */
    public function testAChangeResumedIsNotRunAgainByTheNextResume(): void
    {
        $queue = new ChangeQueue();
        $ran = 0;
        $queue->add(['a'], static function (\Closure $next) use ($queue, &$ran): void {
            0 === $ran++ ? $queue->hold() : null; // the second time it is sent, and waits for its answer
        });

        $queue->resume();
        $queue->resume();

        $this->assertSame(2, $ran);
    }

    /** Waited for, what is queued runs only once resumed, in order; nothing behind it, a resume leaves none. */
    public function testWhatIsQueuedBehindAWaitRunsOnceResumed(): void
    {
        $queue = new ChangeQueue();
        $ran = [];
        $queue->wait();
        $queue->add(['a'], static function (\Closure $next) use (&$ran): void {
            $ran[] = 'a';
            $next();
        });

        $this->assertSame([], $ran);
        $this->assertSame(1, $queue->pending(), 'the wait no change of anyone\'s');
        $queue->resume();
        $this->assertSame(['a'], $ran);
        $this->assertSame(0, $queue->pending());

        $queue->wait();
        $queue->resume();
        $this->assertSame(0, $queue->pending());
    }
}
