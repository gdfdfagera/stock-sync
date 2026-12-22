<?php
declare(strict_types=1);

namespace StockSync\Channel;

interface Channel
{
    public function name(): string;

    /** @throws ChannelError */
    public function pushQuantity(string $externalId, int $qty): void;
}
