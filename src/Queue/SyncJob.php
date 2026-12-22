<?php

declare(strict_types=1);

namespace StockSync\Queue;

final readonly class SyncJob
{
    public function __construct(
        public int $id,
        public string $sku,
        public string $channel,
        public string $externalId,
        public int $qty,
        public int $attempts,
    ) {
    }

    /** @param array<string, mixed> $row */
    public static function fromRow(array $row): self
    {
        return new self(
            (int) $row['id'],
            (string) $row['sku'],
            (string) $row['channel'],
            (string) $row['external_id'],
            (int) $row['qty'],
            (int) $row['attempts'],
        );
    }

    public function label(): string
    {
        return "{$this->channel} {$this->sku} -> {$this->qty}";
    }
}
