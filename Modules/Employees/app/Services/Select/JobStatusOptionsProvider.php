<?php

namespace Modules\Employees\Services\Select;

use App\Services\Select\SelectProvider;
use Modules\Employees\Enums\JobStatus;

final class JobStatusOptionsProvider implements SelectProvider
{
    public function allows(array $permissions): bool
    {
        return array_intersect($permissions, ['employees.jobs.index', 'employees.jobs.show', 'employees.jobs.update']) !== [];
    }

    public function options(): array
    {
        return array_map(static fn (JobStatus $value): array => ['value' => $value->value, 'label' => $value->label()], JobStatus::cases());
    }
}
