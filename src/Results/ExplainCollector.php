<?php

namespace FQL\Results;

use FQL\Query\FileQuery;

/**
 * @phpstan-import-type ExplainResultArray from \FQL\Traits\Explain
 */
class ExplainCollector
{
    /** @var array<int, ExplainResultArray> */
    private array $rows = [];

    /** @var array<int, float> */
    private array $timers = [];

    /** @var array<int, float> */
    private array $accumulatedTime = [];

    /**
     * Charges time and memory to the phases. Without one, a phase's time is the
     * wall time between its start and stop (phases overlap) and memory is null.
     */
    private ?PhaseTracker $tracker = null;

    /** @var array<int, PhaseCell> what each phase was charged with, by index */
    private array $cells = [];

    /**
     * Measures with the tracker that the query and everything it runs share.
     *
     * @internal
     */
    public function setTracker(PhaseTracker $tracker): void
    {
        $this->tracker = $tracker;
    }

    /**
     * @internal
     */
    public function tracker(): ?PhaseTracker
    {
        return $this->tracker;
    }

    /**
     * The phase starts its own work: time and peak growth from now on are its.
     *
     * @internal
     */
    public function enterPhase(int $index): void
    {
        $this->tracker?->enter($this->cell($index));
    }

    /**
     * The phase hands a row on, or finished.
     *
     * @internal
     */
    public function leavePhase(int $index): void
    {
        $this->tracker?->leave($this->cell($index));
    }

    /**
     * Gives the phase what was measured before its row was added (a phase whose
     * row comes after the work it measures, such as a UNION or INTO).
     *
     * @internal
     */
    public function attachCell(int $index, PhaseCell $cell): void
    {
        $this->cells[$index] = $cell;
    }

    /**
     * @internal
     */
    public function cell(int $index): PhaseCell
    {
        return $this->cells[$index] ??= new PhaseCell();
    }

    public function addPhase(string $phase, string $note, bool $hasInput): int
    {
        $this->rows[] = [
            'phase' => $phase,
            'rows_in' => $hasInput ? 0 : null,
            'rows_out' => 0,
            'filtered' => null,
            'time_ms' => 0.0,
            'duration_pct' => null,
            'mem_peak_kb' => null,
            'note' => $note,
        ];

        return array_key_last($this->rows);
    }

    public function incrementIn(int $index): void
    {
        $this->rows[$index]['rows_in']++;
    }

    public function incrementOut(int $index): void
    {
        $this->rows[$index]['rows_out']++;
    }

    public function setIncrementIn(int $index, int $value): void
    {
        $this->rows[$index]['rows_in'] = $value;
    }

    public function setIncrementOut(int $index, int $value): void
    {
        $this->rows[$index]['rows_out'] = $value;
    }

    public function startTimer(int $index): void
    {
        if ($this->tracker !== null) {
            return;
        }
        $this->timers[$index] = MonotonicClock::seconds();
    }

    public function stopTimer(int $index): void
    {
        if (isset($this->timers[$index])) {
            $elapsed = (MonotonicClock::seconds() - $this->timers[$index]) * 1000;
            $this->rows[$index]['time_ms'] = (float) $this->rows[$index]['time_ms'] + $elapsed;
            unset($this->timers[$index]);
        }
    }

    public function addTime(int $index, float $ms): void
    {
        if ($this->tracker !== null) {
            return;
        }
        $this->rows[$index]['time_ms'] = (float) $this->rows[$index]['time_ms'] + $ms;
    }

    /**
     * @deprecated Memory is charged by the {@see PhaseTracker} while a phase runs
     *             ({@see enterPhase()}); this does nothing.
     */
    public function recordMemPeak(int $index): void
    {
    }

    public function startAccumulator(int $index): void
    {
        if ($this->tracker !== null) {
            $this->enterPhase($index);
            return;
        }
        $this->accumulatedTime[$index] = MonotonicClock::seconds();
    }

    public function stopAccumulator(int $index): void
    {
        if ($this->tracker !== null) {
            $this->leavePhase($index);
            return;
        }
        if (isset($this->accumulatedTime[$index])) {
            $elapsed = (MonotonicClock::seconds() - $this->accumulatedTime[$index]) * 1000;
            $this->rows[$index]['time_ms'] = (float) $this->rows[$index]['time_ms'] + $elapsed;
            unset($this->accumulatedTime[$index]);
        }
    }

    /**
     * @return array<int, ExplainResultArray>
     */
    public function finalize(): array
    {
        if ($this->tracker !== null) {
            // A phase's own time and how much it raised the memory peak; a phase
            // that never ran keeps 0 ms and has no memory (null).
            foreach ($this->rows as $index => $row) {
                $cell = $this->cells[$index] ?? null;
                $this->rows[$index]['time_ms'] = $cell?->milliseconds() ?? 0.0;
                $this->rows[$index]['mem_peak_kb'] = $cell?->kilobytes();
            }
        }

        $totalTime = 0.0;
        foreach ($this->rows as $row) {
            if ($row['time_ms'] !== null) {
                $totalTime += (float) $row['time_ms'];
            }
        }

        foreach ($this->rows as $index => $row) {
            if ($row['rows_in'] !== null && $row['rows_out'] !== null) {
                $this->rows[$index]['filtered'] = $row['rows_in'] - $row['rows_out'];
            }

            if ($row['time_ms'] !== null) {
                $duration = $totalTime > 0.0
                    ? ((float) $row['time_ms'] / $totalTime) * 100
                    : 0.0;
                $this->rows[$index]['duration_pct'] = round($duration, 3);
            }

            if ($row['time_ms'] !== null) {
                $this->rows[$index]['time_ms'] = round((float) $row['time_ms'], 3);
            }
        }

        return $this->rows;
    }

    /**
     * Recomputes `duration_pct` over rows put together from several collectors
     * (a query and the CTE bodies it read), so the shares add up to 100.
     *
     * @param array<int, ExplainResultArray> $rows
     * @return array<int, ExplainResultArray>
     */
    public static function withDurations(array $rows): array
    {
        $total = 0.0;
        foreach ($rows as $row) {
            $total += (float) ($row['time_ms'] ?? 0.0);
        }
        foreach ($rows as $i => $row) {
            if ($row['time_ms'] !== null) {
                $rows[$i]['duration_pct'] = $total > 0.0 ? round(($row['time_ms'] / $total) * 100, 3) : 0.0;
            }
        }
        return $rows;
    }

    /**
     * @param string[] $joinNotes
     * @param array<int, array{type: string, query: mixed}> $unions
     * @return array<int, ExplainResultArray>
     */
    public function buildPlan(
        string $streamNote,
        bool $hasJoin,
        array $joinNotes,
        bool $hasWhere,
        string $whereNote,
        bool $isGroupable,
        string $groupNote,
        bool $hasHaving,
        string $havingNote,
        bool $isSortable,
        string $sortNote,
        bool $isLimitable,
        string $limitNote,
        array $unions,
        ?FileQuery $into = null
    ): array {
        $rows = [];
        $rows[] = $this->createPlanRow('stream', $streamNote);

        if ($hasJoin) {
            foreach ($joinNotes as $joinNote) {
                $rows[] = $this->createPlanRow('join', $joinNote);
            }
        }

        if ($hasWhere) {
            $rows[] = $this->createPlanRow('where', $whereNote);
        }

        if ($isGroupable) {
            $rows[] = $this->createPlanRow('group', $groupNote);
        }

        if ($hasHaving) {
            $rows[] = $this->createPlanRow('having', $havingNote);
        }

        if ($isSortable) {
            $rows[] = $this->createPlanRow('sort', $sortNote);
        }

        if ($isLimitable) {
            $rows[] = $this->createPlanRow('limit', $limitNote);
        }

        $unionCount = count($unions);
        foreach ($unions as $index => $union) {
            $prefix = $unionCount === 1 ? 'union' : 'union_' . ($index + 1);
            $rows[] = $this->createPlanRow($prefix, $union['type']);
        }

        if ($into !== null) {
            $rows[] = $this->createPlanRow('into', sprintf('write to %s', (string) $into));
        }

        return $rows;
    }

    /**
     * @return ExplainResultArray
     */
    private function createPlanRow(string $phase, string $note): array
    {
        return [
            'phase' => $phase,
            'rows_in' => null,
            'rows_out' => null,
            'filtered' => null,
            'time_ms' => null,
            'duration_pct' => null,
            'mem_peak_kb' => null,
            'note' => $note,
        ];
    }
}
