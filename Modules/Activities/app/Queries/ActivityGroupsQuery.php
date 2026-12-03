<?php

namespace Modules\Activities\Queries;

use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilderBase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use LogicException;
use Modules\Activities\Http\Resources\ActivityGroupDetailResource;
use Modules\Activities\Http\Resources\ActivityGroupResource;
use Modules\Activities\Models\ActivityGroup;
use Modules\Activities\Support\GroupCalendar;
use Spatie\QueryBuilder\AllowedFilter;
use Spatie\QueryBuilder\QueryBuilder;

final class ActivityGroupsQuery
{
    private const COLUMNS = ['id', 'activity_id', 'name', 'capacity', 'start_date', 'end_date', 'is_active'];

    public function index(array $criteria, Request $request): array
    {
        return $this->snapshot(function () use ($criteria, $request): array {
            $today = GroupCalendar::capture()->today();
            $query = $this->filtered($criteria, $today);
            $total = (int) (clone $query)->reorder()->count();
            $page = $criteria['page'];
            $perPage = $criteria['perPage'];
            $lastPage = max(1, intdiv($total, $perPage) + (int) ($total % $perPage !== 0));
            $items = [];
            if ($total > 0 && $page <= $lastPage) {
                $items = $query->with('activity:id,name')->forPage($page, $perPage)->get(self::COLUMNS)
                    ->map(fn (ActivityGroup $group): array => (new ActivityGroupResource($group))->resolve($request))->all();
            }

            return [
                'items' => $items,
                'pagination' => ['total' => $total, 'currentPage' => $page, 'perPage' => $perPage, 'lastPage' => $lastPage],
            ];
        });
    }

    public function detail(int $id, Request $request): array
    {
        return $this->snapshot(function () use ($id, $request): array {
            $group = ActivityGroup::query()->useWritePdo()->with('activity:id,name')->whereKey($id)->first(self::COLUMNS);
            abort_if($group === null, 404);
            $today = GroupCalendar::capture()->today();
            $end = $group->end_date?->toDateString();
            // Expired groups expose the final configuration at their end.
            // Other groups expose all applicable current and pending rows.
            $from = $end !== null && $end < $today ? $end : max($today, $group->start_date->toDateString());
            $db = DB::connection();
            $trainers = $db->table('activity_group_trainers as t')->useWritePdo()
                ->join('employees as e', 'e.id', '=', 't.employee_id')->where('t.group_id', $id);
            $schedules = $db->table('activity_group_schedules as s')->useWritePdo()->where('s.group_id', $id);
            $this->applicable($trainers, 't', $from, $end);
            $this->applicable($schedules, 's', $from, $end);

            return (new ActivityGroupDetailResource([
                'group' => $group,
                'trainers' => $trainers->orderBy('t.effective_from')->orderBy('t.employee_id')->orderBy('t.id')
                    ->get(['t.employee_id', 'e.name', 't.effective_from', 't.effective_to']),
                'schedules' => $schedules->orderBy('s.effective_from')->orderBy('s.day_of_week')->orderBy('s.start_time')->orderBy('s.slot_key')
                    ->get(['s.slot_key', 's.day_of_week', 's.start_time', 's.end_time', 's.effective_from', 's.effective_to']),
            ]))->resolve($request);
        });
    }

    private function applicable(QueryBuilderBase $query, string $alias, string $from, ?string $through): void
    {
        $query->where(fn (QueryBuilderBase $period) => $period->whereNull($alias.'.effective_to')->orWhere($alias.'.effective_to', '>', $from));
        if ($through !== null) {
            $query->where($alias.'.effective_from', '<=', $through);
        }
    }

    private function filtered(array $criteria, string $today): Builder
    {
        // The FormRequest validates exact scalar grammar first. Keep the
        // original search string, including literal commas and wildcards.
        $filters = Request::create('/api/v1/activity-groups', 'GET', [
            'filter' => $criteria['requested'], 'sort' => $criteria['sort'],
        ]);
        $query = QueryBuilder::for(ActivityGroup::query()->useWritePdo(), $filters)->allowedFilters([
            AllowedFilter::callback('search', static function (Builder $query) use ($criteria): void {
                $search = $criteria['search'];
                if ($search !== null && $search !== '') {
                    $pattern = '%'.strtr($search, ['!' => '!!', '%' => '!%', '_' => '!_']).'%';
                    $query->whereRaw("activity_groups.name LIKE ? ESCAPE '!'", [$pattern]);
                }
            }),
            AllowedFilter::callback('activityId', static function (Builder $query) use ($criteria): void {
                $query->where('activity_groups.activity_id', $criteria['activityId']);
            }),
            AllowedFilter::callback('isActive', static function (Builder $query) use ($criteria): void {
                $query->where('activity_groups.is_active', $criteria['isActive']);
            }),
            AllowedFilter::callback('trainerId', static function (Builder $query) use ($criteria, $today): void {
                // Membership must intersect at least one current/future
                // operating date. This is not an eligibility or seat check.
                $query->where(fn (Builder $g) => $g->whereNull('activity_groups.end_date')->orWhere('activity_groups.end_date', '>=', $today))
                    ->whereExists(function (QueryBuilderBase $member) use ($criteria, $today): void {
                        $member->selectRaw('1')->from('activity_group_trainers as t')
                            ->whereColumn('t.group_id', 'activity_groups.id')->where('t.employee_id', $criteria['trainerId'])
                            ->where(fn (QueryBuilderBase $p) => $p->whereNull('t.effective_to')->orWhere(function (QueryBuilderBase $end) use ($today): void {
                                $end->where('t.effective_to', '>', $today)->whereColumn('t.effective_to', '>', 'activity_groups.start_date');
                            }))
                            ->where(fn (QueryBuilderBase $p) => $p->whereNull('activity_groups.end_date')->orWhereColumn('t.effective_from', '<=', 'activity_groups.end_date'));
                    });
            }),
        ])->allowedSorts(['id', 'name'])->getEloquentBuilder();
        if (in_array($criteria['sort'], ['name', '-name'], true)) {
            $query->orderBy('id');
        }

        return $query;
    }

    private function snapshot(Closure $read): array
    {
        $connection = DB::connection();
        if ($connection->transactionLevel() !== 0) {
            throw new LogicException('Activity Groups read requires its own snapshot.');
        }
        $connection->statement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ, READ ONLY');

        return $connection->transaction($read, 1);
    }
}
