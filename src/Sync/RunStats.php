<?php

declare(strict_types=1);

namespace StockSync\Sync;

final class RunStats
{
    public int $done = 0;
    public int $retry = 0;
    public int $failed = 0;
    /** pushed, but stock changed meanwhile, so it goes out again */
    public int $requeued = 0;

    public function total(): int
    {
        return $this->done + $this->retry + $this->failed + $this->requeued;
    }

    public function __toString(): string
    {
        return sprintf(
            '%d ok, %d retry, %d failed, %d changed during push',
            $this->done,
            $this->retry,
            $this->failed,
            $this->requeued,
        );
    }
}
