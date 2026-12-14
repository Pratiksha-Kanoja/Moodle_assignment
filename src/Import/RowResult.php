<?php

declare(strict_types=1);

namespace EnrolmentSync\Import;

/**
 * The verdict for one data row.
 */
final readonly class RowResult
{
    /**
     * @param array<string, array{0: string|null, 1: string}> $changes field => [stored, incoming]
     * @param array<string, string|null> $raw the row as it appeared in the file
     */
    public function __construct(
        public int $line,
        public Action $action,
        public Reason $reason,
        public string $message,
        public array $changes,
        public array $raw,
    ) {
    }

    /** The exact shape the CLI contract requires. */
    public function toContractArray(): array
    {
        return ['line' => $this->line, 'action' => $this->action->value, 'reason' => $this->reason->value];
    }

    /** Richer shape for the UI, API and MCP. */
    public function toArray(): array
    {
        return [
            'line' => $this->line,
            'action' => $this->action->value,
            'reason' => $this->reason->value,
            'message' => $this->message,
            'changes' => (object) $this->changes,
            'raw' => $this->raw,
        ];
    }
}
