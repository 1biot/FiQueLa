<?php

namespace Results;

use FQL\Results\MemoryCell;
use FQL\Results\MemoryTracker;
use PHPUnit\Framework\TestCase;

class MemoryTrackerTest extends TestCase
{
    public function testACellThatNeverRanIsNull(): void
    {
        $this->assertNull((new MemoryCell())->kilobytes());
    }

    public function testGrowthOfThePeakIsChargedToThePhaseOnTop(): void
    {
        $tracker = new MemoryTracker();
        $outer = new MemoryCell();
        $inner = new MemoryCell();

        $tracker->enter($outer);
        $tracker->enter($inner);
        $held = str_repeat('x', 1024 * 1024);
        $tracker->leave($inner);
        $tracker->leave($outer);

        $this->assertSame(1024 * 1024, strlen($held));
        $this->assertGreaterThanOrEqual(1024.0, $inner->kilobytes());
        $this->assertLessThan(64.0, $outer->kilobytes());
    }

    public function testMemoryUsedUnderAnEarlierPeakIsNotChargedAgain(): void
    {
        $tracker = new MemoryTracker();
        $first = new MemoryCell();
        $second = new MemoryCell();

        $tracker->enter($first);
        $big = str_repeat('x', 1024 * 1024);
        unset($big);
        $tracker->leave($first);

        $tracker->enter($second);
        $again = str_repeat('y', 512 * 1024);
        $tracker->leave($second);

        $this->assertSame(512 * 1024, strlen($again));
        $this->assertGreaterThanOrEqual(1024.0, $first->kilobytes());
        $this->assertLessThan(64.0, $second->kilobytes());
        $this->assertTrue($second->measured);
    }

    public function testACellLeftOutOfOrderIsTakenOffTheStack(): void
    {
        $tracker = new MemoryTracker();
        $a = new MemoryCell();
        $b = new MemoryCell();

        $tracker->enter($a);
        $tracker->enter($b);
        $tracker->leave($a); // a LIMIT closed an earlier generator first
        $held = str_repeat('x', 1024 * 1024);
        $tracker->leave($b);

        $this->assertSame(1024 * 1024, strlen($held));
        $this->assertGreaterThanOrEqual(1024.0, $b->kilobytes());
        $this->assertLessThan(64.0, $a->kilobytes());
    }

    public function testNothingIsChargedWhenNoPhaseRuns(): void
    {
        $tracker = new MemoryTracker();
        $held = str_repeat('x', 1024 * 1024);
        $cell = new MemoryCell();
        $tracker->enter($cell);
        $tracker->leave($cell);

        $this->assertSame(1024 * 1024, strlen($held));
        // The 1 MB string came before the phase; only the tracker's own bookkeeping may show.
        $this->assertLessThan(64.0, $cell->kilobytes());
    }
}
