<?php

declare(strict_types=1);

namespace EnrolmentSync\Cli;

use EnrolmentSync\Container;
use EnrolmentSync\Db\Schema;
use EnrolmentSync\Import\ImportException;
use EnrolmentSync\Import\ImportReport;
use EnrolmentSync\Import\RejectsCsvWriter;
use EnrolmentSync\Import\RowResult;

/**
 * php bin/sync import --file <csv> [--dry-run] [--format=json|text] [--rejects=<csv>]
 * php bin/sync create-schema
 */
final class SyncCommand
{
    public const EXIT_OK = 0;
    public const EXIT_ERROR = 1;
    public const EXIT_USAGE = 2;
    public const EXIT_BUSY = 3;

    private const USAGE = <<<'TXT'
        Usage:
          php bin/sync import --file <csv> [--dry-run] [--format=json|text] [--rejects=<csv>]
          php bin/sync create-schema
          php bin/sync help

        Options:
          --file <csv>       CSV export to import (required)
          --dry-run          classify every row without changing the database
          --format=<fmt>     text (default) or json
          --rejects=<csv>    also write rows that need fixing to this CSV file

        Exit codes: 0 ok, 1 error, 2 invalid arguments, 3 another import is running
        TXT;

    /** @var resource */
    private $stdout;
    /** @var resource */
    private $stderr;

    /**
     * @param \Closure(): Container $container lazy, so "help" and argument errors need no configuration
     * @param resource|null $stdout
     * @param resource|null $stderr
     */
    public function __construct(private readonly \Closure $container, $stdout = null, $stderr = null)
    {
        $this->stdout = $stdout ?? STDOUT;
        $this->stderr = $stderr ?? STDERR;
    }

    /** @param list<string> $argv arguments without the script name */
    public function run(array $argv): int
    {
        try {
            $command = array_shift($argv);
            return match ($command) {
                'import' => $this->import(self::parseOptions($argv, ['file', 'format', 'rejects'], ['dry-run'])),
                'create-schema' => $this->createSchema(self::parseOptions($argv, [], [])),
                'help', '--help', '-h' => $this->help(),
                null => $this->usageError('No command given.'),
                default => $this->usageError("Unknown command \"{$command}\"."),
            };
        } catch (UsageException $e) {
            return $this->usageError($e->getMessage());
        } catch (ImportException $e) {
            $this->err('Error: ' . $e->getMessage());
            return $e->kind === ImportException::CONCURRENT ? self::EXIT_BUSY : self::EXIT_ERROR;
        } catch (\InvalidArgumentException $e) {
            $this->err('Configuration error: ' . $e->getMessage());
            return self::EXIT_ERROR;
        }
    }

    /** @param array<string, string|true> $options */
    private function import(array $options): int
    {
        $file = $options['file'] ?? null;
        if (!is_string($file) || $file === '') {
            throw new UsageException('import needs --file <csv>.');
        }
        $format = $options['format'] ?? 'text';
        if (!in_array($format, ['json', 'text'], true)) {
            throw new UsageException('--format must be json or text.');
        }
        $dryRun = isset($options['dry-run']);

        $rejects = null;
        $rejectsHandle = null;
        if (isset($options['rejects'])) {
            if (!is_string($options['rejects']) || $options['rejects'] === '') {
                throw new UsageException('--rejects needs a file path.');
            }
            $rejectsHandle = @fopen($options['rejects'], 'wb');
            if ($rejectsHandle === false) {
                throw new ImportException("Cannot write rejects file {$options['rejects']}.", ImportException::FILE);
            }
            $rejects = new RejectsCsvWriter($rejectsHandle);
        }

        $importer = ($this->container)()->importer();
        $first = true;
        $buffer = '';
        $onRow = function (RowResult $row) use ($format, &$first, &$buffer, $rejects): void {
            $rejects?->write($row);
            if ($format === 'json') {
                $buffer .= ($first ? '' : ',') . json_encode($row->toContractArray(), JSON_THROW_ON_ERROR);
                $first = false;
            } else {
                $buffer .= sprintf("row %-6d %-9s %-21s %s\n", $row->line, $row->action->value, $row->reason->value, $row->message);
            }
            if (strlen($buffer) > 65536) {
                fwrite($this->stdout, $buffer);
                $buffer = '';
            }
        };

        // In JSON mode nothing is printed until the import has succeeded, so a
        // failure never leaves half a JSON document on stdout.
        $tmp = null;
        if ($format === 'json') {
            $tmp = fopen('php://temp/maxmemory:1048576', 'w+b');
            $realStdout = $this->stdout;
            $this->stdout = $tmp;
        }
        try {
            $report = $dryRun ? $importer->preview($file, $onRow) : $importer->apply($file, $onRow);
            fwrite($this->stdout, $buffer);
            $buffer = '';
        } finally {
            if ($tmp !== null) {
                $this->stdout = $realStdout;
            }
            if ($rejectsHandle !== null) {
                fclose($rejectsHandle);
            }
        }

        if ($tmp !== null) {
            fwrite($this->stdout, '{"rows":[');
            rewind($tmp);
            stream_copy_to_stream($tmp, $this->stdout);
            fclose($tmp);
            fwrite($this->stdout, "]}\n");
            $this->err($this->summary($report, $dryRun));
        } else {
            fwrite($this->stdout, "\n" . $this->summary($report, $dryRun) . "\n");
        }
        return self::EXIT_OK;
    }

    private function summary(ImportReport $report, bool $dryRun): string
    {
        $a = $report->actions;
        $lines = [
            sprintf(
                '%s: %d rows. create %d, update %d, unchanged %d, skip %d, conflict %d.',
                $dryRun ? 'Dry run (nothing written)' : 'Applied',
                $report->rows,
                $a['create'],
                $a['update'],
                $a['unchanged'],
                $a['skip'],
                $a['conflict'],
            ),
        ];
        if ($dryRun) {
            $lines[] = sprintf('%d stored enrolment(s) are not in the file and would be removed.', $report->removals);
        } else {
            $lines[] = sprintf('%d stored enrolment(s) not in the file were removed.', $report->removed);
        }
        foreach ($report->removalSample as $i => $r) {
            if ($i >= 10) {
                $lines[] = '  ...';
                break;
            }
            $lines[] = "  - {$r['email']} {$r['course_code']} ({$r['role']})";
        }
        return implode("\n", $lines);
    }

    /** @param array<string, string|true> $options */
    private function createSchema(array $options): int
    {
        Schema::create(($this->container)()->pdo());
        fwrite($this->stdout, "Schema is up to date.\n");
        return self::EXIT_OK;
    }

    private function help(): int
    {
        fwrite($this->stdout, self::USAGE . "\n");
        return self::EXIT_OK;
    }

    private function usageError(string $message): int
    {
        $this->err("Error: {$message}\n\n" . self::USAGE);
        return self::EXIT_USAGE;
    }

    private function err(string $message): void
    {
        fwrite($this->stderr, $message . "\n");
    }

    /**
     * Accepts --name value, --name=value and boolean --flag.
     *
     * @param list<string> $argv
     * @param list<string> $valued
     * @param list<string> $flags
     * @return array<string, string|true>
     */
    public static function parseOptions(array $argv, array $valued, array $flags): array
    {
        $options = [];
        for ($i = 0; $i < count($argv); $i++) {
            $arg = $argv[$i];
            if (!str_starts_with($arg, '--')) {
                throw new UsageException("Unexpected argument \"{$arg}\".");
            }
            [$name, $value] = array_pad(explode('=', substr($arg, 2), 2), 2, null);
            if (in_array($name, $flags, true)) {
                if ($value !== null) {
                    throw new UsageException("--{$name} does not take a value.");
                }
                $options[$name] = true;
            } elseif (in_array($name, $valued, true)) {
                if ($value === null) {
                    $value = $argv[++$i] ?? null;
                    if ($value === null || str_starts_with($value, '--')) {
                        throw new UsageException("--{$name} needs a value.");
                    }
                }
                if (isset($options[$name])) {
                    throw new UsageException("--{$name} given more than once.");
                }
                $options[$name] = $value;
            } else {
                throw new UsageException("Unknown option --{$name}.");
            }
        }
        return $options;
    }
}
