<?php

declare(strict_types=1);

namespace StockSync\Infrastructure\Http;

interface HttpClient
{
    /**
     * @param list<string> $headers
     * @throws TransportException
     */
    public function post(string $url, array $headers, string $body): Response;
}
