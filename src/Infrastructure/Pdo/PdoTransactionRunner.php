<?php

declare(strict_types=1);

namespace StockSync\Infrastructure\Pdo;

use StockSync\Shared\TransactionRunner;

final class PdoTransactionRunner implements TransactionRunner
{
    public function __construct(private readonly \PDO $db)
    {
    }

    public function run(callable $fn): mixed
    {
        // already inside a transaction (caller owns it): just join it
        if ($this->db->inTransaction()) {
            return $fn();
        }

        $this->db->beginTransaction();
        try {
            $result = $fn();
            $this->db->commit();

            return $result;
        } catch (\Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
    }
}
