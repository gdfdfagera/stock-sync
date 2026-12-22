<?php

declare(strict_types=1);

namespace StockSync\Tests\Support;

use StockSync\Infrastructure\Http\HttpClient;
use StockSync\Infrastructure\Http\Response;

/** Returns queued responses in order and remembers what was sent. */
final class FakeHttpClient implements HttpClient
{
    /** @var list<array{url: string, headers: list<string>, body: string}> */
    public array $requests = [];

    /** @param list<Response|\Throwable> $responses */
    public function __construct(private array $responses = [])
    {
    }

    public function post(string $url, array $headers, string $body): Response
    {
        $this->requests[] = ['url' => $url, 'headers' => $headers, 'body' => $body];
        $next = array_shift($this->responses) ?? new Response(200, '{}');
        if ($next instanceof \Throwable) {
            throw $next;
        }

        return $next;
    }
}
