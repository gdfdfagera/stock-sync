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
    private const BATCH_SIZE = 100;
    private const MAX_BACKOFF = 3600;
    /** how long to leave a channel alone after 401/403 when the API gives no Retry-After */
    private const CHANNEL_PAUSE = 300;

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

    public function run(int $now, int $limit = self::BATCH_SIZE): RunStats
    {
        $stats = new RunStats();
        $pausedChannels = [];

        foreach ($this->queue->due($now, array_keys($this->channels), $limit) as $job) {
            if (isset($pausedChannels[$job->channel])) {
                continue; // untouched, still due on the next run
            }

            try {
                $this->channels[$job->channel]->pushQuantity($job->externalId, $job->qty);
            } catch (ChannelException $e) {
                if ($e->channelWide) {
                    $pausedChannels[$job->channel] = true;
                    $this->postpone($job, $e, $now, $stats);
                } else {
                    $this->handleChannelError($job, $e, $now, $stats);
                }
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

    /** Retry-After from the API, kept within 1 s .. 1 h */
    public static function delayFromApi(int $retryAfter): int
    {
        return max(1, min($retryAfter, self::MAX_BACKOFF));
    }

    /** 1 min, 2, 4, 8 ... capped at 1 hour */
    public static function backoff(int $attempts): int
    {
        return min(60 * (2 ** min($attempts, 10)), self::MAX_BACKOFF);
    }

    private function handleChannelError(SyncJob $job, ChannelException $e, int $now, RunStats $stats): void
    {
        if ($e->retryable && $job->attempts + 1 < $this->maxAttempts) {
            $delay = $e->retryAfter !== null ? self::delayFromApi($e->retryAfter) : self::backoff($job->attempts);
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

    private function postpone(SyncJob $job, ChannelException $e, int $now, RunStats $stats): void
    {
        $delay = self::delayFromApi($e->retryAfter ?? self::CHANNEL_PAUSE);
        $this->queue->postpone($job, $e->getMessage(), $delay, $now);
        $this->logger->error('Channel {channel} paused for this run, {job} postponed {delay}s: {error}', [
            'channel' => $job->channel,
            'job' => $job->label(),
            'delay' => $delay,
            'error' => $e->getMessage(),
        ]);
        $stats->postponed++;
    }
}
