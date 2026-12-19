<?php

namespace FQL\Results;

/**
 * What one EXPLAIN ANALYZE phase is charged with by a {@see PhaseTracker}.
 *
 * @internal
 */
final class PhaseCell
{
    /** Time the phase was the one running, in seconds. */
    public float $seconds = 0.0;

    /** Growth of the memory peak while the phase was the one running, in bytes. */
    public int $bytes = 0;

    /** Whether the phase ran at all: a phase that never ran reports null, not 0. */
    public bool $measured = false;

    public function milliseconds(): ?float
    {
        return $this->measured ? round($this->seconds * 1000, 3) : null;
    }

    public function kilobytes(): ?float
    {
        return $this->measured ? round($this->bytes / 1024, 1) : null;
    }
}
