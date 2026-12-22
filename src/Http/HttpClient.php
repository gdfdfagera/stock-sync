<?php
declare(strict_types=1);

namespace StockSync\Http;

interface HttpClient
{
    /** @throws \RuntimeException on network errors (timeout, DNS, etc.) */
    public function post(string $url, array $headers, string $body): Response;
}
