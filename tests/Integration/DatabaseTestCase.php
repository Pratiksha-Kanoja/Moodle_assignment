<?php

declare(strict_types=1);

namespace EnrolmentSync\Tests\Integration;

use EnrolmentSync\Config;
use EnrolmentSync\Db\Database;
use EnrolmentSync\Tests\Support\Csv;
use PDO;
use PHPUnit\Framework\TestCase;

/**
 * Runs against a real PostgreSQL database that the tests may wipe. Configure
 * it with TEST_DB_HOST, TEST_DB_PORT, TEST_DB_NAME, TEST_DB_USER and
 * TEST_DB_PASSWORD; without TEST_DB_NAME these tests are skipped.
 */
abstract class DatabaseTestCase extends TestCase
{
    protected PDO $pdo;
    protected Config $config;

    protected function setUp(): void
    {
        $name = getenv('TEST_DB_NAME');
        if ($name === false || $name === '') {
            self::markTestSkipped('Set TEST_DB_NAME (and TEST_DB_HOST/PORT/USER/PASSWORD) to run database tests.');
        }
        $this->config = Config::fromEnvironment([
            'DB_HOST' => (string) (getenv('TEST_DB_HOST') ?: 'localhost'),
            'DB_PORT' => (string) (getenv('TEST_DB_PORT') ?: '5432'),
            'DB_NAME' => $name,
            'DB_USER' => (string) (getenv('TEST_DB_USER') ?: 'sync'),
            'DB_PASSWORD' => (string) (getenv('TEST_DB_PASSWORD') ?: 'sync'),
        ]);
        $this->pdo = Database::connect($this->config);
        $this->pdo->exec('DROP TABLE IF EXISTS enrolments, users, import_runs CASCADE');
    }

    protected function tearDown(): void
    {
        Csv::cleanup();
    }

    /** A fingerprint of every stored row including its physical version (xmin). */
    protected function fingerprint(): string
    {
        $rows = $this->pdo->query(
            "SELECT 'u', xmin::text, to_jsonb(u)::text FROM users u
             UNION ALL SELECT 'e', xmin::text, to_jsonb(e)::text FROM enrolments e
             UNION ALL SELECT 'r', xmin::text, to_jsonb(r)::text FROM import_runs r
             ORDER BY 1, 3",
        )->fetchAll(PDO::FETCH_NUM);
        return md5(json_encode($rows, JSON_THROW_ON_ERROR));
    }

    /** @return array<string, string> environment for running bin/sync against the test database */
    protected function cliEnv(): array
    {
        return [
            'DB_HOST' => $this->config->dbHost,
            'DB_PORT' => (string) $this->config->dbPort,
            'DB_NAME' => $this->config->dbName,
            'DB_USER' => $this->config->dbUser,
            'DB_PASSWORD' => $this->config->dbPassword,
            'PATH' => (string) getenv('PATH'),
        ];
    }

    /**
     * @param list<string> $args
     * @return array{0: int, 1: string, 2: string} exit code, stdout, stderr
     */
    protected function cli(array $args, string $memoryLimit = '128M'): array
    {
        $cmd = [PHP_BINARY, '-d', "memory_limit={$memoryLimit}", dirname(__DIR__, 2) . '/bin/sync', ...$args];
        $process = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, $this->cliEnv());
        self::assertIsResource($process);
        $stdout = (string) stream_get_contents($pipes[1]);
        $stderr = (string) stream_get_contents($pipes[2]);
        return [proc_close($process), $stdout, $stderr];
    }
}
