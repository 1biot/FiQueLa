<?php

namespace FQL\Results;

/**
 * Seconds from a monotonic clock, for EXPLAIN ANALYZE durations.
 *
 * `hrtime()` does not move when the system clock is adjusted (NTP, a manual
 * change), so an elapsed time measured with it cannot be stretched, shrunk or
 * turned negative the way one measured with `microtime()` can. Only where the
 * platform has no monotonic timer (`hrtime()` returns false) is `microtime()`
 * used instead; that is decided once per process, so two readings of one run
 * always come from the same clock and can be subtracted.
 *
 * @internal
 */
final class MonotonicClock
{
    private static ?bool $monotonic = null;

    public static function seconds(): float
    {
        self::$monotonic ??= hrtime(true) !== false;
        if (self::$monotonic) {
            return (int) hrtime(true) / 1_000_000_000;
        }
        return microtime(true);
    }

    /** Whether {@see seconds()} reads the monotonic timer (false only where hrtime() is not available). */
    public static function isMonotonic(): bool
    {
        self::$monotonic ??= hrtime(true) !== false;
        return self::$monotonic;
    }
}
