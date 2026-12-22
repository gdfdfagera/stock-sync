<?php

declare(strict_types=1);

namespace StockSync\Sync;

use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use StockSync\Channel\Channel;
use StockSync\Channel\ChannelException;
use StockSync\Queue\SyncJob;
use StockSync\Queue\SyncQueue;

final class SyncWorker
{
    private const MAX_BACKOFF = 3600;

    /** @var array<string, Channel> */
    private array $channels = [];

    /** @param iterable<Channel> $channels */
    public function __construct(
        private readonly SyncQueue $queue,
        iterable $channels,
        private readonly LoggerInterface $logger = new NullLogger(),
        private readonly int $maxAttempts = 6,
    ) {
        foreach ($channels as $channel) {
            $this->channels[$channel->name()] = $channel;
        }
    }

    public function run(int $now, int $limit = 100): RunStats
    {
        $stats = new RunStats();

        foreach ($this->queue->due($now, array_keys($this->channels), $limit) as $job) {
            try {
                $this->channels[$job->channel]->pushQuantity($job->externalId, $job->qty);
            } catch (ChannelException $e) {
                $this->handleChannelError($job, $e, $now, $stats);
                continue;
            } catch (\Throwable $e) {
                // a bug or bad data must not block the queue, park the row and go on
                $this->queue->fail($job, get_class($e) . ': ' . $e->getMessage(), $now);
                $this->logger->error('Unexpected error for {job}: {error}', [
                    'job' => $job->label(),
                    'error' => get_class($e) . ': ' . $e->getMessage(),
                ]);
                $stats->failed++;
                continue;
            }

            if ($this->queue->markDone($job, $now)) {
                $this->logger->info('Pushed {job}', ['job' => $job->label()]);
                $stats->done++;
            } else {
                $this->logger->info('Stock changed while pushing {job}, will push again', ['job' => $job->label()]);
                $stats->requeued++;
            }
        }

        return $stats;
    }

    /** 1 min, 2, 4, 8 ... capped at 1 hour */
    public static function backoff(int $attempts): int
    {
        return min(60 * (2 ** min($attempts, 10)), self::MAX_BACKOFF);
    }

    private function handleChannelError(SyncJob $job, ChannelException $e, int $now, RunStats $stats): void
    {
        if ($e->retryable && $job->attempts + 1 < $this->maxAttempts) {
            $delay = $e->retryAfter ?? self::backoff($job->attempts);
            $this->queue->retryLater($job, $e->getMessage(), $delay, $now);
            $this->logger->warning('Retry {job} in {delay}s: {error}', [
                'job' => $job->label(),
                'delay' => $delay,
                'error' => $e->getMessage(),
            ]);
            $stats->retry++;

            return;
        }

        $this->queue->fail($job, $e->getMessage(), $now);
        $this->logger->error('Failed {job}: {error}', ['job' => $job->label(), 'error' => $e->getMessage()]);
        $stats->failed++;
    }
}
