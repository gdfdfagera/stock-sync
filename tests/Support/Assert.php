<?php
declare(strict_types=1);

namespace StockSync\Tests\Support;

final class Assert
{
    public static function same(mixed $expected, mixed $actual, string $msg = ''): void
    {
        if ($expected !== $actual) {
            throw new \RuntimeException(trim($msg . ' expected ' . var_export($expected, true) . ', got ' . var_export($actual, true)));
        }
    }

    /** @template T of \Throwable @param class-string<T> $class @return T */
    public static function throws(string $class, callable $fn): \Throwable
    {
        try {
            $fn();
        } catch (\Throwable $e) {
            if (!$e instanceof $class) {
                throw new \RuntimeException("expected $class, got " . get_class($e) . ': ' . $e->getMessage());
            }
            return $e;
        }
        throw new \RuntimeException("expected $class, nothing was thrown");
    }
}
