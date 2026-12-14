<?php

declare(strict_types=1);

namespace EnrolmentSync\Tests\Integration;

use EnrolmentSync\Db\Database;
use EnrolmentSync\Db\Schema;
use EnrolmentSync\Import\Importer;
use EnrolmentSync\Import\ImportException;
use EnrolmentSync\Store\PostgresStore;
use EnrolmentSync\Tests\Support\Csv;
use EnrolmentSync\Tests\Support\Factory;

final class PostgresImportTest extends DatabaseTestCase
{
    private const SAMPLE = __DIR__ . '/../../sample/enrolments_sample.csv';

    private function importer(): Importer
    {
        return Factory::importer(new PostgresStore($this->pdo));
    }

    public function testDryRunAgainstADatabaseWithoutTablesCreatesNothing(): void
    {
        [$report] = Factory::run($this->importer(), self::SAMPLE);
        self::assertSame(32, $report->actions['create']);
        self::assertFalse((bool) $this->pdo->query("SELECT to_regclass('public.enrolments') IS NOT NULL")->fetchColumn());
    }

    public function testSecondImportOfTheSameFileWritesNothing(): void
    {
        Schema::create($this->pdo);
        Factory::run($this->importer(), self::SAMPLE, apply: true);
        $this->pdo->exec('DELETE FROM import_runs'); // the run log is expected to grow
        $before = $this->fingerprint();

        [$report] = Factory::run($this->importer(), self::SAMPLE, apply: true);
        $this->pdo->exec('DELETE FROM import_runs');

        self::assertSame($before, $this->fingerprint(), 'no row may be rewritten (xmin unchanged)');
        self::assertSame(32, $report->actions['unchanged']);
    }

    public function testStoredValuesAreUtcAndNormalised(): void
    {
        Schema::create($this->pdo);
        Factory::run($this->importer(), Csv::file([Csv::row(['email' => ' ANA@Example.com', 'first_name' => 'ANA', 'course_code' => 'cs101'])]), apply: true);
        $row = $this->pdo->query(
            "SELECT u.email, u.first_name, e.course_code, to_char(e.starts_at AT TIME ZONE 'UTC', 'YYYY-MM-DD HH24:MI') AS starts
               FROM enrolments e JOIN users u ON u.id = e.user_id",
        )->fetch();
        self::assertSame(['email' => 'ana@example.com', 'first_name' => 'Ana', 'course_code' => 'CS101', 'starts' => '2026-02-28 20:00'], $row);
    }

    public function testDryRunNeverChangesAPopulatedDatabase(): void
    {
        Schema::create($this->pdo);
        Factory::run($this->importer(), self::SAMPLE, apply: true);
        $before = $this->fingerprint();

        [$report] = Factory::run($this->importer(), Csv::file([Csv::row(['email' => 'new@example.com'])]));
        self::assertSame(1, $report->actions['create']);
        self::assertSame(32, $report->removals);
        self::assertSame($before, $this->fingerprint());
    }

    public function testDatabaseRefusesToOverwriteNewerDataEvenIfThePreviewWasStale(): void
    {
        Schema::create($this->pdo);
        Factory::run($this->importer(), Csv::file([Csv::row(['status' => 'suspended', 'source_updated_at' => '2026-02-10T08:00:00'])]), apply: true);

        // Simulate a writer that classified the row before the newer data landed:
        // the SQL guard must still keep the newer stored value.
        $older = Factory::validator()->validate(new \EnrolmentSync\Csv\CsvRow(1, [
            'email' => 'ana@example.com', 'first_name' => 'Ana', 'last_name' => 'Lee', 'course_code' => 'CS101',
            'role' => 'student', 'starts_at' => '2026-03-01T09:00:00', 'ends_at' => '2026-11-01T17:00:00',
            'status' => 'active', 'source_updated_at' => '2026-02-01T08:00:00',
        ], 9, 9, false))->record;
        $store = new PostgresStore($this->pdo);
        $store->begin(false);
        $store->applyChunk([new \EnrolmentSync\Store\WritePlan($older, \EnrolmentSync\Store\NameWrite::Upsert, true)]);
        $store->commit();

        self::assertSame('suspended', $this->pdo->query('SELECT status FROM enrolments')->fetchColumn());
    }

    public function testRemovesEnrolmentsThatAreNoLongerInTheFile(): void
    {
        Schema::create($this->pdo);
        Factory::run($this->importer(), Csv::file([Csv::row(['course_code' => 'A1']), Csv::row(['course_code' => 'B2'])]), apply: true);
        [$report] = Factory::run($this->importer(), Csv::file([Csv::row(['course_code' => 'A1'])]), apply: true);

        self::assertSame(1, $report->removed);
        self::assertSame(['A1'], $this->pdo->query('SELECT course_code FROM enrolments')->fetchAll(\PDO::FETCH_COLUMN));
    }

    public function testSecondConcurrentApplyIsRefusedAndChangesNothing(): void
    {
        Schema::create($this->pdo);
        $other = Database::connect($this->config);
        $other->beginTransaction();
        $other->query('SELECT pg_advisory_xact_lock(' . PostgresStore::LOCK_ID . ')');

        try {
            Factory::run($this->importer(), self::SAMPLE, apply: true);
            self::fail('expected the import to be refused');
        } catch (ImportException $e) {
            self::assertSame(ImportException::CONCURRENT, $e->kind);
        } finally {
            $other->rollBack();
        }
        self::assertSame(0, (int) $this->pdo->query('SELECT count(*) FROM enrolments')->fetchColumn());
    }

    public function testParallelCliImportsLeaveConsistentData(): void
    {
        $this->cli(['create-schema']);
        $files = [];
        for ($i = 0; $i < 4; $i++) {
            $files[] = Csv::file(array_map(
                static fn (int $n): string => Csv::row(['email' => "p{$n}@example.com", 'source_updated_at' => "2026-02-0" . ($i + 1) . "T08:00:00"]),
                range(1, 2000),
            ));
        }
        $procs = [];
        foreach (array_map(fn (string $f): array => [PHP_BINARY, dirname(__DIR__, 2) . '/bin/sync', 'import', '--file', $f], $files) as $cmd) {
            $procs[] = proc_open($cmd, [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes, null, $this->cliEnv());
        }
        $codes = array_map(static fn ($p): int => proc_close($p), $procs);

        foreach ($codes as $code) {
            self::assertContains($code, [0, 3], 'each import either applied or was refused as concurrent');
        }
        self::assertContains(0, $codes);
        self::assertSame(2000, (int) $this->pdo->query('SELECT count(*) FROM enrolments')->fetchColumn());
        self::assertSame(2000, (int) $this->pdo->query('SELECT count(*) FROM users')->fetchColumn());
    }
}
