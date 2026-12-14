<?php

declare(strict_types=1);

namespace EnrolmentSync\Import;

/**
 * A problem with the whole import (unreadable file, bad header, database
 * unavailable, another import running) as opposed to a problem with one row.
 */
class ImportException extends \RuntimeException
{
    public const FILE = 'file_error';
    public const DATABASE = 'database_error';
    public const CONCURRENT = 'import_in_progress';
    public const SCHEMA = 'schema_missing';

    public function __construct(string $message, public readonly string $kind, ?\Throwable $previous = null)
    {
        parent::__construct($message, 0, $previous);
    }
}
