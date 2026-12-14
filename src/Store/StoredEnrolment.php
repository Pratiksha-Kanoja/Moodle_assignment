<?php

declare(strict_types=1);

namespace EnrolmentSync\Store;

final readonly class StoredEnrolment
{
    public function __construct(
        public string $email,
        public string $courseCode,
        public string $role,
        public \DateTimeImmutable $startsAt,
        public \DateTimeImmutable $endsAt,
        public string $status,
        public \DateTimeImmutable $sourceUpdatedAt,
    ) {
    }
}
