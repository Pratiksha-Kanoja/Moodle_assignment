<?php

declare(strict_types=1);

namespace EnrolmentSync\Store;

final readonly class StoredUser
{
    public function __construct(
        public string $email,
        public string $firstName,
        public string $lastName,
        public \DateTimeImmutable $sourceUpdatedAt,
    ) {
    }
}
