<?php

declare(strict_types=1);

namespace EnrolmentSync\Db;

use EnrolmentSync\Config;
use EnrolmentSync\Import\ImportException;
use PDO;
use PDOException;

final class Database
{
    public static function connect(Config $config): PDO
    {
        $dsn = sprintf(
            'pgsql:host=%s;port=%d;dbname=%s;connect_timeout=5',
            $config->dbHost,
            $config->dbPort,
            $config->dbName,
        );
        try {
            $pdo = new PDO($dsn, $config->dbUser, $config->dbPassword, [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES => false,
            ]);
            $pdo->exec("SET TIME ZONE 'UTC'");
            return $pdo;
        } catch (PDOException $e) {
            throw new ImportException(
                "Could not connect to PostgreSQL at {$config->dbHost}:{$config->dbPort}/{$config->dbName}: "
                . $e->getMessage(),
                ImportException::DATABASE,
                $e,
            );
        }
    }
}
