<?php

namespace FQL\Results;

/**
 * The memory one EXPLAIN ANALYZE phase is charged with by a {@see MemoryTracker}.
 *
 * @internal
 */
final class MemoryCell
{
    /** Growth of the peak while the phase ran, in bytes. */
    public int $bytes = 0;

    /** Whether the phase ran at all: a phase that never ran reports null, not 0. */
    public bool $measured = false;

    public function kilobytes(): ?float
    {
        return $this->measured ? round($this->bytes / 1024, 1) : null;
    }
}
