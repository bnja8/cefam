<?php
// Propósito: Verifica una conducta funcional o estructural y protege una regla frente a regresiones.

namespace Tests\Support;

use Illuminate\Support\Facades\DB;
use PDO;
use RuntimeException;

final class MySqlTestSafety
{
    private const DATABASE_PATTERN = '/\Acefam_mysql_test_[a-z0-9_]{8,47}\z/i';

    public static function expectedDatabase(): string
    {
        $database = self::environment('CEFA_MYSQL_TEST_DATABASE');
        self::assertSafeDatabaseName($database);

        return $database;
    }

    public static function rootDatabase(): string
    {
        $database = self::environment('CEFA_MYSQL_TEST_ROOT_DATABASE');
        self::assertSafeDatabaseName($database);

        return $database;
    }

    public static function assertSafeDatabaseName(?string $database): void
    {
        if ($database === null || ! preg_match(self::DATABASE_PATTERN, $database)) {
            throw new RuntimeException('MySQL tests require a new, uniquely named cefam_mysql_test_ database.');
        }
    }

    public static function assertEnvironment(): void
    {
        $expected = self::expectedDatabase();
        $environment = [
            'APP_ENV' => 'testing',
            'DB_CONNECTION' => 'mysql',
            'DB_DATABASE' => $expected,
            'DB_HOST' => '127.0.0.1',
            'DB_PORT' => '3306',
            'DB_USERNAME' => 'cefam_test',
        ];

        foreach ($environment as $key => $value) {
            if (self::environment($key) !== $value) {
                throw new RuntimeException('MySQL tests refused an unverified environment or database target.');
            }
        }
    }

    public static function assertCurrentConnection(string $connectionName = 'mysql'): void
    {
        self::assertEnvironment();
        $connection = config("database.connections.{$connectionName}");
        if (($connection['driver'] ?? null) !== 'mysql'
            || ($connection['database'] ?? null) !== self::expectedDatabase()
            || ($connection['host'] ?? null) !== '127.0.0.1'
            || (string) ($connection['port'] ?? '') !== '3306'
            || ($connection['username'] ?? null) !== 'cefam_test') {
            throw new RuntimeException('MySQL test connection configuration does not match the isolated target.');
        }

        $identity = DB::connection($connectionName)
            ->selectOne('SELECT DATABASE() AS database_name')
            ->database_name;
        if ($identity !== self::expectedDatabase()) {
            throw new RuntimeException('MySQL test connection selected an unexpected database.');
        }
    }

    public static function assertPdoConnection(): void
    {
        self::assertEnvironment();
        $host = self::environment('DB_HOST');
        $port = self::environment('DB_PORT');
        $database = self::expectedDatabase();
        $pdo = new PDO(
            "mysql:host={$host};port={$port};dbname={$database}",
            self::environment('DB_USERNAME'),
            self::environment('DB_PASSWORD', ''),
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
        );
        if ($pdo->query('SELECT DATABASE()')->fetchColumn() !== $database) {
            throw new RuntimeException('MySQL test PDO selected an unexpected database.');
        }
    }

    public static function createEmptyDatabase(string $database): void
    {
        self::assertSafeDatabaseName($database);
        $username = self::environment('DB_USERNAME');
        $host = self::environment('DB_HOST');
        $port = self::environment('DB_PORT');
        if ($host !== '127.0.0.1' || $port !== '3306' || $username !== 'cefam_test') {
            throw new RuntimeException('Creating MySQL test databases is restricted to the local dedicated test account.');
        }

        $server = new PDO(
            "mysql:host={$host};port={$port}",
            $username,
            self::environment('DB_PASSWORD', ''),
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
        );
        $serverIdentity = $server->query('SELECT DATABASE() AS database_name')->fetchColumn();
        if ($serverIdentity !== null) {
            throw new RuntimeException('MySQL database creation must use a connection with no selected schema.');
        }

        $exists = $server->prepare('SELECT COUNT(*) FROM information_schema.SCHEMATA WHERE SCHEMA_NAME = ?');
        $exists->execute([$database]);
        if ((int) $exists->fetchColumn() !== 0) {
            throw new RuntimeException('Refusing to reuse an existing MySQL test database; choose a fresh unique name.');
        }

        $server->exec('CREATE DATABASE `'.$database.'` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
        $target = new PDO(
            "mysql:host={$host};port={$port};dbname={$database}",
            $username,
            self::environment('DB_PASSWORD', ''),
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
        );
        if ($target->query('SELECT DATABASE()')->fetchColumn() !== $database) {
            throw new RuntimeException('The newly created MySQL test database did not become the selected schema.');
        }
        $tableCount = $target->prepare(
            'SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = ?'
        );
        $tableCount->execute([$database]);
        if ((int) $tableCount->fetchColumn() !== 0) {
            throw new RuntimeException('A new MySQL test database must be empty before migrations run.');
        }
    }

    public static function useDatabase(string $database): void
    {
        self::assertSafeDatabaseName($database);
        putenv('DB_DATABASE='.$database);
        putenv('CEFA_MYSQL_TEST_DATABASE='.$database);
        $_ENV['DB_DATABASE'] = $database;
        $_SERVER['DB_DATABASE'] = $database;
        $_ENV['CEFA_MYSQL_TEST_DATABASE'] = $database;
        $_SERVER['CEFA_MYSQL_TEST_DATABASE'] = $database;

        config([
            'database.default' => 'mysql',
            'database.connections.mysql.database' => $database,
        ]);
        DB::purge('mysql');
        DB::setDefaultConnection('mysql');
        self::assertCurrentConnection();
    }

    private static function environment(string $key, ?string $default = null): ?string
    {
        $value = $_SERVER[$key] ?? $_ENV[$key] ?? getenv($key);

        return is_string($value) && $value !== '' ? $value : $default;
    }
}
