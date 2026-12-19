<?php

namespace FQL\Traits;

use FQL\Exception;
use FQL\Interface;

/**
 * One row of EXPLAIN / EXPLAIN ANALYZE. A plain EXPLAIN is a plan: rows, times and
 * memory are null. With ANALYZE (see {@see \FQL\Results\PhaseTracker}):
 *
 *  - `time_ms` is the phase's own work, charged only while it is the one running,
 *    so phases never overlap; `duration_pct` is its share of all listed phases;
 *  - `mem_peak_kb` is how much the phase raised the query's memory high-water mark,
 *    in KiB (0.1), never negative, null for a phase that never ran — a contribution
 *    to the peak, not the most the phase held. It is measured from the memory in
 *    use when the query started, after a process-wide `memory_reset_peak_usage()`,
 *    so neither an earlier peak nor memory the caller holds counts.
 *
 * @phpstan-type ExplainResultArray array{
 *      phase: string,
 *      rows_in: int|null,
 *      rows_out: int|null,
 *      filtered: int|null,
 *      time_ms: float|null,
 *      duration_pct: float|null,
 *      mem_peak_kb: float|null,
 *      note: string
 *  }
 */
trait Explain
{
    private bool $explain = false;
    private bool $explainAnalyze = false;
    private bool $explainBlocked = false;

    public function blockExplain(): void
    {
        $this->explainBlocked = true;
    }

    public function isExplainEmpty(): bool
    {
        return !$this->explain;
    }

    public function explain(): Interface\Query
    {
        if ($this->explainBlocked) {
            throw new Exception\QueryLogicException('EXPLAIN is not allowed in DESCRIBE mode');
        }

        $this->explain = true;
        $this->explainAnalyze = false;
        return $this;
    }

    public function explainAnalyze(): Interface\Query
    {
        if ($this->explainBlocked) {
            throw new Exception\QueryLogicException('EXPLAIN is not allowed in DESCRIBE mode');
        }

        $this->explain = true;
        $this->explainAnalyze = true;
        return $this;
    }

    private function explainToString(): string
    {
        if (!$this->explain) {
            return '';
        }
        return 'EXPLAIN' . ($this->explainAnalyze ? (PHP_EOL . ' ANALYZE') : '') . PHP_EOL;
    }
}
