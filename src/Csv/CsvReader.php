<?php

declare(strict_types=1);

namespace EnrolmentSync\Csv;

use EnrolmentSync\Import\ImportException;

/**
 * Streams an enrolment CSV one record at a time so memory stays flat no
 * matter how large the file is.
 *
 * Tolerates what different exporting systems produce: a UTF-8 byte order
 * mark, CRLF line endings, comma / semicolon / tab / pipe delimiters, header
 * names in any case or with spaces, columns in any order, extra columns,
 * Windows-1252 bytes, and blank lines. It does not guess at anything that
 * would change the meaning of a value.
 */
final class CsvReader
{
    public const REQUIRED_COLUMNS = [
        'email', 'first_name', 'last_name', 'course_code', 'role',
        'starts_at', 'ends_at', 'status', 'source_updated_at',
    ];

    private const DELIMITERS = [',', ';', "\t", '|'];

    /** @var array<string, int> column name => index in the record */
    private array $columns = [];
    private string $delimiter = ',';
    private int $headerFieldCount = 0;

    public function __construct(private readonly string $path)
    {
    }

    /**
     * Yields data rows keyed by 1-based data row number (header excluded,
     * blank lines not counted).
     *
     * @return \Generator<int, CsvRow>
     */
    public function rows(): \Generator
    {
        $handle = $this->open();
        try {
            $this->readHeader($handle);
            $line = 0;
            while (($fields = fgetcsv($handle, null, $this->delimiter, '"', '')) !== false) {
                if ($fields === [null] || $fields === ['']) {
                    continue; // blank line
                }
                $line++;
                yield $line => $this->toRow($line, $fields);
            }
            if (!feof($handle)) {
                throw new ImportException("Could not read {$this->path} to the end.", ImportException::FILE);
            }
        } finally {
            fclose($handle);
        }
    }

    /** @return list<string> the header as written in the file (for rejects.csv) */
    public function headerColumns(): array
    {
        if ($this->columns === []) {
            $handle = $this->open();
            try {
                $this->readHeader($handle);
            } finally {
                fclose($handle);
            }
        }
        return array_keys($this->columns);
    }

    /** @return resource */
    private function open()
    {
        if (!file_exists($this->path)) {
            throw new ImportException("File not found: {$this->path}", ImportException::FILE);
        }
        if (is_dir($this->path)) {
            throw new ImportException("Expected a file but got a directory: {$this->path}", ImportException::FILE);
        }
        if (!is_readable($this->path)) {
            throw new ImportException("File is not readable: {$this->path}", ImportException::FILE);
        }
        $handle = @fopen($this->path, 'rb');
        if ($handle === false) {
            throw new ImportException("Could not open file: {$this->path}", ImportException::FILE);
        }
        return $handle;
    }

    /** @param resource $handle */
    private function readHeader($handle): void
    {
        $first = fgets($handle);
        if ($first === false || trim($first) === '') {
            throw new ImportException('The file is empty: expected a header row.', ImportException::FILE);
        }
        if (str_starts_with($first, "\xFF\xFE") || str_starts_with($first, "\xFE\xFF")) {
            throw new ImportException('The file is UTF-16 encoded; export it as UTF-8 CSV.', ImportException::FILE);
        }
        if (str_contains($first, "\0")) {
            throw new ImportException('The file looks binary, not CSV.', ImportException::FILE);
        }
        $bom = str_starts_with($first, "\xEF\xBB\xBF") ? 3 : 0;
        $headerLine = substr($first, $bom);
        $this->delimiter = $this->detectDelimiter($headerLine);

        // Re-read the header through fgetcsv so quoted header names work.
        fseek($handle, $bom);
        $header = fgetcsv($handle, null, $this->delimiter, '"', '');
        if ($header === false) {
            throw new ImportException('Could not read the header row.', ImportException::FILE);
        }

        $columns = [];
        foreach ($header as $index => $name) {
            $key = self::normaliseHeader((string) $name);
            if ($key === '') {
                continue;
            }
            if (isset($columns[$key])) {
                throw new ImportException("The header names column \"{$key}\" twice.", ImportException::FILE);
            }
            $columns[$key] = $index;
        }
        $missing = array_values(array_diff(self::REQUIRED_COLUMNS, array_keys($columns)));
        if ($missing !== []) {
            throw new ImportException(
                'The header is missing required column(s): ' . implode(', ', $missing)
                . '. Found: ' . implode(', ', array_keys($columns)) . '.',
                ImportException::FILE,
            );
        }
        $this->columns = $columns;
        $this->headerFieldCount = count($header);
    }

    private function detectDelimiter(string $headerLine): string
    {
        $best = ',';
        $bestCount = 0;
        foreach (self::DELIMITERS as $delimiter) {
            $count = substr_count($headerLine, $delimiter);
            if ($count > $bestCount) {
                $best = $delimiter;
                $bestCount = $count;
            }
        }
        return $best;
    }

    public static function normaliseHeader(string $name): string
    {
        $name = strtolower(trim($name, " \t\n\r\0\x0B\"'"));
        return (string) preg_replace('/[\s\-]+/', '_', $name);
    }

    /** @param list<string|null> $fields */
    private function toRow(int $line, array $fields): CsvRow
    {
        $values = [];
        foreach ($this->columns as $name => $index) {
            $value = $fields[$index] ?? null;
            if ($value !== null && !mb_check_encoding($value, 'UTF-8')) {
                // Older exporters write Windows-1252 (e.g. "Bront\xEB").
                $value = mb_convert_encoding($value, 'UTF-8', 'Windows-1252');
            }
            $values[$name] = $value;
        }
        $extra = count($fields) - $this->headerFieldCount;
        $hasExtraValues = false;
        if ($extra > 0) {
            foreach (array_slice($fields, $this->headerFieldCount) as $value) {
                if (trim((string) $value) !== '') {
                    $hasExtraValues = true;
                    break;
                }
            }
        }
        return new CsvRow($line, $values, count($fields), $this->headerFieldCount, $hasExtraValues);
    }
}
