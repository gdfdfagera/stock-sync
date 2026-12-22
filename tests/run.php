<?php
declare(strict_types=1);

// Tiny test runner so the project has no dependencies: php tests/run.php

require __DIR__ . '/../src/bootstrap.php';
require __DIR__ . '/helpers.php';

foreach (glob(__DIR__ . '/*Test.php') as $file) {
    require $file;
}

$passed = 0;
$failed = 0;
foreach (get_defined_functions()['user'] as $fn) {
    if (!str_starts_with($fn, 'test_')) {
        continue;
    }
    try {
        $fn();
        $passed++;
        echo "  ok   $fn\n";
    } catch (Throwable $e) {
        $failed++;
        echo "  FAIL $fn: {$e->getMessage()}\n";
    }
}

echo "\n$passed passed, $failed failed\n";
exit($failed > 0 ? 1 : 0);
