<?php

declare(strict_types=1);

namespace EnrolmentSync\Tests\Support;

use EnrolmentSync\Import\Importer;
use EnrolmentSync\Import\ImportReport;
use EnrolmentSync\Import\LocalDateTimeParser;
use EnrolmentSync\Import\RowResult;
use EnrolmentSync\Import\RowValidator;
use EnrolmentSync\Store\EnrolmentStore;

final class Factory
{
    public static function validator(): RowValidator
    {
        return new RowValidator(new LocalDateTimeParser(new \DateTimeZone('Pacific/Auckland')));
    }

    public static function importer(EnrolmentStore $store): Importer
    {
        return new Importer($store, self::validator());
    }

    /**
     * @return array{0: ImportReport, 1: list<RowResult>}
     */
    public static function run(Importer $importer, string $path, bool $apply = false): array
    {
        $rows = [];
        $collect = static function (RowResult $r) use (&$rows): void {
            $rows[] = $r;
        };
        $report = $apply ? $importer->apply($path, $collect) : $importer->preview($path, $collect);
        return [$report, $rows];
    }

    /**
     * "line:action:reason" strings, easy to compare in assertions.
     *
     * @param list<RowResult> $rows
     * @return list<string>
     */
    public static function verdicts(array $rows): array
    {
        return array_map(static fn (RowResult $r): string => "{$r->line}:{$r->action->value}:{$r->reason->value}", $rows);
    }
}
