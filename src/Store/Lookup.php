<?php

declare(strict_types=1);

namespace EnrolmentSync\Store;

final readonly class Lookup
{
    /**
     * @param array<string, StoredUser> $users keyed by email
     * @param array<string, StoredEnrolment> $enrolments keyed by EnrolmentRecord::makeKey()
     */
    public function __construct(public array $users = [], public array $enrolments = [])
    {
    }
}
