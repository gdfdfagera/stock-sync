<?php

declare(strict_types=1);

namespace StockSync\Shared;

interface TransactionRunner
{
    /**
     * Runs $fn in one transaction: commit on return, rollback and rethrow on exception.
     *
     * @template T
     * @param callable(): T $fn
     * @return T
     */
    public function run(callable $fn): mixed;
}
