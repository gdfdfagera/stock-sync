<?php

declare(strict_types=1);

namespace StockSync\Infrastructure\Http;

final class CurlHttpClient implements HttpClient
{
    public function __construct(
        private readonly int $timeout = 20,
        private readonly int $connectTimeout = 5,
    ) {
    }

    public function post(string $url, array $headers, string $body): Response
    {
        $responseHeaders = [];
        $ch = curl_init($url);
        if ($ch === false) {
            throw new TransportException("curl_init failed for $url");
        }

        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $body,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => $this->timeout,
            CURLOPT_CONNECTTIMEOUT => $this->connectTimeout,
            CURLOPT_HEADERFUNCTION => static function ($ch, string $line) use (&$responseHeaders): int {
                $parts = explode(':', $line, 2);
                if (count($parts) === 2) {
                    $responseHeaders[trim($parts[0])] = trim($parts[1]);
                }

                return strlen($line);
            },
        ]);

        $out = curl_exec($ch);
        if (!is_string($out)) {
            throw new TransportException("POST $url failed: " . curl_error($ch));
        }

        return new Response(curl_getinfo($ch, CURLINFO_RESPONSE_CODE), $out, $responseHeaders);
    }
}
