<?php

declare(strict_types=1);

namespace StockSync\Infrastructure\Log;

use Psr\Log\AbstractLogger;

/** Appends lines to a file, php://stdout works too (docker). */
final class FileLogger extends AbstractLogger
{
    public function __construct(private readonly string $file)
    {
    }

    /** @param array<string, mixed> $context */
    public function log($level, string|\Stringable $message, array $context = []): void
    {
        $line = sprintf(
            '%s %-7s %s',
            date('Y-m-d H:i:s'),
            strtoupper((string) $level),
            self::interpolate((string) $message, $context),
        );
        file_put_contents($this->file, $line . PHP_EOL, FILE_APPEND);
    }

    /**
     * PSR-3 placeholders: "Pushed {job}" + ['job' => ...]
     *
     * @param array<string, mixed> $context
     */
    private static function interpolate(string $message, array $context): string
    {
        $replace = [];
        foreach ($context as $key => $value) {
            if (is_scalar($value) || $value instanceof \Stringable) {
                $replace['{' . $key . '}'] = (string) $value;
            }
        }

        return strtr($message, $replace);
    }
}
