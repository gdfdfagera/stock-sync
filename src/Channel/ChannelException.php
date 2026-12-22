<?php

declare(strict_types=1);

namespace StockSync\Channel;

final class ChannelException extends \RuntimeException
{
    public function __construct(
        string $message,
        public readonly bool $retryable,
        public readonly ?int $retryAfter = null,
        ?\Throwable $previous = null,
        /** the whole channel is unavailable (auth, rate limit), not just this item */
        public readonly bool $channelWide = false,
    ) {
        parent::__construct($message, 0, $previous);
    }

    public static function permanent(string $message): self
    {
        return new self($message, false);
    }

    public static function temporary(string $message, ?\Throwable $previous = null): self
    {
        return new self($message, true, null, $previous);
    }

    /**
     * 401/403: token expired or revoked, 429: rate limit. Both stop the whole channel.
     * 408 and 5xx are worth retrying. Other 4xx mean this request is wrong.
     */
    public static function fromStatus(string $channel, int $status, string $body, ?string $retryAfter): self
    {
        $channelWide = in_array($status, [401, 403, 429], true);
        $retryable = $channelWide || $status === 408 || $status >= 500;
        $after = is_numeric($retryAfter) ? (int) ceil((float) $retryAfter) : null;
        $message = sprintf('%s HTTP %d: %s', $channel, $status, mb_substr($body, 0, 300));

        return new self($message, $retryable, $after, null, $channelWide);
    }
}
