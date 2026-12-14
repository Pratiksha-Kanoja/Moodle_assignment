<?php

declare(strict_types=1);

namespace EnrolmentSync\Tests\Unit;

use EnrolmentSync\Import\LocalDateTimeParser;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class LocalDateTimeParserTest extends TestCase
{
    private LocalDateTimeParser $parser;

    protected function setUp(): void
    {
        $this->parser = new LocalDateTimeParser(new \DateTimeZone('Pacific/Auckland'));
    }

    /** @return iterable<string, array{string, string}> */
    public static function valid(): iterable
    {
        // March: NZ daylight time, UTC+13.
        yield 'summer (NZDT +13)' => ['2026-03-11T09:00:00', '2026-03-10T20:00:00Z'];
        // July: NZ standard time, UTC+12.
        yield 'winter (NZST +12)' => ['2026-07-11T09:00:00', '2026-07-10T21:00:00Z'];
        yield 'space separator' => ['2026-07-11 09:00:00', '2026-07-10T21:00:00Z'];
        yield 'no seconds' => ['2026-07-11T09:00', '2026-07-10T21:00:00Z'];
        yield 'fractional seconds' => ['2026-07-11T09:00:00.250', '2026-07-10T21:00:00Z'];
        yield 'date only is local midnight' => ['2026-07-11', '2026-07-10T12:00:00Z'];
        yield 'explicit Z honoured' => ['2026-07-11T09:00:00Z', '2026-07-11T09:00:00Z'];
        yield 'explicit offset honoured' => ['2026-07-11T09:00:00+02:00', '2026-07-11T07:00:00Z'];
        // 2026-04-05 03:00 NZDT -> clocks go back to 02:00; 02:30 happens twice.
        yield 'ambiguous fall-back time takes the first (NZDT)' => ['2026-04-05T02:30:00', '2026-04-04T13:30:00Z'];
    }

    #[DataProvider('valid')]
    public function testConvertsLocalTimeToUtc(string $input, string $expectedUtc): void
    {
        $result = $this->parser->parse($input);
        self::assertInstanceOf(\DateTimeImmutable::class, $result, is_string($result) ? $result : '');
        self::assertSame($expectedUtc, $result->format('Y-m-d\TH:i:s\Z'));
        self::assertSame('UTC', $result->getTimezone()->getName());
    }

    /** @return iterable<string, array{string}> */
    public static function invalid(): iterable
    {
        yield 'month 13' => ['2026-13-01T09:00:00'];
        yield 'Feb 30' => ['2026-02-30T09:00:00'];
        yield 'hour 24' => ['2026-03-01T24:00:00'];
        yield 'slashes are ambiguous' => ['03/11/2026'];
        yield 'words' => ['next tuesday'];
        yield 'empty-ish' => ['T09:00'];
        // 2026-09-27 02:00 NZST -> clocks jump to 03:00; 02:30 never happens.
        yield 'skipped by spring-forward' => ['2026-09-27T02:30:00'];
    }

    #[DataProvider('invalid')]
    public function testRejectsInvalidValues(string $input): void
    {
        self::assertIsString($this->parser->parse($input));
    }
}
