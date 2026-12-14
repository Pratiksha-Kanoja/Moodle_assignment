<?php

declare(strict_types=1);

namespace EnrolmentSync\Store;

use EnrolmentSync\Import\EnrolmentRecord;

final readonly class WritePlan
{
    public function __construct(
        public EnrolmentRecord $record,
        public NameWrite $names,
        public bool $writeEnrolment,
    ) {
    }
}
