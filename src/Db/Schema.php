<?php

declare(strict_types=1);

namespace EnrolmentSync\Db;

use EnrolmentSync\Import\ImportException;
use PDO;
use PDOException;

/**
 * Creates the schema. Idempotent: safe to run on every start-up.
 *
 * People and enrolments are separate tables because email identifies a
 * person and a person has many enrolments; names live on the person.
 */
final class Schema
{
    public const STATEMENTS = [
        <<<'SQL'
        CREATE TABLE IF NOT EXISTS users (
            id                bigint GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
            email             text        NOT NULL UNIQUE CHECK (email = lower(email)),
            first_name        text        NOT NULL,
            last_name         text        NOT NULL,
            source_updated_at timestamptz NOT NULL,
            created_at        timestamptz NOT NULL DEFAULT now(),
            updated_at        timestamptz NOT NULL DEFAULT now()
        )
        SQL,
        <<<'SQL'
        CREATE TABLE IF NOT EXISTS enrolments (
            id                bigint GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
            user_id           bigint      NOT NULL REFERENCES users (id) ON DELETE CASCADE,
            course_code       text        NOT NULL,
            role              text        NOT NULL CHECK (role IN ('student', 'teacher', 'assistant')),
            starts_at         timestamptz NOT NULL,
            ends_at           timestamptz NOT NULL,
            status            text        NOT NULL CHECK (status IN ('active', 'suspended')),
            source_updated_at timestamptz NOT NULL,
            created_at        timestamptz NOT NULL DEFAULT now(),
            updated_at        timestamptz NOT NULL DEFAULT now(),
            UNIQUE (user_id, course_code),
            CHECK (ends_at >= starts_at)
        )
        SQL,
        'CREATE INDEX IF NOT EXISTS enrolments_course_idx ON enrolments (course_code)',
        <<<'SQL'
        CREATE TABLE IF NOT EXISTS import_runs (
            id          bigint GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
            file_name   text        NOT NULL,
            file_sha256 text        NOT NULL,
            summary     jsonb       NOT NULL,
            applied_at  timestamptz NOT NULL DEFAULT now()
        )
        SQL,
    ];

    public static function create(PDO $pdo): void
    {
        try {
            $pdo->beginTransaction();
            // Serialise concurrent create-schema runs (e.g. two containers starting).
            $pdo->exec('SELECT pg_advisory_xact_lock(7301)');
            foreach (self::STATEMENTS as $sql) {
                $pdo->exec($sql);
            }
            $pdo->commit();
        } catch (PDOException $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw new ImportException('Could not create the schema: ' . $e->getMessage(), ImportException::DATABASE, $e);
        }
    }
}
