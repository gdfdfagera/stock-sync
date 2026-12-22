<?php
declare(strict_types=1);

namespace StockSync\Http;

final class CurlHttpClient implements HttpClient
{
    public function __construct(private int $timeout = 20) {}

    public function post(string $url, array $headers, string $body): Response
    {
        $respHeaders = [];
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $body,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => $this->timeout,
            CURLOPT_HEADERFUNCTION => function ($ch, string $line) use (&$respHeaders): int {
                $parts = explode(':', $line, 2);
                if (count($parts) === 2) {
                    $respHeaders[trim($parts[0])] = trim($parts[1]);
                }
                return strlen($line);
            },
        ]);
        $out = curl_exec($ch);
        if ($out === false) {
            $err = curl_error($ch);
            throw new \RuntimeException("HTTP request to $url failed: $err");
        }
        return new Response((int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE), (string) $out, $respHeaders);
    }
}
