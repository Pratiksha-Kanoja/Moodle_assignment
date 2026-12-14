<?php

declare(strict_types=1);

namespace EnrolmentSync;

use EnrolmentSync\Db\Database;
use EnrolmentSync\Import\Importer;
use EnrolmentSync\Import\LocalDateTimeParser;
use EnrolmentSync\Import\RowValidator;
use EnrolmentSync\Store\PostgresStore;
use PDO;

/**
 * Wires the import core once, for the CLI, the HTTP API and the MCP server.
 */
final class Container
{
    private ?PDO $pdo = null;

    public function __construct(public readonly Config $config)
    {
    }

    public static function fromEnvironment(): self
    {
        return new self(Config::fromEnvironment());
    }

    public function pdo(): PDO
    {
        return $this->pdo ??= Database::connect($this->config);
    }

    public function importer(): Importer
    {
        return new Importer(new PostgresStore($this->pdo()), $this->validator());
    }

    public function validator(): RowValidator
    {
        return new RowValidator(new LocalDateTimeParser(new \DateTimeZone($this->config->timezone)));
    }
}
