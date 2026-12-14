<?php

declare(strict_types=1);

namespace EnrolmentSync\Tests\Integration;

use EnrolmentSync\Tests\Support\Csv;
use PHPUnit\Framework\Attributes\Group;

final class CliTest extends DatabaseTestCase
{
    private const SAMPLE = __DIR__ . '/../../sample/enrolments_sample.csv';

    public function testDryRunJsonIsExactlyTheContractShapeAndWritesNothing(): void
    {
        [$code, $stdout] = $this->cli(['import', '--file', self::SAMPLE, '--dry-run', '--format=json']);

        self::assertSame(0, $code);
        $rows = [];
        for ($line = 1; $line <= 36; $line++) {
            [$action, $reason] = match ($line) {
                5 => ['skip', 'invalid_email'],
                10 => ['skip', 'missing_field'],
                15, 16 => ['conflict', 'role_conflict_in_file'],
                default => ['create', 'ok'],
            };
            $rows[] = ['line' => $line, 'action' => $action, 'reason' => $reason];
        }
        self::assertSame(json_encode(['rows' => $rows]), trim($stdout));
        self::assertFalse((bool) $this->pdo->query("SELECT to_regclass('public.enrolments') IS NOT NULL")->fetchColumn());
    }

    public function testFailuresGoToStderrWithNonZeroExit(): void
    {
        [$code, $stdout, $stderr] = $this->cli(['import', '--file', '/no/such.csv', '--dry-run', '--format=json']);
        self::assertSame(1, $code);
        self::assertSame('', $stdout);
        self::assertStringContainsString('File not found', $stderr);

        [$code, , $stderr] = $this->cli(['import', '--file', self::SAMPLE]);
        self::assertSame(1, $code);
        self::assertStringContainsString('create-schema', $stderr);
    }

    public function testApplyThenReapplyAndWriteRejects(): void
    {
        self::assertSame(0, $this->cli(['create-schema'])[0]);
        $rejects = tempnam(sys_get_temp_dir(), 'rejects') . '.csv';
        [$code, $stdout] = $this->cli(['import', '--file', self::SAMPLE, '--rejects', $rejects]);
        self::assertSame(0, $code);
        self::assertStringContainsString('create 32', $stdout);
        self::assertCount(5, file($rejects, FILE_SKIP_EMPTY_LINES)); // header + 4 rejected rows
        unlink($rejects);

        [, $stdout] = $this->cli(['import', '--file', self::SAMPLE]);
        self::assertStringContainsString('create 0, update 0, unchanged 32', $stdout);
    }

    #[Group('slow')]
    public function testTwoHundredThousandRowsFitIn128Megabytes(): void
    {
        $path = Csv::raw('');
        $generator = [PHP_BINARY, dirname(__DIR__, 2) . '/bin/generate-csv', '200000', $path];
        self::assertSame(0, proc_close(proc_open($generator, [], $pipes)));
        $this->cli(['create-schema']);

        [$code, $stdout, $stderr] = $this->cli(['import', '--file', $path, '--dry-run', '--format=json'], '128M');
        self::assertSame(0, $code, $stderr);
        self::assertSame(200000, substr_count($stdout, '"line":'));

        [$code, , $stderr] = $this->cli(['import', '--file', $path], '128M');
        self::assertSame(0, $code, $stderr);
    }
}
