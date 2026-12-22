<?php

declare(strict_types=1);

namespace StockSync\Http;

interface HttpClient
{
    /**
     * @param list<string> $headers
     * @throws TransportException
     */
    public function post(string $url, array $headers, string $body): Response;
}
