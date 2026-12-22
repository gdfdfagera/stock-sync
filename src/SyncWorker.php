<?php
declare(strict_types=1);

namespace StockSync;

use StockSync\Channel\Channel;
use StockSync\Channel\ChannelError;

final class SyncWorker
{
    /** @var array<string, Channel> */
    private array $channels = [];

    /** @var callable(string): void */
    private $log;

    public function __construct(
        private SyncQueue $queue,
        array $channels,
        ?callable $log = null,
        private int $maxAttempts = 6,
    ) {
        foreach ($channels as $c) {
            $this->channels[$c->name()] = $c;
        }
        $this->log = $log ?? static function (string $line): void {};
    }

    /** @return array{done: int, retry: int, failed: int, requeued: int} */
    public function run(int $now, int $limit = 100): array
    {
        $stats = ['done' => 0, 'retry' => 0, 'failed' => 0, 'requeued' => 0];

        foreach ($this->queue->due($now, $limit) as $job) {
            $id = (int) $job['id'];
            $qty = (int) $job['qty'];
            $attempts = (int) $job['attempts'];
            $label = "{$job['channel']} {$job['sku']} -> {$qty}";

            $channel = $this->channels[$job['channel']] ?? null;
            if ($channel === null) {
                $this->queue->fail($id, 'channel not configured', $now);
                ($this->log)("FAIL  $label: channel not configured");
                $stats['failed']++;
                continue;
            }

            try {
                $channel->pushQuantity((string) $job['external_id'], $qty);
            } catch (ChannelError $e) {
                if ($e->retryable && $attempts + 1 < $this->maxAttempts) {
                    $delay = $e->retryAfter ?? self::backoff($attempts);
                    $this->queue->retryLater($id, $e->getMessage(), $delay, $now);
                    ($this->log)("RETRY $label in {$delay}s: {$e->getMessage()}");
                    $stats['retry']++;
                } else {
                    $this->queue->fail($id, $e->getMessage(), $now);
                    ($this->log)("FAIL  $label: {$e->getMessage()}");
                    $stats['failed']++;
                }
                continue;
            }

            if ($this->queue->markDone($id, $qty, $now)) {
                ($this->log)("OK    $label");
                $stats['done']++;
            } else {
                ($this->log)("AGAIN $label: stock changed while pushing");
                $stats['requeued']++;
            }
        }

        return $stats;
    }

    /** 1 min, 2, 4, 8 ... capped at 1 hour */
    public static function backoff(int $attempts): int
    {
        return min(60 * (2 ** $attempts), 3600);
    }
}
