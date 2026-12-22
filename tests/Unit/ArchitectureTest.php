<?php

declare(strict_types=1);

namespace StockSync\Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Domain code (inventory rules, queue model, worker, channel port) must not know
 * about PDO, curl or concrete adapters. Only Infrastructure and bin/ may.
 */
final class ArchitectureTest extends TestCase
{
    private const DOMAIN_DIRS = ['Inventory', 'Queue', 'Sync', 'Channel', 'Shared'];

    private const FORBIDDEN = [
        'StockSync\\Infrastructure' => 'depends on an adapter',
        'PDO' => 'talks to the database directly',
        'curl_' => 'makes HTTP calls directly',
        'StockSync\\Config' => 'reads configuration',
    ];

    #[DataProvider('domainFiles')]
    public function testDomainDoesNotDependOnInfrastructure(string $file): void
    {
        $code = (string) file_get_contents($file);
        foreach (self::FORBIDDEN as $needle => $reason) {
            self::assertStringNotContainsString($needle, $code, basename($file) . " $reason");
        }
    }

    /** @return iterable<string, array{string}> */
    public static function domainFiles(): iterable
    {
        foreach (self::DOMAIN_DIRS as $dir) {
            $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(__DIR__ . "/../../src/$dir"));
            foreach ($files as $file) {
                if ($file instanceof \SplFileInfo && $file->getExtension() === 'php') {
                    yield "$dir/" . $file->getFilename() => [$file->getPathname()];
                }
            }
        }
    }
}
