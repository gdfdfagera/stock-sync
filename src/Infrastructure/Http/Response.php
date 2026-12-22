<?php

declare(strict_types=1);

namespace StockSync\Infrastructure\Http;

final readonly class Response
{
    /** @param array<string, string> $headers */
    public function __construct(
        public int $status,
        public string $body,
        public array $headers = [],
    ) {
    }

    /**
     * @return array<mixed>
     * @throws \JsonException when the body is not a JSON object/array
     */
    public function json(): array
    {
        $data = json_decode($this->body, true, 512, JSON_THROW_ON_ERROR);
        if (!is_array($data)) {
            throw new \JsonException('Expected a JSON object, got ' . get_debug_type($data));
        }

        return $data;
    }

    public function header(string $name): ?string
    {
        foreach ($this->headers as $key => $value) {
            if (strcasecmp($key, $name) === 0) {
                return $value;
            }
        }

        return null;
    }
}
