<?php
declare(strict_types=1);

namespace StockSync\Tests\Support;

use StockSync\Channel\Channel;
use StockSync\Channel\ChannelError;

final class FakeChannel implements Channel
{
    public array $pushed = [];

    /** @var callable|null */
    private $onPush;

    /** @param array<ChannelError|null> $results one per call, null = success */
    public function __construct(private string $name, private array $results = [], ?callable $onPush = null)
    {
        $this->onPush = $onPush;
    }

    public function name(): string
    {
        return $this->name;
    }

    public function pushQuantity(string $externalId, int $qty): void
    {
        $this->pushed[] = [$externalId, $qty];
        if ($this->onPush !== null) {
            ($this->onPush)();
        }
        $error = array_shift($this->results);
        if ($error !== null) {
            throw $error;
        }
    }
}
