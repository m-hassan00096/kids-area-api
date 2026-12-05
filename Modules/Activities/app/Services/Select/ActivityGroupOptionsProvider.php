<?php

namespace Modules\Activities\Services\Select;

use App\Services\Select\SelectProvider;
use Illuminate\Support\Facades\DB;
use Modules\Activities\Support\GroupCalendar;

final readonly class ActivityGroupOptionsProvider implements SelectProvider
{
    public function __construct(private bool $activeOnly) {}

    public function allows(array $permissions): bool
    {
        return in_array('activities.groups.index', $permissions, true);
    }

    public function options(): array
    {
        $today = GroupCalendar::capture()->today();
        $rows = DB::table('activity_groups as g')->useWritePdo()
            ->join('activities as a', 'a.id', '=', 'g.activity_id')
            ->when($this->activeOnly, fn ($query) => $query->where('g.is_active', true)
                ->where('a.is_active', true)->where('a.supports_subscription', true)
                ->where(fn ($period) => $period->whereNull('g.end_date')->orWhere('g.end_date', '>=', $today)))
            ->orderBy('g.name')->orderBy('a.name')->orderBy('g.id')
            ->get(['g.id', 'g.name', 'a.name as activity_name']);

        return $rows->map(static fn (object $row): array => [
            'value' => (int) $row->id,
            'label' => $row->activity_name.' - '.$row->name,
        ])->all();
    }
}
