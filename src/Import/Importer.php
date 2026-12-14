<?php

declare(strict_types=1);

namespace EnrolmentSync\Import;

use EnrolmentSync\Csv\CsvReader;
use EnrolmentSync\Store\EnrolmentStore;
use EnrolmentSync\Store\Lookup;
use EnrolmentSync\Store\NameWrite;
use EnrolmentSync\Store\StoredEnrolment;
use EnrolmentSync\Store\StoredUser;
use EnrolmentSync\Store\WritePlan;

/**
 * The one import core used by the CLI, the HTTP API and the MCP server.
 *
 * preview() and apply() run exactly the same classification; apply() also
 * writes, inside one transaction holding the import lock, so what it does
 * is what a preview taken at the same moment would have said.
 *
 * The file is streamed three times instead of being loaded into memory, so a
 * 200,000-row file fits in a 128 MB PHP memory limit:
 *
 *  1. index:    for every (email, course) note the first valid row, its role
 *               and source_updated_at, and whether rows disagree on role;
 *  2. names:    for every person pick the row whose names win (newest
 *               source_updated_at among rows that survive the in-file rules);
 *  3. classify: give every row its action and reason, comparing survivors
 *               with the database in chunks, and (apply) write the chunk.
 */
final class Importer
{
    public const CHUNK_SIZE = 1000;
    private const REMOVAL_SAMPLE = 50;

    private const ROLE_BITS = [Role::Student->value => 0, Role::Teacher->value => 1, Role::Assistant->value => 2];
    private const CONFLICT_BIT = 4;

    /** @var array<string, int> key => line of the first valid row */
    private array $firstLine = [];
    /** @var array<string, int> key => (source_updated_at << 3) | conflict bit | role bits of the first valid row */
    private array $firstMeta = [];
    /** @var array<string, int> email => line of the row that supplies the person's names */
    private array $nameLine = [];

    public function __construct(
        private readonly EnrolmentStore $store,
        private readonly RowValidator $validator,
    ) {
    }

    /**
     * Classify every row without changing anything.
     *
     * @param null|callable(RowResult): void $onRow
     */
    public function preview(string $path, ?callable $onRow = null, ?string $displayName = null): ImportReport
    {
        return $this->run($path, false, $onRow, $displayName);
    }

    /**
     * Classify every row and make the database match the file.
     *
     * @param null|callable(RowResult): void $onRow
     */
    public function apply(string $path, ?callable $onRow = null, ?string $displayName = null): ImportReport
    {
        return $this->run($path, true, $onRow, $displayName);
    }

    private function run(string $path, bool $apply, ?callable $onRow, ?string $displayName): ImportReport
    {
        $started = microtime(true);
        $reader = new CsvReader($path);
        $sha256 = @hash_file('sha256', $path);
        $report = new ImportReport($displayName ?? basename($path), is_string($sha256) ? $sha256 : '');

        $this->firstLine = $this->firstMeta = $this->nameLine = [];
        $this->indexFile($reader);
        $this->chooseNameRows($reader);

        $this->store->begin(readOnly: !$apply);
        try {
            if ($apply) {
                $this->store->acquireImportLock();
            }
            $hasSchema = $this->store->hasSchema();
            if ($apply && !$hasSchema) {
                throw new ImportException(
                    'The database has no enrolment tables yet. Run "php bin/sync create-schema" first.',
                    ImportException::SCHEMA,
                );
            }

            $this->classify($reader, $apply, $hasSchema, $report, $onRow);

            if ($report->rows === 0) {
                throw new ImportException(
                    'The file has a header but no data rows. Refusing to treat it as "remove every enrolment".',
                    ImportException::FILE,
                );
            }

            if ($hasSchema) {
                $removals = $this->store->findRemovals(self::REMOVAL_SAMPLE);
                $report->removals = $removals['count'];
                $report->removalSample = $removals['sample'];
            }

            if ($apply) {
                $report->removed = $this->store->deleteRemovals();
                $report->applied = true;
                $report->seconds = microtime(true) - $started;
                $this->store->recordRun($report->fileName, $report->sha256, $report->toArray());
                $this->store->commit();
            } else {
                $this->store->rollback();
            }
        } catch (\Throwable $e) {
            $this->store->rollback();
            throw $e;
        } finally {
            $this->firstLine = $this->firstMeta = $this->nameLine = [];
        }

        $report->seconds = microtime(true) - $started;
        return $report;
    }

    /** Pass 1: first occurrence and role agreement per (email, course). */
    private function indexFile(CsvReader $reader): void
    {
        foreach ($reader->rows() as $row) {
            $record = $this->validator->validate($row)->record;
            if ($record === null) {
                continue;
            }
            $key = $record->key();
            $roleBits = self::ROLE_BITS[$record->role->value];
            if (!isset($this->firstLine[$key])) {
                $this->firstLine[$key] = $record->line;
                $this->firstMeta[$key] = ($record->sourceUpdatedAt->getTimestamp() << 3) | $roleBits;
            } elseif (($this->firstMeta[$key] & 3) !== $roleBits) {
                $this->firstMeta[$key] |= self::CONFLICT_BIT;
            }
        }
    }

    /** Pass 2: which surviving row supplies each person's names. */
    private function chooseNameRows(CsvReader $reader): void
    {
        /** @var array<string, int> $bestTs */
        $bestTs = [];
        foreach ($reader->rows() as $row) {
            $record = $this->validator->validate($row)->record;
            if ($record === null || $this->inFileVerdict($record) !== null) {
                continue;
            }
            $ts = $record->sourceUpdatedAt->getTimestamp();
            // Newest wins; on a tie the earlier row wins, like everywhere else.
            if (!isset($bestTs[$record->email]) || $ts > $bestTs[$record->email]) {
                $bestTs[$record->email] = $ts;
                $this->nameLine[$record->email] = $record->line;
            }
        }
    }

    /**
     * The in-file rules from the brief, applied to a valid row. Null means the
     * row survives and is compared with the database.
     *
     * @return null|array{0: Action, 1: Reason, 2: string}
     */
    private function inFileVerdict(EnrolmentRecord $record): ?array
    {
        $key = $record->key();
        $meta = $this->firstMeta[$key];
        $firstLine = $this->firstLine[$key];
        if ($meta & self::CONFLICT_BIT) {
            return [Action::Conflict, Reason::RoleConflictInFile, sprintf(
                '%s appears in %s with different roles in this file; fix the source so there is one role',
                $record->email,
                $record->courseCode,
            )];
        }
        if ($firstLine === $record->line) {
            return null;
        }
        if ($record->sourceUpdatedAt->getTimestamp() < ($meta >> 3)) {
            return [Action::Skip, Reason::StaleSource, sprintf(
                'older than row %d for the same enrolment (source_updated_at %s); row %d is used',
                $firstLine,
                self::fmt($record->sourceUpdatedAt),
                $firstLine,
            )];
        }
        return [Action::Skip, Reason::DuplicateInFile, sprintf(
            'same email, course and role as row %d; the first occurrence is used',
            $firstLine,
        )];
    }

    /** Pass 3: classify every row, comparing survivors with the store in chunks. */
    private function classify(CsvReader $reader, bool $apply, bool $hasSchema, ImportReport $report, ?callable $onRow): void
    {
        /** @var list<array{0: \EnrolmentSync\Csv\CsvRow, 1: ValidationResult, 2: null|array{0: Action, 1: Reason, 2: string}}> $pending */
        $pending = [];
        $survivors = 0;
        $flush = function () use (&$pending, &$survivors, $apply, $hasSchema, $report, $onRow): void {
            $this->flushChunk($pending, $apply, $hasSchema, $report, $onRow);
            $pending = [];
            $survivors = 0;
        };

        foreach ($reader->rows() as $row) {
            $validation = $this->validator->validate($row);
            $verdict = null;
            if ($validation->record === null) {
                $verdict = [Action::Skip, $validation->reason, implode('; ', $validation->messages)];
            } else {
                $verdict = $this->inFileVerdict($validation->record);
                if ($verdict === null) {
                    $survivors++;
                }
            }
            $pending[] = [$row, $validation, $verdict];
            if ($survivors >= self::CHUNK_SIZE || count($pending) >= self::CHUNK_SIZE * 4) {
                $flush();
            }
        }
        $flush();
    }

    /**
     * @param list<array{0: \EnrolmentSync\Csv\CsvRow, 1: ValidationResult, 2: null|array{0: Action, 1: Reason, 2: string}}> $pending
     */
    private function flushChunk(array $pending, bool $apply, bool $hasSchema, ImportReport $report, ?callable $onRow): void
    {
        if ($pending === []) {
            return;
        }
        $lookupKeys = [];
        $fileKeys = [];
        foreach ($pending as [, $validation, $verdict]) {
            if ($validation->key !== null) {
                $fileKeys[] = explode("\x1F", $validation->key, 2);
            }
            if ($verdict === null && $validation->record !== null) {
                $lookupKeys[] = [$validation->record->email, $validation->record->courseCode];
            }
        }
        $lookup = ($hasSchema && $lookupKeys !== []) ? $this->store->lookup($lookupKeys) : new Lookup();

        $plans = [];
        $results = [];
        foreach ($pending as [$row, $validation, $verdict]) {
            $changes = [];
            if ($verdict === null) {
                $record = $validation->record;
                assert($record !== null);
                [$verdict, $changes, $plan] = $this->compareWithStore($record, $lookup);
                if ($plan !== null) {
                    $plans[] = $plan;
                }
            }
            [$action, $reason, $message] = $verdict;
            $results[] = new RowResult($row->line, $action, $reason, $message, $changes, $row->values);
        }

        if ($hasSchema) {
            if ($apply && $plans !== []) {
                $this->store->applyChunk($plans);
            }
            if ($fileKeys !== []) {
                $this->store->rememberFileKeys($fileKeys);
            }
        }

        foreach ($results as $result) {
            $report->count($result);
            if ($onRow !== null) {
                $onRow($result);
            }
        }
    }

    /**
     * @return array{0: array{0: Action, 1: Reason, 2: string}, 1: array<string, array{0: string|null, 1: string}>, 2: WritePlan|null}
     */
    private function compareWithStore(EnrolmentRecord $record, Lookup $lookup): array
    {
        $stored = $lookup->enrolments[$record->key()] ?? null;
        $user = $lookup->users[$record->email] ?? null;
        $isNameRow = ($this->nameLine[$record->email] ?? null) === $record->line;

        if ($stored !== null && $record->sourceUpdatedAt < $stored->sourceUpdatedAt) {
            return [[Action::Skip, Reason::StaleSource, sprintf(
                'the stored enrolment was updated at %s, after this row (%s); keeping the stored values',
                self::fmt($stored->sourceUpdatedAt),
                self::fmt($record->sourceUpdatedAt),
            )], [], null];
        }

        $changes = $this->nameChanges($record, $user, $isNameRow);
        $names = $isNameRow ? NameWrite::Upsert : NameWrite::InsertIfMissing;

        if ($stored === null) {
            $message = $user === null
                ? 'new person and new enrolment'
                : 'new enrolment for an existing person';
            if ($changes !== []) {
                $message .= '; also updates the person\'s ' . implode(' and ', array_map(
                    static fn (string $f): string => str_replace('_', ' ', $f),
                    array_keys($changes),
                ));
            }
            return [[Action::Create, Reason::Ok, $message], $changes, new WritePlan($record, $names, true)];
        }

        $changes += $this->enrolmentChanges($record, $stored);
        if ($changes === []) {
            return [[Action::Unchanged, Reason::Ok, 'matches the database'], [], null];
        }
        $enrolmentChanged = array_diff(array_keys($changes), ['first_name', 'last_name']) !== [];
        return [
            [Action::Update, Reason::Ok, 'changes ' . implode(', ', array_keys($changes))],
            $changes,
            new WritePlan($record, $names, $enrolmentChanged),
        ];
    }

    /** @return array<string, array{0: string|null, 1: string}> */
    private function nameChanges(EnrolmentRecord $record, ?StoredUser $user, bool $isNameRow): array
    {
        if (!$isNameRow || $user === null || $record->sourceUpdatedAt < $user->sourceUpdatedAt) {
            return [];
        }
        $changes = [];
        if ($user->firstName !== $record->firstName) {
            $changes['first_name'] = [$user->firstName, $record->firstName];
        }
        if ($user->lastName !== $record->lastName) {
            $changes['last_name'] = [$user->lastName, $record->lastName];
        }
        return $changes;
    }

    /** @return array<string, array{0: string|null, 1: string}> */
    private function enrolmentChanges(EnrolmentRecord $record, StoredEnrolment $stored): array
    {
        $pairs = [
            'role' => [$stored->role, $record->role->value],
            'starts_at' => [self::fmt($stored->startsAt), self::fmt($record->startsAt)],
            'ends_at' => [self::fmt($stored->endsAt), self::fmt($record->endsAt)],
            'status' => [$stored->status, $record->status->value],
            'source_updated_at' => [self::fmt($stored->sourceUpdatedAt), self::fmt($record->sourceUpdatedAt)],
        ];
        return array_filter($pairs, static fn (array $p): bool => $p[0] !== $p[1]);
    }

    public static function fmt(\DateTimeImmutable $time): string
    {
        return $time->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z');
    }
}
