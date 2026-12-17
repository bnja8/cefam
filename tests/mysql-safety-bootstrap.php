<?php
// Propósito: Verifica una conducta funcional o estructural y protege una regla frente a regresiones.

use Tests\Support\MySqlTestSafety;

require dirname(__DIR__).'/vendor/autoload.php';

if (class_exists(Dotenv\Dotenv::class)) {
    Dotenv\Dotenv::createImmutable(dirname(__DIR__), '.env.testing')->safeLoad();
}

MySqlTestSafety::assertEnvironment();
MySqlTestSafety::rootDatabase();
MySqlTestSafety::assertPdoConnection();
