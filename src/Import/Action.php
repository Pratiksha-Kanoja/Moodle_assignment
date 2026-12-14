<?php

declare(strict_types=1);

namespace EnrolmentSync\Import;

/**
 * What an import will do (preview) or did (apply) with one data row.
 */
enum Action: string
{
    case Create = 'create';
    case Update = 'update';
    case Unchanged = 'unchanged';
    case Skip = 'skip';
    case Conflict = 'conflict';

    /** Rows that need fixing at the source and belong in rejects.csv. */
    public function isRejected(): bool
    {
        return $this === self::Skip || $this === self::Conflict;
    }
}
