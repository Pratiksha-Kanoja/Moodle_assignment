<?php

declare(strict_types=1);

namespace EnrolmentSync\Import;

use EnrolmentSync\Csv\CsvReader;

/**
 * Writes rows that need fixing (skip/conflict) as a CSV the SIS team can
 * correct and re-export: the original values plus line, action, reason and
 * an explanation.
 */
final class RejectsCsvWriter
{
    /** @var resource */
    private $handle;
    /** @var list<string> */
    private array $columns;

    /**
     * @param resource $handle
     * @param list<string>|null $columns original columns to include (default: the required ones)
     */
    public function __construct($handle, ?array $columns = null)
    {
        $this->handle = $handle;
        $this->columns = $columns ?? CsvReader::REQUIRED_COLUMNS;
        fputcsv($this->handle, ['line', 'action', 'reason', 'problem', ...$this->columns], ',', '"', '');
    }

    public function write(RowResult $result): void
    {
        if (!$result->action->isRejected()) {
            return;
        }
        $values = array_map(fn (string $c): string => self::safe((string) ($result->raw[$c] ?? '')), $this->columns);
        fputcsv(
            $this->handle,
            [$result->line, $result->action->value, $result->reason->value, self::safe($result->message), ...$values],
            ',',
            '"',
            '',
        );
    }

    /** Stop spreadsheet apps from executing values that start with a formula character. */
    private static function safe(string $value): string
    {
        return ($value !== '' && str_contains('=+-@', $value[0])) ? "'" . $value : $value;
    }
}
