<?php
declare(strict_types=1);

namespace StockSync\Channel;

final class ChannelError extends \RuntimeException
{
    public function __construct(
        string $message,
        public readonly bool $retryable,
        public readonly ?int $retryAfter = null,
    ) {
        parent::__construct($message);
    }

    /** 429 and 5xx are worth retrying, other 4xx mean our request is wrong. */
    public static function fromStatus(string $channel, int $status, string $body, ?string $retryAfter): self
    {
        $retryable = $status === 429 || $status >= 500;
        $after = is_numeric($retryAfter) ? (int) ceil((float) $retryAfter) : null;
        return new self(sprintf('%s HTTP %d: %s', $channel, $status, substr($body, 0, 300)), $retryable, $after);
    }
}
