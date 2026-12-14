<?php

declare(strict_types=1);

namespace EnrolmentSync\Store;

use EnrolmentSync\Import\ImportException;

/**
 * Persistence boundary of the import core. PostgresStore is the real one;
 * InMemoryStore lets the import rules be tested without a database.
 *
 * The importer calls these in one unit of work:
 * begin -> [acquireImportLock] -> (lookup/applyChunk/rememberFileKeys)* ->
 * findRemovals -> [deleteRemovals, recordRun] -> commit | rollback
 */
interface EnrolmentStore
{
    public function hasSchema(): bool;

    /** @param bool $readOnly true for previews: the database must not change */
    public function begin(bool $readOnly): void;

    public function commit(): void;

    public function rollback(): void;

    /** @throws ImportException with kind CONCURRENT when another import holds the lock */
    public function acquireImportLock(): void;

    /** @param list<array{0: string, 1: string}> $keys [email, course_code] pairs */
    public function lookup(array $keys): Lookup;

    /** @param list<WritePlan> $plans */
    public function applyChunk(array $plans): void;

    /**
     * Every enrolment key the file mentions (valid or not), so enrolments
     * the file no longer contains can be found.
     *
     * @param list<array{0: string, 1: string}> $keys
     */
    public function rememberFileKeys(array $keys): void;

    /**
     * Stored enrolments the file does not mention.
     *
     * @return array{count: int, sample: list<array{email: string, course_code: string, role: string}>}
     */
    public function findRemovals(int $sampleSize): array;

    /** @return int number of enrolments deleted */
    public function deleteRemovals(): int;

    /** @param array<string, mixed> $summary */
    public function recordRun(string $fileName, string $sha256, array $summary): void;
}
