<?php

namespace Results;

use FQL\Results\MonotonicClock;
use PHPUnit\Framework\TestCase;

class MonotonicClockTest extends TestCase
{
    public function testItReadsTheMonotonicTimerInSeconds(): void
    {
        $this->assertTrue(MonotonicClock::isMonotonic(), 'hrtime() is available on every supported platform');

        $nanoseconds = hrtime(true);
        $this->assertIsInt($nanoseconds);
        // Same timer, same unit: seconds, read right after the nanoseconds.
        $this->assertEqualsWithDelta($nanoseconds / 1_000_000_000, MonotonicClock::seconds(), 1.0);
    }

    public function testItNeverGoesBack(): void
    {
        $last = MonotonicClock::seconds();
        for ($i = 0; $i < 1000; $i++) {
            $now = MonotonicClock::seconds();
            $this->assertGreaterThanOrEqual($last, $now);
            $last = $now;
        }
    }
}
