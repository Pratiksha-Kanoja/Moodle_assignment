<?php

declare(strict_types=1);

namespace EnrolmentSync\Store;

/**
 * How a row affects the person (users table) it belongs to.
 */
enum NameWrite
{
    /** Create the person if missing; never touch an existing person's names. */
    case InsertIfMissing;
    /** This row is the file's authoritative source for the person's names. */
    case Upsert;
}
