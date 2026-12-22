<?php

declare(strict_types=1);

namespace StockSync\Tests\Unit\Config;

use PHPUnit\Framework\TestCase;
use StockSync\Config\Env;

final class EnvTest extends TestCase
{
    private string $file;

    protected function setUp(): void
    {
        $this->file = (string) tempnam(sys_get_temp_dir(), 'env');
        putenv('SS_TEST_A');
        putenv('SS_TEST_B');
        putenv('SS_TEST_C');
    }

    protected function tearDown(): void
    {
        unlink($this->file);
        putenv('SS_TEST_A');
        putenv('SS_TEST_B');
        putenv('SS_TEST_C');
    }

    public function testParsesValuesSkipsCommentsAndStripsQuotes(): void
    {
        file_put_contents($this->file, "# comment\n\nSS_TEST_A=plain\nSS_TEST_B = \"quoted value\"\nnot a pair\n");

        Env::load($this->file);

        self::assertSame('plain', Env::get('SS_TEST_A'));
        self::assertSame('quoted value', Env::get('SS_TEST_B'));
    }

    public function testRealEnvironmentWinsOverFile(): void
    {
        putenv('SS_TEST_C=from-env');
        file_put_contents($this->file, "SS_TEST_C=from-file\n");

        Env::load($this->file);

        self::assertSame('from-env', Env::get('SS_TEST_C'));
    }

    public function testMissingFileIsFineAndDefaultIsUsed(): void
    {
        Env::load('/nonexistent/.env');

        self::assertSame('fallback', Env::get('SS_TEST_A', 'fallback'));
    }
}
