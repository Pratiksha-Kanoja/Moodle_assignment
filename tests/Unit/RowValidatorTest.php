<?php

declare(strict_types=1);

namespace EnrolmentSync\Tests\Unit;

use EnrolmentSync\Csv\CsvRow;
use EnrolmentSync\Import\Reason;
use EnrolmentSync\Import\RowValidator;
use EnrolmentSync\Tests\Support\Factory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class RowValidatorTest extends TestCase
{
    private RowValidator $validator;

    protected function setUp(): void
    {
        $this->validator = Factory::validator();
    }

    /** @param array<string, string|null> $overrides */
    private static function row(array $overrides = [], bool $extra = false): CsvRow
    {
        return new CsvRow(1, array_merge([
            'email' => 'ana@example.com',
            'first_name' => 'Ana',
            'last_name' => 'Lee',
            'course_code' => 'cs101',
            'role' => 'Student',
            'starts_at' => '2026-03-01T09:00:00',
            'ends_at' => '2026-11-01T17:00:00',
            'status' => ' ACTIVE ',
            'source_updated_at' => '2026-02-01T08:00:00',
        ], $overrides), 9, 9, $extra);
    }

    public function testValidRowIsNormalised(): void
    {
        $result = $this->validator->validate(self::row(['email' => ' Ana@Example.com ']));
        self::assertTrue($result->isValid());
        $r = $result->record;
        self::assertSame('ana@example.com', $r->email);
        self::assertSame('CS101', $r->courseCode);
        self::assertSame('student', $r->role->value);
        self::assertSame('active', $r->status->value);
        self::assertSame('2026-02-28T20:00:00Z', $r->startsAt->format('Y-m-d\TH:i:s\Z'));
    }

    /** @return iterable<string, array{array<string, string|null>, Reason}> */
    public static function invalidRows(): iterable
    {
        yield 'two @' => [['email' => 'john@example.com@example.com'], Reason::InvalidEmail];
        yield 'no domain dot' => [['email' => 'john@localhost'], Reason::InvalidEmail];
        yield 'spaces inside' => [['email' => 'jo hn@example.com'], Reason::InvalidEmail];
        yield 'empty last name' => [['last_name' => ''], Reason::MissingField];
        yield 'whitespace-only first name' => [['first_name' => "  \t"], Reason::MissingField];
        yield 'field absent (short row)' => [['status' => null], Reason::MissingField];
        yield 'unknown role' => [['role' => 'lecturer'], Reason::MissingField];
        yield 'unknown status' => [['status' => 'deleted'], Reason::MissingField];
        yield 'bad start date' => [['starts_at' => '2026-02-30T09:00:00'], Reason::BadDate];
        yield 'bad source date' => [['source_updated_at' => 'yesterday'], Reason::BadDate];
        yield 'ends before start' => [['ends_at' => '2026-01-01T09:00:00'], Reason::EndsBeforeStart];
    }

    /** @param array<string, string|null> $overrides */
    #[DataProvider('invalidRows')]
    public function testInvalidRowsGetTheRightReason(array $overrides, Reason $expected): void
    {
        $result = $this->validator->validate(self::row($overrides));
        self::assertFalse($result->isValid());
        self::assertSame($expected, $result->reason);
        self::assertNotEmpty($result->messages);
    }

    public function testEndsEqualToStartIsAllowed(): void
    {
        $result = $this->validator->validate(self::row(['ends_at' => '2026-03-01T09:00:00']));
        self::assertTrue($result->isValid());
    }

    public function testAllProblemsAreReportedButTheFirstReasonWins(): void
    {
        $result = $this->validator->validate(self::row(['email' => 'bad', 'last_name' => '', 'starts_at' => 'x']));
        self::assertSame(Reason::MissingField, $result->reason);
        self::assertCount(3, $result->messages);
    }

    public function testRowWithUnexpectedExtraValuesIsRejected(): void
    {
        $result = $this->validator->validate(self::row([], extra: true));
        self::assertSame(Reason::MissingField, $result->reason);
        self::assertStringContainsString('unquoted delimiter', $result->messages[0]);
    }

    public function testInvalidRowKeepsItsKeyWhenEmailAndCourseAreUsable(): void
    {
        $result = $this->validator->validate(self::row(['starts_at' => 'nope']));
        self::assertSame("ana@example.com\x1FCS101", $result->key);
        self::assertNull($this->validator->validate(self::row(['email' => 'nope']))->key);
    }
}
