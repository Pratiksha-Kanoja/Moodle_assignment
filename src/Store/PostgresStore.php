<?php

declare(strict_types=1);

namespace EnrolmentSync\Store;

use EnrolmentSync\Import\EnrolmentRecord;
use EnrolmentSync\Import\ImportException;
use PDO;
use PDOException;

/**
 * PostgreSQL persistence. The rules that protect data are enforced in SQL
 * (not only in PHP) so they hold even against a concurrent writer:
 *  - an enrolment or name is only overwritten by data whose source_updated_at
 *    is the same or newer (ON CONFLICT ... DO UPDATE ... WHERE);
 *  - rows are only written when something actually differs, so re-importing
 *    a file performs no writes;
 *  - one import applies at a time (transaction-scoped advisory lock).
 */
final class PostgresStore implements EnrolmentStore
{
    /** Arbitrary constant identifying the import lock. */
    public const LOCK_ID = 7_301_2027;

    private ?bool $schema = null;

    public function __construct(private readonly PDO $pdo)
    {
    }

    public function hasSchema(): bool
    {
        return $this->schema ??= (bool) $this->query(
            "SELECT to_regclass('public.enrolments') IS NOT NULL AND to_regclass('public.users') IS NOT NULL",
        )->fetchColumn();
    }

    public function begin(bool $readOnly): void
    {
        $this->guard(function () use ($readOnly): void {
            // Session-level temp table, created outside the transaction so the
            // preview transaction itself can be READ ONLY.
            $this->pdo->exec('CREATE TEMP TABLE IF NOT EXISTS import_file_keys (email text NOT NULL, course_code text NOT NULL)');
            $this->pdo->exec('CREATE INDEX IF NOT EXISTS import_file_keys_idx ON import_file_keys (email, course_code)');
            $this->pdo->exec('TRUNCATE import_file_keys');
            $this->pdo->beginTransaction();
            if ($readOnly) {
                $this->pdo->exec('SET TRANSACTION READ ONLY');
            }
        });
    }

    public function commit(): void
    {
        $this->guard(fn () => $this->pdo->commit());
    }

    public function rollback(): void
    {
        if ($this->pdo->inTransaction()) {
            try {
                $this->pdo->rollBack();
            } catch (PDOException) {
                // The connection is already broken; nothing was committed.
            }
        }
    }

    public function acquireImportLock(): void
    {
        $locked = (bool) $this->query('SELECT pg_try_advisory_xact_lock(' . self::LOCK_ID . ')')->fetchColumn();
        if (!$locked) {
            throw new ImportException(
                'Another import is being applied right now. Nothing was changed; try again when it has finished.',
                ImportException::CONCURRENT,
            );
        }
    }

    public function lookup(array $keys): Lookup
    {
        $values = [];
        $params = [];
        foreach ($keys as [$email, $course]) {
            $values[] = '(?::text, ?::text)';
            $params[] = $email;
            $params[] = $course;
        }
        $sql = 'SELECT k.email, k.course, u.first_name, u.last_name, u.source_updated_at AS user_ts,
                       e.role, e.starts_at, e.ends_at, e.status, e.source_updated_at AS enrolment_ts
                  FROM (VALUES ' . implode(',', $values) . ') AS k(email, course)
                  JOIN users u ON u.email = k.email
             LEFT JOIN enrolments e ON e.user_id = u.id AND e.course_code = k.course';

        $users = [];
        $enrolments = [];
        foreach ($this->query($sql, $params) as $row) {
            $users[$row['email']] ??= new StoredUser(
                $row['email'],
                $row['first_name'],
                $row['last_name'],
                self::time($row['user_ts']),
            );
            if ($row['role'] !== null) {
                $enrolments[EnrolmentRecord::makeKey($row['email'], $row['course'])] = new StoredEnrolment(
                    $row['email'],
                    $row['course'],
                    $row['role'],
                    self::time($row['starts_at']),
                    self::time($row['ends_at']),
                    $row['status'],
                    self::time($row['enrolment_ts']),
                );
            }
        }
        return new Lookup($users, $enrolments);
    }

    public function applyChunk(array $plans): void
    {
        /** @var array<string, WritePlan> $insertOnly */
        $insertOnly = [];
        /** @var array<string, WritePlan> $upserts */
        $upserts = [];
        $enrolments = [];
        foreach ($plans as $plan) {
            $email = $plan->record->email;
            if ($plan->names === NameWrite::Upsert) {
                $upserts[$email] = $plan;
            } else {
                $insertOnly[$email] ??= $plan;
            }
            if ($plan->writeEnrolment) {
                $enrolments[] = $plan->record;
            }
        }
        $insertOnly = array_diff_key($insertOnly, $upserts);

        if ($insertOnly !== []) {
            $this->writeUsers($insertOnly, 'ON CONFLICT (email) DO NOTHING');
        }
        if ($upserts !== []) {
            $this->writeUsers($upserts, 'ON CONFLICT (email) DO UPDATE
                SET first_name = EXCLUDED.first_name,
                    last_name = EXCLUDED.last_name,
                    source_updated_at = EXCLUDED.source_updated_at,
                    updated_at = now()
              WHERE users.source_updated_at <= EXCLUDED.source_updated_at
                AND (users.first_name, users.last_name) IS DISTINCT FROM (EXCLUDED.first_name, EXCLUDED.last_name)');
        }
        if ($enrolments !== []) {
            $this->writeEnrolments($enrolments);
        }
    }

    /** @param array<string, WritePlan> $plans */
    private function writeUsers(array $plans, string $onConflict): void
    {
        $values = [];
        $params = [];
        foreach ($plans as $plan) {
            $r = $plan->record;
            $values[] = '(?, ?, ?, ?::timestamptz)';
            array_push($params, $r->email, $r->firstName, $r->lastName, self::iso($r->sourceUpdatedAt));
        }
        $this->query(
            'INSERT INTO users (email, first_name, last_name, source_updated_at) VALUES '
            . implode(',', $values) . ' ' . $onConflict,
            $params,
        );
    }

    /** @param list<EnrolmentRecord> $records */
    private function writeEnrolments(array $records): void
    {
        $values = [];
        $params = [];
        foreach ($records as $r) {
            $values[] = '(?::text, ?::text, ?::text, ?::timestamptz, ?::timestamptz, ?::text, ?::timestamptz)';
            array_push(
                $params,
                $r->email,
                $r->courseCode,
                $r->role->value,
                self::iso($r->startsAt),
                self::iso($r->endsAt),
                $r->status->value,
                self::iso($r->sourceUpdatedAt),
            );
        }
        $this->query(
            'INSERT INTO enrolments (user_id, course_code, role, starts_at, ends_at, status, source_updated_at)
             SELECT u.id, v.course, v.role, v.starts_at, v.ends_at, v.status, v.ts
               FROM (VALUES ' . implode(',', $values) . ') AS v(email, course, role, starts_at, ends_at, status, ts)
               JOIN users u ON u.email = v.email
             ON CONFLICT (user_id, course_code) DO UPDATE
                SET role = EXCLUDED.role,
                    starts_at = EXCLUDED.starts_at,
                    ends_at = EXCLUDED.ends_at,
                    status = EXCLUDED.status,
                    source_updated_at = EXCLUDED.source_updated_at,
                    updated_at = now()
              WHERE enrolments.source_updated_at <= EXCLUDED.source_updated_at
                AND (enrolments.role, enrolments.starts_at, enrolments.ends_at, enrolments.status, enrolments.source_updated_at)
                    IS DISTINCT FROM
                    (EXCLUDED.role, EXCLUDED.starts_at, EXCLUDED.ends_at, EXCLUDED.status, EXCLUDED.source_updated_at)',
            $params,
        );
    }

    public function rememberFileKeys(array $keys): void
    {
        foreach (array_chunk($keys, 5000) as $chunk) {
            $values = [];
            $params = [];
            foreach ($chunk as [$email, $course]) {
                $values[] = '(?, ?)';
                $params[] = $email;
                $params[] = $course;
            }
            $this->query('INSERT INTO import_file_keys (email, course_code) VALUES ' . implode(',', $values), $params);
        }
    }

    public function findRemovals(int $sampleSize): array
    {
        $from = 'FROM enrolments e JOIN users u ON u.id = e.user_id
                 WHERE NOT EXISTS (SELECT 1 FROM import_file_keys k WHERE k.email = u.email AND k.course_code = e.course_code)';
        $count = (int) $this->query("SELECT count(*) {$from}")->fetchColumn();
        $sample = $this->query(
            "SELECT u.email, e.course_code, e.role {$from} ORDER BY u.email, e.course_code LIMIT " . max(0, $sampleSize),
        )->fetchAll(PDO::FETCH_ASSOC);
        return ['count' => $count, 'sample' => $sample];
    }

    public function deleteRemovals(): int
    {
        return $this->query(
            'DELETE FROM enrolments e USING users u
              WHERE u.id = e.user_id
                AND NOT EXISTS (SELECT 1 FROM import_file_keys k WHERE k.email = u.email AND k.course_code = e.course_code)',
        )->rowCount();
    }

    public function recordRun(string $fileName, string $sha256, array $summary): void
    {
        $this->query(
            'INSERT INTO import_runs (file_name, file_sha256, summary) VALUES (?, ?, ?::jsonb)',
            [$fileName, $sha256, json_encode($summary, JSON_THROW_ON_ERROR)],
        );
    }

    /** @param list<mixed> $params */
    private function query(string $sql, array $params = []): \PDOStatement
    {
        return $this->guard(function () use ($sql, $params): \PDOStatement {
            $statement = $this->pdo->prepare($sql);
            $statement->execute($params);
            return $statement;
        });
    }

    /**
     * @template T
     * @param callable(): T $fn
     * @return T
     */
    private function guard(callable $fn): mixed
    {
        try {
            return $fn();
        } catch (PDOException $e) {
            throw new ImportException('Database error: ' . $e->getMessage(), ImportException::DATABASE, $e);
        }
    }

    private static function iso(\DateTimeImmutable $time): string
    {
        return $time->format('Y-m-d\TH:i:s.uP');
    }

    private static function time(string $value): \DateTimeImmutable
    {
        return (new \DateTimeImmutable($value))->setTimezone(new \DateTimeZone('UTC'));
    }
}
