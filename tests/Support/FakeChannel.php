<?php

declare(strict_types=1);

namespace StockSync\Tests\Support;

use StockSync\Channel\Channel;

final class FakeChannel implements Channel
{
    /** @var list<array{string, int}> */
    public array $pushed = [];

    /** @var (\Closure(): void)|null */
    private ?\Closure $onPush;

    /** @param list<\Throwable|null> $results one per call, null = success */
    public function __construct(
        private readonly string $name,
        private array $results = [],
        ?\Closure $onPush = null,
    ) {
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
