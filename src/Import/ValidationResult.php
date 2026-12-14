<?php

declare(strict_types=1);

namespace EnrolmentSync\Import;

final readonly class ValidationResult
{
    /** @param list<string> $messages */
    private function __construct(
        public ?EnrolmentRecord $record,
        public ?Reason $reason,
        public array $messages,
        public ?string $key,
    ) {
    }

    public static function valid(EnrolmentRecord $record): self
    {
        return new self($record, null, [], $record->key());
    }

    /** @param list<string> $messages */
    public static function invalid(Reason $reason, array $messages, ?string $key): self
    {
        return new self(null, $reason, $messages, $key);
    }

    public function isValid(): bool
    {
        return $this->record !== null;
    }
}
