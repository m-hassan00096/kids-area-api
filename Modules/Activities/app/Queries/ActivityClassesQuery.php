<?php

namespace Modules\Activities\Queries;

use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilderBase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use LogicException;
use Modules\Activities\Http\Resources\ActivityClassResource;
use Modules\Activities\Models\ActivityClass;
use RuntimeException;
use Spatie\QueryBuilder\AllowedFilter;
use Spatie\QueryBuilder\QueryBuilder;

final class ActivityClassesQuery
{
    private const COLUMNS = [
        'activity_classes.id', 'activity_classes.group_id', 'g.name as group_name',
        'g.activity_id', 'a.name as activity_name', 'activity_classes.starts_at',
        'activity_classes.ends_at', 'activity_classes.status', 'activity_classes.is_exceptional',
        'activity_classes.slot_key', 'activity_classes.occurrence_week',
    ];

    /**
     * Caller has admitted the independent read capability and readiness,
     * and passed validated ActivityClassInput criteria. This path never
     * projects recurrence or caps the total of actual matching records.
     */
    public function actualIndex(array $criteria, Request $request): array
    {
        if ($criteria['status'] === null && $criteria['isMaterialized'] !== true) {
            throw new LogicException('Actual-only query requires actual-only criteria.');
        }

        return $this->snapshot(function () use ($criteria, $request): array {
            $page = $criteria['page'];
            $perPage = $criteria['perPage'];
            if ($criteria['isMaterialized'] === false) {
                // Explicit status cannot match an expected row.
                return $this->page([], 0, $page, $perPage);
            }
            $query = $this->filteredActual($criteria);
            $total = (int) (clone $query)->reorder()->count('activity_classes.id');
            $lastPage = max(1, intdiv($total, $perPage) + (int) ($total % $perPage !== 0));
            if ($total === 0 || $page > $lastPage) {
                return $this->page([], $total, $page, $perPage);
            }

            // Only multiply after the exact COUNT bounds the offset.
            $rows = $query->orderBy('activity_classes.starts_at')
                ->orderBy('activity_classes.group_id')->orderBy('activity_classes.id')
                ->forPage($page, $perPage)->toBase()->get(self::COLUMNS);
            if ($rows->count() !== min($perPage, $total - ($page - 1) * $perPage)) {
                throw new RuntimeException('Class page count differs from snapshot.');
            }

            return $this->page($this->hydrateActual($rows->all(), $request), $total, $page, $perPage);
        });
    }

    public function detail(int $id, Request $request): array
    {
        return $this->snapshot(function () use ($id, $request): array {
            $row = $this->baseActual()->where('activity_classes.id', $id)->toBase()->first(self::COLUMNS);
            abort_if($row === null, 404);

            return $this->hydrateActual([$row], $request)[0];
        });
    }

    private function baseActual(): Builder
    {
        // Both parents are mandatory FK targets; joins do not multiply
        // class rows. No current activity/group/employee active filter.
        return ActivityClass::query()->useWritePdo()
            ->join('activity_groups as g', 'g.id', '=', 'activity_classes.group_id')
            ->join('activities as a', 'a.id', '=', 'g.activity_id');
    }

    private function filteredActual(array $criteria): Builder
    {
        // Only already validated scalar filters enter Spatie. Dates are
        // applied as one transition-aware UTC interval union below.
        // isMaterialized selects the query path, not a stored column.
        $filters = [];
        foreach (['activityId', 'groupId', 'trainerId', 'status'] as $field) {
            if ($criteria[$field] !== null) {
                $filters[$field] = (string) $criteria[$field];
            }
        }
        $request = Request::create('/api/v1/activity-classes', 'GET', ['filter' => $filters]);
        $query = QueryBuilder::for($this->baseActual(), $request)->allowedFilters([
            AllowedFilter::callback('activityId', static fn (Builder $q) => $q->where('g.activity_id', $criteria['activityId'])),
            AllowedFilter::callback('groupId', static fn (Builder $q) => $q->where('activity_classes.group_id', $criteria['groupId'])),
            AllowedFilter::callback('status', static fn (Builder $q) => $q->where('activity_classes.status', $criteria['status'])),
            AllowedFilter::callback('trainerId', static function (Builder $q) use ($criteria): void {
                $q->whereExists(static function (QueryBuilderBase $trainer) use ($criteria): void {
                    $trainer->selectRaw('1')->from('activity_class_trainers as assignment')
                        ->whereColumn('assignment.class_id', 'activity_classes.id')
                        ->where('assignment.employee_id', $criteria['trainerId']);
                });
            }),
        ])->getEloquentBuilder();

        $ranges = $criteria['utcRanges'];
        if ($ranges === []) {
            // An entirely skipped local date has no possible actual starts.
            return $query->whereRaw('1 = 0');
        }

        return $query->where(static function (Builder $window) use ($ranges): void {
            foreach ($ranges as $range) {
                $window->orWhere(static fn (Builder $part) => $part
                    ->where('activity_classes.starts_at', '>=', $range['from'])
                    ->where('activity_classes.starts_at', '<', $range['until']));
            }
        });
    }

    /** Only the selected page of actual rows; no all-history link hydration. */
    private function hydrateActual(array $rows, Request $request): array
    {
        if ($rows === []) {
            return [];
        }
        if (count($rows) > 100) {
            throw new LogicException('Actual class hydration exceeds page bound.');
        }

        $trainers = [];
        foreach ($rows as $row) {
            $id = ActivityClassResource::positiveId($row->id);
            if (isset($trainers[$id])) {
                throw new RuntimeException('Duplicate actual class page reference.');
            }
            $trainers[$id] = [];
        }
        $assignments = DB::connection()->table('activity_class_trainers as t')->useWritePdo()
            ->join('employees as e', 'e.id', '=', 't.employee_id')
            ->whereIn('t.class_id', array_keys($trainers))
            ->orderBy('t.class_id')->orderBy('t.employee_id')->get(['t.class_id', 't.employee_id', 'e.name']);
        foreach ($assignments as $assignment) {
            $classId = ActivityClassResource::positiveId($assignment->class_id);
            $employeeId = ActivityClassResource::positiveId($assignment->employee_id);
            if (! isset($trainers[$classId]) || isset($trainers[$classId][$employeeId])) {
                throw new RuntimeException('Unexpected actual trainer assignment.');
            }
            $trainers[$classId][$employeeId] = ['id' => $employeeId, 'name' => $assignment->name];
        }

        $items = [];
        foreach ($rows as $row) {
            $items[] = (new ActivityClassResource([
                'class' => $row,
                'trainers' => array_values($trainers[ActivityClassResource::positiveId($row->id)]),
            ]))->resolve($request);
        }

        return $items;
    }

    private function page(array $items, int $total, int $page, int $perPage): array
    {
        return [
            'items' => $items,
            'pagination' => [
                'total' => $total, 'currentPage' => $page, 'perPage' => $perPage,
                'lastPage' => max(1, intdiv($total, $perPage) + (int) ($total % $perPage !== 0)),
            ],
        ];
    }

    private function snapshot(Closure $read): array
    {
        $connection = DB::connection();
        if ($connection->transactionLevel() !== 0) {
            throw new LogicException('Activity Classes read requires its own snapshot.');
        }
        $connection->statement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ, READ ONLY');

        return $connection->transaction($read, 1);
    }
}
