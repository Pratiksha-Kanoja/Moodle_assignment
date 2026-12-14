<?php

declare(strict_types=1);

namespace EnrolmentSync\Tests\Unit;

use EnrolmentSync\Import\ImportException;
use EnrolmentSync\Store\InMemoryStore;
use EnrolmentSync\Tests\Support\Csv;
use EnrolmentSync\Tests\Support\Factory;
use PHPUnit\Framework\TestCase;

/**
 * The import rules, proven against the in-memory store (same write rules as
 * PostgreSQL, see Integration\PostgresStoreTest).
 */
final class ImporterTest extends TestCase
{
    protected function tearDown(): void
    {
        Csv::cleanup();
    }

    public function testSampleFileAgainstAnEmptyDatabase(): void
    {
        [$report, $rows] = Factory::run(Factory::importer(new InMemoryStore(schema: false)), dirname(__DIR__, 2) . '/sample/enrolments_sample.csv');

        $expected = [];
        for ($line = 1; $line <= 36; $line++) {
            $expected[] = match ($line) {
                5 => '5:skip:invalid_email',          // john@example.com@example.com
                10 => '10:skip:missing_field',        // empty last name
                15, 16 => "{$line}:conflict:role_conflict_in_file", // user15 vs USER15, ENG120
                default => "{$line}:create:ok",
            };
        }
        self::assertSame($expected, Factory::verdicts($rows));
        self::assertSame(36, $report->rows);
    }

    public function testDuplicateAndStaleRowsAfterTheFirstOccurrence(): void
    {
        $path = Csv::file([
            Csv::row(['source_updated_at' => '2026-02-10T08:00:00']),
            Csv::row(['source_updated_at' => '2026-02-10T08:00:00']), // same -> duplicate
            Csv::row(['source_updated_at' => '2026-02-20T08:00:00']), // newer, but first wins -> duplicate
            Csv::row(['source_updated_at' => '2026-02-01T08:00:00']), // older than row 1 -> stale
            Csv::row(['email' => 'ANA@example.com ']),                 // same person after normalising
        ]);
        [, $rows] = Factory::run(Factory::importer(new InMemoryStore()), $path);
        self::assertSame(
            ['1:create:ok', '2:skip:duplicate_in_file', '3:skip:duplicate_in_file', '4:skip:stale_source', '5:skip:stale_source'],
            Factory::verdicts($rows),
        );
    }

    public function testEveryRowOfARoleConflictIsAConflictIncludingDuplicates(): void
    {
        $path = Csv::file([
            Csv::row(['role' => 'student']),
            Csv::row(['role' => 'teacher']),
            Csv::row(['role' => 'student']),
            Csv::row(['course_code' => 'MATH200']),
        ]);
        [, $rows] = Factory::run(Factory::importer(new InMemoryStore()), $path);
        self::assertSame(
            ['1:conflict:role_conflict_in_file', '2:conflict:role_conflict_in_file', '3:conflict:role_conflict_in_file', '4:create:ok'],
            Factory::verdicts($rows),
        );
    }

    public function testInvalidRowsTakeNoPartInInFileChecks(): void
    {
        $path = Csv::file([
            Csv::row(['role' => 'teacher', 'starts_at' => 'bad']), // invalid: cannot cause a role conflict
            Csv::row(['role' => 'student']),                        // first valid -> create
        ]);
        [, $rows] = Factory::run(Factory::importer(new InMemoryStore()), $path);
        self::assertSame(['1:skip:bad_date', '2:create:ok'], Factory::verdicts($rows));
    }

    public function testApplyingTheSameFileTwiceChangesNothingTheSecondTime(): void
    {
        $store = new InMemoryStore();
        $importer = Factory::importer($store);
        $path = dirname(__DIR__, 2) . '/sample/enrolments_sample.csv';

        Factory::run($importer, $path, apply: true);
        $writes = $store->writes;
        $snapshot = [$store->users, $store->enrolments];

        [$report, $rows] = Factory::run($importer, $path, apply: true);
        self::assertSame($writes, $store->writes, 'second import must not write');
        self::assertEquals($snapshot, [$store->users, $store->enrolments]);
        self::assertSame(0, $report->actions['create'] + $report->actions['update']);
        self::assertSame(32, $report->actions['unchanged']);
        self::assertSame(0, $report->removed);
    }

    public function testDryRunDoesNotModifyTheStore(): void
    {
        $store = new InMemoryStore();
        Factory::run(Factory::importer($store), Csv::file([Csv::row()]), apply: false);
        self::assertSame([], $store->enrolments);
        self::assertSame(0, $store->writes);
    }

    public function testUpdatesListWhatChanges(): void
    {
        $store = new InMemoryStore();
        $importer = Factory::importer($store);
        Factory::run($importer, Csv::file([Csv::row()]), apply: true);

        [, $rows] = Factory::run($importer, Csv::file([Csv::row([
            'status' => 'suspended',
            'first_name' => 'ANNA',
            'source_updated_at' => '2026-02-05T08:00:00',
        ])]), apply: true);

        self::assertSame(['1:update:ok'], Factory::verdicts($rows));
        self::assertSame(['Ana', 'Anna'], $rows[0]->changes['first_name']);
        self::assertSame(['active', 'suspended'], $rows[0]->changes['status']);
        self::assertSame('suspended', $store->enrolments["ana@example.com\x1FCS101"]->status);
        self::assertSame('Anna', $store->users['ana@example.com']->firstName);
    }

    public function testOlderFileNeverOverwritesNewerStoredData(): void
    {
        $store = new InMemoryStore();
        $importer = Factory::importer($store);
        Factory::run($importer, Csv::file([Csv::row(['source_updated_at' => '2026-02-10T08:00:00', 'status' => 'suspended'])]), apply: true);

        [, $rows] = Factory::run($importer, Csv::file([Csv::row(['source_updated_at' => '2026-02-01T08:00:00', 'status' => 'active'])]), apply: true);

        self::assertSame(['1:skip:stale_source'], Factory::verdicts($rows));
        self::assertSame('suspended', $store->enrolments["ana@example.com\x1FCS101"]->status);
    }

    public function testEnrolmentsMissingFromTheFileAreRemovedButInvalidRowsProtectThem(): void
    {
        $store = new InMemoryStore();
        $importer = Factory::importer($store);
        Factory::run($importer, Csv::file([
            Csv::row(['course_code' => 'A1']),
            Csv::row(['course_code' => 'B2']),
            Csv::row(['course_code' => 'C3']),
        ]), apply: true);

        $next = Csv::file([
            Csv::row(['course_code' => 'A1']),
            Csv::row(['course_code' => 'B2', 'ends_at' => 'not a date']), // invalid but still names B2
        ]);
        [$preview] = Factory::run($importer, $next);
        self::assertSame(1, $preview->removals);
        self::assertSame('C3', $preview->removalSample[0]['course_code']);

        [$report] = Factory::run($importer, $next, apply: true);
        self::assertSame(1, $report->removed);
        self::assertSame(["ana@example.com\x1FA1", "ana@example.com\x1FB2"], array_keys($store->enrolments));
    }

    public function testNewestRowSuppliesAPersonsNamesSoReimportIsStable(): void
    {
        $store = new InMemoryStore();
        $importer = Factory::importer($store);
        $path = Csv::file([
            Csv::row(['course_code' => 'A1', 'first_name' => 'Old', 'source_updated_at' => '2026-02-01T08:00:00']),
            Csv::row(['course_code' => 'B2', 'first_name' => 'New', 'source_updated_at' => '2026-02-09T08:00:00']),
            Csv::row(['course_code' => 'C3', 'first_name' => 'Mid', 'source_updated_at' => '2026-02-05T08:00:00']),
        ]);
        Factory::run($importer, $path, apply: true);
        self::assertSame('New', $store->users['ana@example.com']->firstName);

        [$report] = Factory::run($importer, $path, apply: true);
        self::assertSame(3, $report->actions['unchanged']);
    }

    public function testApplyNeedsASchemaButPreviewDoesNot(): void
    {
        $store = new InMemoryStore(schema: false);
        [$report] = Factory::run(Factory::importer($store), Csv::file([Csv::row()]));
        self::assertSame(1, $report->actions['create']);

        $this->expectException(ImportException::class);
        $this->expectExceptionMessage('create-schema');
        Factory::run(Factory::importer($store), Csv::file([Csv::row()]), apply: true);
    }

    public function testHeaderOnlyFileIsRefusedInsteadOfRemovingEverything(): void
    {
        $store = new InMemoryStore();
        Factory::run(Factory::importer($store), Csv::file([Csv::row()]), apply: true);

        try {
            Factory::run(Factory::importer($store), Csv::file([]), apply: true);
            self::fail('expected an exception');
        } catch (ImportException $e) {
            self::assertStringContainsString('no data rows', $e->getMessage());
        }
        self::assertCount(1, $store->enrolments);
    }

    public function testConcurrentImportIsRefusedAndNothingChanges(): void
    {
        $store = new InMemoryStore();
        $store->locked = true;
        try {
            Factory::run(Factory::importer($store), Csv::file([Csv::row()]), apply: true);
            self::fail('expected an exception');
        } catch (ImportException $e) {
            self::assertSame(ImportException::CONCURRENT, $e->kind);
        }
        self::assertSame([], $store->enrolments);
    }
}
