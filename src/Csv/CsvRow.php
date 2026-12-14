<?php

declare(strict_types=1);

namespace EnrolmentSync\Csv;

/**
 * One raw data record from the file, values keyed by normalised column name.
 */
final readonly class CsvRow
{
    /**
     * @param array<string, string|null> $values null = the record had no field at that position
     */
    public function __construct(
        public int $line,
        public array $values,
        public int $fieldCount,
        public int $headerFieldCount,
        public bool $hasExtraValues,
    ) {
    }

    public function get(string $column): ?string
    {
        return $this->values[$column] ?? null;
    }
}
