<?php

declare(strict_types=1);

namespace EnrolmentSync\Import;

/**
 * A validated, normalised enrolment row. All timestamps are UTC.
 */
final readonly class EnrolmentRecord
{
    public function __construct(
        public int $line,
        public string $email,
        public string $firstName,
        public string $lastName,
        public string $courseCode,
        public Role $role,
        public \DateTimeImmutable $startsAt,
        public \DateTimeImmutable $endsAt,
        public Status $status,
        public \DateTimeImmutable $sourceUpdatedAt,
    ) {
    }

    /** Identity of an enrolment: one person in one course. */
    public function key(): string
    {
        return self::makeKey($this->email, $this->courseCode);
    }

    public static function makeKey(string $email, string $courseCode): string
    {
        return $email . "\x1F" . $courseCode;
    }
}
