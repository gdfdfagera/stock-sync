<?php
declare(strict_types=1);

namespace StockSync\Tests\Support;

use StockSync\Http\HttpClient;
use StockSync\Http\Response;

/** Returns queued responses in order and remembers what was sent. */
final class FakeHttpClient implements HttpClient
{
    public array $requests = [];

    /** @param array<Response|\Throwable> $responses */
    public function __construct(private array $responses = []) {}

    public function post(string $url, array $headers, string $body): Response
    {
        $this->requests[] = compact('url', 'headers', 'body');
        $next = array_shift($this->responses) ?? new Response(200, '{}');
        if ($next instanceof \Throwable) {
            throw $next;
        }
        return $next;
    }
}
