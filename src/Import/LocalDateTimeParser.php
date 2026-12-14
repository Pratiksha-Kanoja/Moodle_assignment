<?php

declare(strict_types=1);

namespace EnrolmentSync\Import;

/**
 * Parses ISO-8601 timestamps written in the institution's local time and
 * converts them to UTC.
 *
 * Accepted: "2026-03-11T09:00:00", "2026-03-11 09:00:00", "2026-03-11T09:00",
 * fractional seconds, and a bare date "2026-03-11" (midnight local time).
 * If a value does carry an explicit offset ("Z", "+13:00") the offset is
 * honoured rather than ignored. Anything else, including ambiguous formats
 * like "03/11/2026", is rejected.
 *
 * Daylight saving: a local time that does not exist (the hour skipped when
 * clocks go forward) is rejected; a local time that happens twice (when
 * clocks go back) resolves to the first occurrence (daylight time).
 */
final class LocalDateTimeParser
{
    private const PATTERN = '/^(\d{4})-(\d{2})-(\d{2})(?:[T ](\d{2}):(\d{2})(?::(\d{2})(?:[.,](\d{1,9}))?)?)?'
        . '\s*(Z|[+\-]\d{2}:?\d{2})?$/i';

    private readonly \DateTimeZone $utc;

    public function __construct(private readonly \DateTimeZone $localZone)
    {
        $this->utc = new \DateTimeZone('UTC');
    }

    /**
     * @return \DateTimeImmutable|string the UTC instant, or a description of why the value is invalid
     */
    public function parse(string $value): \DateTimeImmutable|string
    {
        $value = trim($value);
        if (!preg_match(self::PATTERN, $value, $m)) {
            return "\"{$value}\" is not an ISO-8601 date-time (expected YYYY-MM-DDTHH:MM:SS)";
        }
        [$year, $month, $day] = [(int) $m[1], (int) $m[2], (int) $m[3]];
        $hour = (int) ($m[4] ?? 0);
        $minute = (int) ($m[5] ?? 0);
        $second = (int) (($m[6] ?? '') === '' ? 0 : $m[6]);
        $fraction = $m[7] ?? '';
        $offset = $m[8] ?? '';

        if (!checkdate($month, $day, $year)) {
            return "\"{$value}\" is not a real calendar date";
        }
        if ($year < 1900 || $year > 2199) {
            return "\"{$value}\" has an implausible year";
        }
        if ($hour > 23 || $minute > 59 || $second > 59) {
            return "\"{$value}\" has an invalid time of day";
        }

        $micro = $fraction === '' ? 0 : (int) substr(str_pad($fraction, 6, '0'), 0, 6);
        $zone = $offset === '' ? $this->localZone : new \DateTimeZone(strtoupper($offset) === 'Z' ? 'UTC' : $offset);

        $local = (new \DateTimeImmutable('now', $zone))
            ->setDate($year, $month, $day)
            ->setTime($hour, $minute, $second, $micro);

        if ($offset === '') {
            $wall = sprintf('%04d-%02d-%02d %02d:%02d:%02d', $year, $month, $day, $hour, $minute, $second);
            if ($local->format('Y-m-d H:i:s') !== $wall) {
                return "\"{$value}\" does not exist in {$this->localZone->getName()} (skipped by a daylight saving change)";
            }
            // PHP picks the later of two instants for a repeated wall time; an
            // earlier instant with the same wall time means the value is
            // ambiguous, and we take the first occurrence.
            foreach ([3600, 1800] as $shift) {
                $earlier = $local->setTimestamp($local->getTimestamp() - $shift);
                if ($earlier->format('Y-m-d H:i:s') === $wall) {
                    $local = $earlier;
                    break;
                }
            }
        }

        return $local->setTimezone($this->utc);
    }
}
