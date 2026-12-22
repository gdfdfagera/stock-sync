<?php

declare(strict_types=1);

namespace StockSync\Tests\Unit\Log;

use PHPUnit\Framework\TestCase;
use StockSync\Infrastructure\Log\FileLogger;

final class FileLoggerTest extends TestCase
{
    public function testWritesLevelAndFillsPlaceholders(): void
    {
        $file = (string) tempnam(sys_get_temp_dir(), 'log');
        try {
            (new FileLogger($file))->warning('Retry {job} in {delay}s', ['job' => 'ebay X -> 1', 'delay' => 60]);

            self::assertMatchesRegularExpression(
                '~^\d{4}-\d\d-\d\d \d\d:\d\d:\d\d WARNING Retry ebay X -> 1 in 60s\n$~',
                (string) file_get_contents($file),
            );
        } finally {
            unlink($file);
        }
    }
}
