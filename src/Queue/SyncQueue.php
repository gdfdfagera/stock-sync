<?php

declare(strict_types=1);

namespace StockSync\Queue;

/**
 * One pending row per (sku, channel). If the stock changes again before the
 * worker gets to it, we overwrite qty, so the channel only gets the latest
 * number and we don't call the API for every single sale.
 */
final class SyncQueue
{
    public function __construct(private readonly \PDO $db)
    {
    }

    public function enqueue(string $sku, string $channel, string $externalId, int $qty, int $now): void
    {
        $st = $this->db->prepare('SELECT id FROM sync_queue WHERE sku = ? AND channel = ? AND status = ? LIMIT 1');
        $st->execute([$sku, $channel, JobStatus::Pending->value]);
        $id = $st->fetchColumn();

        if ($id !== false) {
            $this->db->prepare('UPDATE sync_queue SET qty = ?, external_id = ?, updated_at = ? WHERE id = ?')
                ->execute([$qty, $externalId, $now, $id]);

            return;
        }

        $this->db->prepare(
            'INSERT INTO sync_queue
                (sku, channel, external_id, qty, status, attempts, next_attempt_at, created_at, updated_at)
             VALUES (?, ?, ?, ?, ?, 0, ?, ?, ?)'
        )->execute([$sku, $channel, $externalId, $qty, JobStatus::Pending->value, $now, $now, $now]);
    }

    /**
     * Rows for channels that are switched off are left alone and wait.
     *
     * @param list<string> $channels
     * @return list<SyncJob>
     */
    public function due(int $now, array $channels, int $limit = 100): array
    {
        if ($channels === []) {
            return [];
        }

        $in = implode(',', array_fill(0, count($channels), '?'));
        $st = $this->db->prepare(
            "SELECT id, sku, channel, external_id, qty, attempts FROM sync_queue
             WHERE status = ? AND next_attempt_at <= ? AND channel IN ($in)
             ORDER BY id LIMIT " . max(1, $limit)
        );
        $st->execute([JobStatus::Pending->value, $now, ...$channels]);

        return array_values(array_map(SyncJob::fromRow(...), $st->fetchAll(\PDO::FETCH_ASSOC)));
    }

    /**
     * Returns false if qty was changed while we were pushing. The row then
     * stays pending and the new number goes out on the next run.
     */
    public function markDone(SyncJob $job, int $now): bool
    {
        $st = $this->db->prepare(
            'UPDATE sync_queue SET status = ?, last_error = NULL, updated_at = ? WHERE id = ? AND qty = ?'
        );
        $st->execute([JobStatus::Done->value, $now, $job->id, $job->qty]);

        return $st->rowCount() === 1;
    }

    public function retryLater(SyncJob $job, string $error, int $delay, int $now): void
    {
        $this->db->prepare(
            'UPDATE sync_queue
             SET attempts = attempts + 1, last_error = ?, next_attempt_at = ?, updated_at = ?
             WHERE id = ?'
        )->execute([self::cut($error), $now + $delay, $now, $job->id]);
    }

    /** Try later without counting an attempt: the problem is the channel, not this row. */
    public function postpone(SyncJob $job, string $error, int $delay, int $now): void
    {
        $this->db->prepare(
            'UPDATE sync_queue SET last_error = ?, next_attempt_at = ?, updated_at = ? WHERE id = ?'
        )->execute([self::cut($error), $now + $delay, $now, $job->id]);
    }

    public function fail(SyncJob $job, string $error, int $now): void
    {
        $this->db->prepare(
            'UPDATE sync_queue SET status = ?, attempts = attempts + 1, last_error = ?, updated_at = ? WHERE id = ?'
        )->execute([JobStatus::Failed->value, self::cut($error), $now, $job->id]);
    }

    private static function cut(string $error): string
    {
        return mb_substr($error, 0, 1000);
    }
}
