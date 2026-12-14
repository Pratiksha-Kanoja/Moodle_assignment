<?php

declare(strict_types=1);

namespace EnrolmentSync\Import;

enum Status: string
{
    case Active = 'active';
    case Suspended = 'suspended';
}
