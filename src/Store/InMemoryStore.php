<?php

declare(strict_types=1);

namespace EnrolmentSync\Store;

use EnrolmentSync\Import\EnrolmentRecord;
use EnrolmentSync\Import\ImportException;

/**
 * A store with the same write rules as PostgresStore, held in arrays. Used by
 * unit tests so the import rules can be proven without a database.
 */
final class InMemoryStore implements EnrolmentStore
{
    /** @var array<string, StoredUser> */
    public array $users = [];
    /** @var array<string, StoredEnrolment> */
    public array $enrolments = [];
    /** @var list<array<string, mixed>> */
    public array $runs = [];
    public bool $locked = false;
    public int $writes = 0;

    /** @var array<string, true> */
    private array $fileKeys = [];
    /** @var null|array{0: array<string, StoredUser>, 1: array<string, StoredEnrolment>, 2: int} */
    private ?array $snapshot = null;

    public function __construct(public bool $schema = true)
    {
    }

    public function hasSchema(): bool
    {
        return $this->schema;
    }

    public function begin(bool $readOnly): void
    {
        $this->snapshot = [$this->users, $this->enrolments, count($this->runs)];
        $this->fileKeys = [];
    }

    public function commit(): void
    {
        $this->snapshot = null;
        $this->fileKeys = [];
    }

    public function rollback(): void
    {
        if ($this->snapshot !== null) {
            [$this->users, $this->enrolments, $runs] = $this->snapshot;
            $this->runs = array_slice($this->runs, 0, $runs);
        }
        $this->snapshot = null;
        $this->fileKeys = [];
    }

    public function acquireImportLock(): void
    {
        if ($this->locked) {
            throw new ImportException('Another import is running.', ImportException::CONCURRENT);
        }
    }

    public function lookup(array $keys): Lookup
    {
        $users = [];
        $enrolments = [];
        foreach ($keys as [$email, $course]) {
            if (isset($this->users[$email])) {
                $users[$email] = $this->users[$email];
            }
            $key = EnrolmentRecord::makeKey($email, $course);
            if (isset($this->enrolments[$key])) {
                $enrolments[$key] = $this->enrolments[$key];
            }
        }
        return new Lookup($users, $enrolments);
    }

    public function applyChunk(array $plans): void
    {
        foreach ($plans as $plan) {
            $r = $plan->record;
            $existing = $this->users[$r->email] ?? null;
            $newUser = new StoredUser($r->email, $r->firstName, $r->lastName, $r->sourceUpdatedAt);
            if ($existing === null) {
                $this->users[$r->email] = $newUser;
                $this->writes++;
            } elseif (
                $plan->names === NameWrite::Upsert
                && $existing->sourceUpdatedAt <= $r->sourceUpdatedAt
                && ($existing->firstName !== $r->firstName || $existing->lastName !== $r->lastName)
            ) {
                $this->users[$r->email] = $newUser;
                $this->writes++;
            }

            if (!$plan->writeEnrolment) {
                continue;
            }
            $key = $r->key();
            $stored = $this->enrolments[$key] ?? null;
            if ($stored !== null && $stored->sourceUpdatedAt > $r->sourceUpdatedAt) {
                continue; // never overwrite with older data
            }
            $this->enrolments[$key] = new StoredEnrolment(
                $r->email,
                $r->courseCode,
                $r->role->value,
                $r->startsAt,
                $r->endsAt,
                $r->status->value,
                $r->sourceUpdatedAt,
            );
            $this->writes++;
        }
    }

    public function rememberFileKeys(array $keys): void
    {
        foreach ($keys as [$email, $course]) {
            $this->fileKeys[EnrolmentRecord::makeKey($email, $course)] = true;
        }
    }

    public function findRemovals(int $sampleSize): array
    {
        $gone = array_diff_key($this->enrolments, $this->fileKeys);
        $sample = [];
        foreach (array_slice($gone, 0, $sampleSize) as $e) {
            $sample[] = ['email' => $e->email, 'course_code' => $e->courseCode, 'role' => $e->role];
        }
        return ['count' => count($gone), 'sample' => $sample];
    }

    public function deleteRemovals(): int
    {
        $gone = array_diff_key($this->enrolments, $this->fileKeys);
        $this->enrolments = array_diff_key($this->enrolments, $gone);
        $this->writes += count($gone);
        return count($gone);
    }

    public function recordRun(string $fileName, string $sha256, array $summary): void
    {
        $this->runs[] = ['file' => $fileName, 'sha256' => $sha256, 'summary' => $summary];
    }
}
