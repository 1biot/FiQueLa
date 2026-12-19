<?php

namespace FQL\Traits;

use FQL\Exception;
use FQL\Interface;

/**
 * One row of EXPLAIN / EXPLAIN ANALYZE. With ANALYZE, `mem_peak_kb` is how much the
 * phase raised the query's memory peak, in KiB (0.1), never negative; it is measured
 * from the memory in use when the query started, so neither an earlier peak of the
 * process nor memory the caller holds counts, and it is null for a phase that never
 * ran and in a plain EXPLAIN. The values add up to the query's peak above its start.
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
