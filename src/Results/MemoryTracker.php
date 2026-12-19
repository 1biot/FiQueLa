<?php

namespace FQL\Results;

/**
 * Charges the growth of PHP's memory peak during EXPLAIN ANALYZE to the phase
 * that was running when it grew.
 *
 * The phases of a query run as a chain of generators: a phase is suspended
 * while the phases after it work on the row it gave them, and while a phase
 * pulls its next row the phases before it run. A phase therefore enters the
 * tracker when it starts its own work and leaves when it hands a row on (or
 * pulls one from the phase before it, which enters on top of it). Every growth
 * of the peak is charged to the phase on top — the one actually running — so a
 * streamed phase shows about 0 and a phase that collects rows (ORDER BY, JOIN,
 * GROUP BY, a CTE kept in memory, UNION) shows what it collected. The charges
 * of all phases add up to the growth of the peak over the whole query.
 *
 * The tracker resets PHP's peak when it is created, so memory the process
 * peaked at earlier does not count, and measures from the memory in use at
 * that moment, so memory the caller holds does not count either.
 * `memory_reset_peak_usage()` is process-wide: after EXPLAIN ANALYZE the
 * caller's own `memory_get_peak_usage()` starts from the query.
 *
 * One tracker is shared by a query and every query it runs inside it (UNION
 * branches, CTE bodies), so a growth is charged once.
 *
 * @internal
 */
final class MemoryTracker
{
    private int $lastPeak;

    /** @var list<MemoryCell> phases that are running, innermost last */
    private array $running = [];

    public function __construct()
    {
        memory_reset_peak_usage();
        $this->lastPeak = memory_get_peak_usage();
    }

    public function enter(MemoryCell $cell): void
    {
        $this->charge();
        $cell->measured = true;
        $this->running[] = $cell;
    }

    public function leave(MemoryCell $cell): void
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

    private function charge(): void
    {
        $peak = memory_get_peak_usage();
        if ($peak > $this->lastPeak) {
            $top = $this->running[count($this->running) - 1] ?? null;
            if ($top !== null) {
                $top->bytes += $peak - $this->lastPeak;
            }
            $this->lastPeak = $peak;
        }
    }
}
