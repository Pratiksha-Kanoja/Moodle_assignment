<?php

declare(strict_types=1);

namespace EnrolmentSync\Import;

enum Role: string
{
    case Student = 'student';
    case Teacher = 'teacher';
    case Assistant = 'assistant';
}
