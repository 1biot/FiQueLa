<?php

namespace Results;

use FQL\Results\PhaseCell;
use FQL\Results\PhaseTracker;
use PHPUnit\Framework\TestCase;

class PhaseTrackerTest extends TestCase
{
    private float $now = 1000.0;

    public function testACellThatNeverRanIsNull(): void
    {
        $cell = new PhaseCell();
        $this->assertNull($cell->milliseconds());
        $this->assertNull($cell->kilobytes());
    }

    public function testTimeIsChargedToThePhaseOnTopOnly(): void
    {
        $tracker = $this->tracker();
        $outer = new PhaseCell();
        $inner = new PhaseCell();

        $tracker->enter($outer);
        $this->tick(0.010);          // outer's own work
        $tracker->enter($inner);     // outer pulls a row: inner runs on top
        $this->tick(0.030);
        $tracker->leave($inner);
        $this->tick(0.005);
        $tracker->leave($outer);

        // Exclusive: the 30 ms of inner are not in outer.
        $this->assertSame(15.0, $outer->milliseconds());
        $this->assertSame(30.0, $inner->milliseconds());
    }

    public function testPhasesAndTheUnattributedPartAddUpToTheTotal(): void
    {
        $tracker = $this->tracker();
        $a = new PhaseCell();
        $b = new PhaseCell();

        $this->tick(0.002);          // before any phase: the caller's loop
        $tracker->enter($a);
        $this->tick(0.020);
        $held = str_repeat('x', 1024 * 1024);
        $tracker->leave($a);
        $this->tick(0.003);          // between phases
        $between = str_repeat('y', 512 * 1024);
        $tracker->enter($b);
        $this->tick(0.040);
        $tracker->leave($b);

        $this->assertSame(1024 * 1024, strlen($held));
        $this->assertSame(512 * 1024, strlen($between));

        $this->assertEqualsWithDelta(0.065, $tracker->totalSeconds(), 1e-9);
        $this->assertEqualsWithDelta(0.005, $tracker->unattributedSeconds(), 1e-9);
        $this->assertEqualsWithDelta(
            $tracker->totalSeconds(),
            $a->seconds + $b->seconds + $tracker->unattributedSeconds(),
            1e-9
        );

        $this->assertSame($tracker->totalBytes(), $a->bytes + $b->bytes + $tracker->unattributedBytes());
        $this->assertGreaterThanOrEqual(1024 * 1024, $a->bytes);
        // The 512 KB string was made while no phase ran.
        $this->assertGreaterThanOrEqual(512 * 1024, $tracker->unattributedBytes());
    }

    public function testGrowthOfThePeakIsChargedToThePhaseOnTop(): void
    {
        $tracker = $this->tracker();
        $outer = new PhaseCell();
        $inner = new PhaseCell();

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
        $tracker = $this->tracker();
        $first = new PhaseCell();
        $second = new PhaseCell();

        $tracker->enter($first);
        $big = str_repeat('x', 1024 * 1024);
        unset($big);
        $tracker->leave($first);

        $tracker->enter($second);
        $again = str_repeat('y', 512 * 1024);
        $tracker->leave($second);

        // The peak is a high-water mark: the second phase stayed under it.
        $this->assertSame(512 * 1024, strlen($again));
        $this->assertGreaterThanOrEqual(1024.0, $first->kilobytes());
        $this->assertLessThan(64.0, $second->kilobytes());
        $this->assertTrue($second->measured);
    }

    public function testACellLeftOutOfOrderIsTakenOffTheStack(): void
    {
        $tracker = $this->tracker();
        $a = new PhaseCell();
        $b = new PhaseCell();

        $tracker->enter($a);
        $tracker->enter($b);
        $tracker->leave($a); // a LIMIT closed an earlier generator first
        $this->tick(0.050);
        $tracker->leave($b);

        $this->assertSame(50.0, $b->milliseconds());
        $this->assertSame(0.0, $a->milliseconds());
    }

    public function testAPeakResetBySomeoneElseDoesNotBreakTheCount(): void
    {
        $tracker = $this->tracker();
        $cell = new PhaseCell();
        $big = str_repeat('x', 1024 * 1024);
        $tracker->enter($cell);
        unset($big);
        memory_reset_peak_usage(); // another EXPLAIN ANALYZE inside
        $held = str_repeat('y', 256 * 1024);
        $tracker->leave($cell);

        $this->assertSame(256 * 1024, strlen($held));
        $this->assertGreaterThanOrEqual(0, $cell->bytes);
        $this->assertSame($tracker->totalBytes(), $cell->bytes + $tracker->unattributedBytes());
    }

    private function tracker(): PhaseTracker
    {
        return new PhaseTracker(fn (): float => $this->now);
    }

    private function tick(float $seconds): void
    {
        $this->now += $seconds;
    }
}
