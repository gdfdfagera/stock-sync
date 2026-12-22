<?php

declare(strict_types=1);

namespace StockSync\Channel;

interface Channel
{
    /** Same value as sync_queue.channel and listings.channel */
    public function name(): string;

    /** @throws ChannelException */
    public function pushQuantity(string $externalId, int $qty): void;
}
