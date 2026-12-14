<?php

declare(strict_types=1);

namespace EnrolmentSync\Import;

final class ImportReport
{
    /** @var array<string, int> */
    public array $actions = [];
    /** @var array<string, int> */
    public array $reasons = [];
    public int $rows = 0;
    public int $removals = 0;
    /** @var list<array{email: string, course_code: string, role: string}> */
    public array $removalSample = [];
    public int $removed = 0;
    public bool $applied = false;
    public float $seconds = 0.0;

    public function __construct(public readonly string $fileName, public readonly string $sha256)
    {
        foreach (Action::cases() as $action) {
            $this->actions[$action->value] = 0;
        }
        foreach (Reason::cases() as $reason) {
            $this->reasons[$reason->value] = 0;
        }
    }

    public function count(RowResult $result): void
    {
        $this->rows++;
        $this->actions[$result->action->value]++;
        $this->reasons[$result->reason->value]++;
    }

    public function rejected(): int
    {
        return $this->actions[Action::Skip->value] + $this->actions[Action::Conflict->value];
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'file' => $this->fileName,
            'sha256' => $this->sha256,
            'applied' => $this->applied,
            'rows' => $this->rows,
            'actions' => $this->actions,
            'reasons' => $this->reasons,
            'removals' => ['count' => $this->removals, 'sample' => $this->removalSample],
            'removed' => $this->removed,
            'seconds' => round($this->seconds, 3),
        ];
    }
}
