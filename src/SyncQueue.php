<?php
declare(strict_types=1);

namespace StockSync;

/**
 * One pending row per (sku, channel). If the stock changes again before the
 * worker gets to it, we just overwrite qty, so the channel only ever gets
 * the latest number and we don't spam the API with every single sale.
 */
final class SyncQueue
{
    public function __construct(private \PDO $db) {}

    public function enqueue(string $sku, string $channel, string $externalId, int $qty, int $now): void
    {
        $st = $this->db->prepare(
            "SELECT id FROM sync_queue WHERE sku = ? AND channel = ? AND status = 'pending' LIMIT 1"
        );
        $st->execute([$sku, $channel]);
        $id = $st->fetchColumn();

        if ($id !== false) {
            $this->db->prepare('UPDATE sync_queue SET qty = ?, external_id = ?, updated_at = ? WHERE id = ?')
                ->execute([$qty, $externalId, $now, $id]);
            return;
        }

        $this->db->prepare(
            "INSERT INTO sync_queue (sku, channel, external_id, qty, status, attempts, next_attempt_at, created_at, updated_at)
             VALUES (?, ?, ?, ?, 'pending', 0, ?, ?, ?)"
        )->execute([$sku, $channel, $externalId, $qty, $now, $now, $now]);
    }

    /** @return array<int, array<string, mixed>> */
    public function due(int $now, int $limit = 100): array
    {
        $st = $this->db->prepare(
            "SELECT * FROM sync_queue WHERE status = 'pending' AND next_attempt_at <= ? ORDER BY id LIMIT " . (int) $limit
        );
        $st->execute([$now]);
        return $st->fetchAll(\PDO::FETCH_ASSOC);
    }

    /**
     * Returns false if qty was changed while we were pushing. In that case
     * the row stays pending and the new number goes out on the next run.
     */
    public function markDone(int $id, int $pushedQty, int $now): bool
    {
        $st = $this->db->prepare(
            "UPDATE sync_queue SET status = 'done', last_error = NULL, updated_at = ? WHERE id = ? AND qty = ?"
        );
        $st->execute([$now, $id, $pushedQty]);
        return $st->rowCount() === 1;
    }

    public function retryLater(int $id, string $error, int $delay, int $now): void
    {
        $this->db->prepare(
            'UPDATE sync_queue SET attempts = attempts + 1, last_error = ?, next_attempt_at = ?, updated_at = ? WHERE id = ?'
        )->execute([$error, $now + $delay, $now, $id]);
    }

    public function fail(int $id, string $error, int $now): void
    {
        $this->db->prepare(
            "UPDATE sync_queue SET status = 'failed', attempts = attempts + 1, last_error = ?, updated_at = ? WHERE id = ?"
        )->execute([$error, $now, $id]);
    }
}
