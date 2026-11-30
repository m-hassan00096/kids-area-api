<?php

namespace Modules\Employees\Services\Select;

use App\Services\Select\SelectProvider;
use App\Support\SensitiveQueryScope;
use Illuminate\Support\Facades\DB;
use Modules\Employees\Enums\JobStatus;

final class JobOptionsProvider implements SelectProvider
{
    public function allows(array $permissions): bool
    {
        return array_intersect($permissions, ['employees.employees.index', 'employees.employees.store', 'employees.employees.update']) !== [];
    }

    public function options(): array
    {
        $connection = DB::connection();

        return SensitiveQueryScope::run($connection, static fn (): array => $connection->table('jobs')->useWritePdo()
            ->where('is_active', JobStatus::ACTIVE->value)->orderBy('name')->orderBy('id')->get(['id', 'name'])
            ->map(static fn (object $job): array => ['value' => (int) $job->id, 'label' => $job->name])->all());
    }
}
