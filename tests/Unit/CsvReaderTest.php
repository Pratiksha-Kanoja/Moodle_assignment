<?php

declare(strict_types=1);

namespace EnrolmentSync\Tests\Unit;

use EnrolmentSync\Csv\CsvReader;
use EnrolmentSync\Csv\CsvRow;
use EnrolmentSync\Import\ImportException;
use EnrolmentSync\Tests\Support\Csv;
use PHPUnit\Framework\TestCase;

final class CsvReaderTest extends TestCase
{
    protected function tearDown(): void
    {
        Csv::cleanup();
    }

    /** @return list<CsvRow> */
    private static function read(string $path): array
    {
        return iterator_to_array((new CsvReader($path))->rows(), false);
    }

    public function testReadsBomSemicolonsCrlfAndReorderedMixedCaseHeaders(): void
    {
        $path = Csv::raw("\xEF\xBB\xBFStatus;Email;First Name;Last-Name;COURSE_CODE;role;starts_at;ends_at;source_updated_at\r\n"
            . "active;a@b.nz;Ana;Lee;CS101;student;2026-03-01T09:00:00;2026-11-01T17:00:00;2026-02-01T08:00:00\r\n");
        $rows = self::read($path);
        self::assertCount(1, $rows);
        self::assertSame('a@b.nz', $rows[0]->get('email'));
        self::assertSame('active', $rows[0]->get('status'));
        self::assertSame('Lee', $rows[0]->get('last_name'));
    }

    public function testBlankLinesAreNotDataRows(): void
    {
        $path = Csv::raw(Csv::HEADER . "\n" . Csv::row() . "\n\n\n" . Csv::row(['email' => 'b@b.nz']) . "\n\n");
        self::assertSame([1, 2], array_map(static fn (CsvRow $r): int => $r->line, self::read($path)));
    }

    public function testQuotedMultilineValuesStayInOneRow(): void
    {
        $path = Csv::raw(Csv::HEADER . ",notes\n" . Csv::row() . ",\"line one\nline, two\"\n" . Csv::row(['email' => 'b@b.nz']) . ",\n");
        $rows = self::read($path);
        self::assertCount(2, $rows);
        self::assertSame(2, $rows[1]->line);
        self::assertSame("line one\nline, two", $rows[0]->get('notes'));
    }

    public function testWindows1252IsConvertedToUtf8(): void
    {
        $path = Csv::raw(Csv::HEADER . "\n" . Csv::row(['first_name' => "Zo\xEB"]) . "\n");
        self::assertSame('Zoë', self::read($path)[0]->get('first_name'));
    }

    public function testShortAndLongRowsAreFlagged(): void
    {
        $path = Csv::raw(Csv::HEADER . "\na@b.nz,Ana\n" . Csv::row() . ",unexpected\n" . Csv::row() . ",\n");
        [$short, $long, $trailingEmpty] = self::read($path);
        self::assertNull($short->get('status'));
        self::assertTrue($long->hasExtraValues);
        self::assertFalse($trailingEmpty->hasExtraValues);
    }

    public function testMissingRequiredColumnsFailTheWholeFile(): void
    {
        $this->expectException(ImportException::class);
        $this->expectExceptionMessage('missing required column(s): role');
        self::read(Csv::raw("email,first_name,last_name,course_code,starts_at,ends_at,status,source_updated_at\n"));
    }

    public function testEmptyFileFails(): void
    {
        $this->expectExceptionMessage('empty');
        self::read(Csv::raw(''));
    }

    public function testMissingFileFails(): void
    {
        $this->expectExceptionMessage('File not found');
        self::read('/no/such/file.csv');
    }

    public function testDirectoryFails(): void
    {
        $this->expectExceptionMessage('directory');
        self::read(sys_get_temp_dir());
    }

    public function testUtf16IsRefusedWithAHelpfulMessage(): void
    {
        $this->expectExceptionMessage('UTF-16');
        self::read(Csv::raw("\xFF\xFEe\0m\0"));
    }
}
