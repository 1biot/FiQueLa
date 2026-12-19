<?php

namespace FQL\Results;

/**
 * Charges the time of EXPLAIN ANALYZE, and the growth of PHP's memory peak, to
 * the phase that was running when they passed.
 *
 * The phases of a query run as a chain of generators: a phase is suspended
 * while the phases after it work on the row it gave them, and while a phase
 * pulls its next row the phases before it run. A phase therefore enters the
 * tracker when it starts its own work and leaves when it hands a row on; a
 * phase it pulls from enters on top of it. Time and memory are charged to the
 * phase on top — the one actually running — so a phase's time is its own work
 * only, and phases never overlap: their times add up to the time spent inside
 * phases. What passes while no phase runs (the caller's own loop) is kept as
 * unattributed, so phase charges plus the unattributed part always add up to
 * the totals since the tracker was created.
 *
 * Memory is the growth of the peak — how much a phase raised the query's
 * high-water mark — not the most the phase held on its own: a phase that reuses
 * memory an earlier phase freed does not raise the peak again.
 *
 * The tracker resets PHP's peak when it is created, so memory the process
 * peaked at earlier does not count, and measures from the memory in use at
 * that moment, so memory the caller holds does not count either.
 * `memory_reset_peak_usage()` is process-wide: after EXPLAIN ANALYZE the
 * caller's own `memory_get_peak_usage()` starts from the query. If something
 * else resets the peak while the tracker runs, it goes on from that point.
 *
 * One tracker is shared by a query and every query it runs inside it (UNION
 * branches, JOINed tables, CTE bodies), so time and memory are charged once.
 *
 * @internal
 */
final class PhaseTracker
{
    private int $lastPeak;
    private float $lastTime;

    private int $totalBytes = 0;
    private float $totalSeconds = 0.0;
    private int $unattributedBytes = 0;
    private float $unattributedSeconds = 0.0;

    /** @var list<PhaseCell> phases that are running, innermost last */
    private array $running = [];

    /** @var \Closure(): float */
    private \Closure $clock;

    /**
     * @param (\Closure(): float)|null $clock seconds; {@see MonotonicClock} unless a test needs another
     */
    public function __construct(?\Closure $clock = null)
    {
        $this->clock = $clock ?? static fn (): float => MonotonicClock::seconds();
        memory_reset_peak_usage();
        $this->lastPeak = memory_get_peak_usage();
        $this->lastTime = ($this->clock)();
    }

    public function enter(PhaseCell $cell): void
    {
        $this->charge();
        $cell->measured = true;
        $this->running[] = $cell;
    }

    public function leave(PhaseCell $cell): void
    {
        $this->charge();
        // Generators may be closed out of order (a LIMIT stops reading early), so
        // the cell is taken out where it is, not only from the top.
        for ($i = count($this->running) - 1; $i >= 0; $i--) {
            if ($this->running[$i] === $cell) {
                array_splice($this->running, $i, 1);
                return;
            }
        }
    }

    /** Peak growth since the tracker was created, in bytes, charged or not. */
    public function totalBytes(): int
    {
        $this->charge();
        return $this->totalBytes;
    }

    /** Seconds since the tracker was created, charged or not. */
    public function totalSeconds(): float
    {
        $this->charge();
        return $this->totalSeconds;
    }

    /** Peak growth while no phase was running, in bytes. */
    public function unattributedBytes(): int
    {
        $this->charge();
        return $this->unattributedBytes;
    }

    /** Seconds while no phase was running. */
    public function unattributedSeconds(): float
    {
        $this->charge();
        return $this->unattributedSeconds;
    }

    private function charge(): void
    {
        $top = $this->running[count($this->running) - 1] ?? null;

        $now = ($this->clock)();
        $elapsed = max(0.0, $now - $this->lastTime);
        $this->lastTime = $now;
        $this->totalSeconds += $elapsed;

        $peak = memory_get_peak_usage();
        $grown = 0;
        if ($peak > $this->lastPeak) {
            $grown = $peak - $this->lastPeak;
            $this->lastPeak = $peak;
        } elseif ($peak < $this->lastPeak) {
            // Someone else reset the peak (another EXPLAIN ANALYZE); go on from there.
            $this->lastPeak = $peak;
        }
        $this->totalBytes += $grown;

        if ($top === null) {
            $this->unattributedSeconds += $elapsed;
            $this->unattributedBytes += $grown;
            return;
        }
        $top->seconds += $elapsed;
        $top->bytes += $grown;
    }
}
