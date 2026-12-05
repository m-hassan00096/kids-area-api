<?php

namespace Modules\Employees\Services\Select;

use App\Services\Select\SelectProvider;
use App\Support\SensitiveQueryScope;
use Illuminate\Support\Facades\DB;
use Modules\Activities\Support\GroupCalendar;
use Modules\Employees\Enums\AttendanceType;
use Modules\Employees\Enums\EmployeeStatus;

final class TrainerOptionsProvider implements SelectProvider
{
    public function allows(array $permissions): bool
    {
        return array_intersect($permissions, ['activities.groups.index', 'activities.groups.store', 'activities.groups.update']) !== [];
    }

    public function options(): array
    {
        $db = DB::connection();
        $today = GroupCalendar::capture()->today();

        return SensitiveQueryScope::run($db, static fn (): array => $db->table('employees as e')->useWritePdo()
            ->where('e.is_active', EmployeeStatus::ACTIVE->value)
            ->where('e.attendance_type', AttendanceType::CLASS_ATTENDANCE->value)
            ->whereExists(fn ($contract) => $contract->selectRaw('1')->from('employment_contracts as c')
                ->whereColumn('c.employee_id', 'e.id')
                ->where(fn ($period) => $period->whereNull('c.end_date')->orWhere('c.end_date', '>=', $today)))
            ->orderBy('e.name')->orderBy('e.id')->get(['e.id', 'e.name'])
            ->map(static fn (object $row): array => ['value' => (int) $row->id, 'label' => $row->name])->all());
    }
}
