<?php

$expected = [
    'APP_ENV' => 'testing',
    'DB_CONNECTION' => 'mysql',
    'DB_DATABASE' => 'cefam_testing',
    'DB_HOST' => '127.0.0.1',
    'DB_PORT' => '3306',
    'DB_USERNAME' => 'cefam_test',
];

foreach ($expected as $key => $value) {
    $actual = $_SERVER[$key] ?? $_ENV[$key] ?? getenv($key);
    if ($actual !== $value) {
        throw new RuntimeException('MySQL test bootstrap refused an unauthorized database target.');
    }
}

require dirname(__DIR__).'/vendor/autoload.php';
