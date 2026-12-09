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
use Modules\Activities\Services\ClassCalendarProjection;
use Modules\Activities\Support\ClassCalendarBudget as Budget;
use Modules\Activities\Support\ClassCalendarIdentity;
use Modules\Activities\Support\GroupCalendar;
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

    public function __construct(private readonly ClassCalendarProjection $projection) {}

    public function index(array $criteria, Request $request): array
    {
        if ($criteria['status'] !== null || $criteria['isMaterialized'] === true) {
            return $this->actualIndex($criteria, $request);
        }

        return $this->snapshot(function () use ($criteria, $request): array {
            $clock = GroupCalendar::capture();
            $references = $criteria['isMaterialized'] === false ? [] : $this->actualReferences($criteria);
            $projection = $this->projection->project($criteria, $clock, count($references));
            $references = array_merge($references, $projection['references']);
            unset($projection['references']);
            $total = count($references);
            Budget::check($total, Budget::REFERENCES);
            $page = $criteria['page'];
            $perPage = $criteria['perPage'];
            $lastPage = max(1, intdiv($total, $perPage) + (int) ($total % $perPage !== 0));
            if ($total === 0 || $page > $lastPage) {
                return $this->page([], $total, $page, $perPage);
            }

            // The sources were never independently paginated. Fixed total
            // ordering is authoritative, including cross-kind ties.
            usort($references, self::compareReferences(...));
            $selected = array_slice($references, ($page - 1) * $perPage, $perPage);
            unset($references);

            return $this->page($this->hydrateMixed($selected, $projection, $request), $total, $page, $perPage);
        });
    }

    private static function compareReferences(array $a, array $b): int
    {
        $order = strcmp($a['startsAt'], $b['startsAt']) ?: ($a['groupId'] <=> $b['groupId']);
        if ($order !== 0) {
            return $order;
        }
        $order = ($a['id'] === null) <=> ($b['id'] === null);
        if ($order !== 0) {
            return $order;
        }
        if ($a['id'] !== null) {
            return $a['id'] <=> $b['id'];
        }

        return strcmp($a['slotKey'], $b['slotKey']) ?: strcmp($a['occurrenceWeek'], $b['occurrenceWeek']);
    }

    private function actualReferences(array $criteria): array
    {
        $rows = $this->filteredActual($criteria)->limit(Budget::REFERENCES + 1)->toBase()
            ->get(['activity_classes.id', 'activity_classes.group_id', 'activity_classes.starts_at']);
        Budget::check($rows->count(), Budget::REFERENCES);
        $references = [];
        foreach ($rows as $row) {
            $id = ClassCalendarIdentity::positiveId($row->id);
            if (isset($references[$id])) {
                throw new RuntimeException('Duplicate actual calendar reference.');
            }
            $references[$id] = [
                'id' => $id, 'groupId' => ClassCalendarIdentity::positiveId($row->group_id), 'startsAt' => $row->starts_at,
            ];
        }

        return array_values($references);
    }

    private function hydrateMixed(array $selected, array $projection, Request $request): array
    {
        $actualRefs = [];
        $nameIds = [];
        foreach ($selected as $ref) {
            if ($ref['id'] !== null) {
                $actualRefs[$ref['id']] = $ref;
            } else {
                $ids = $projection['trainers'][$ref['groupId']][$ref['date']] ?? throw new RuntimeException('Missing expected trainer projection.');
                foreach ($ids as $id) {
                    $nameIds[$id] = $id;
                }
            }
        }
        $actual = [];
        if ($actualRefs !== []) {
            $rows = $this->baseActual()->whereIn('activity_classes.id', array_keys($actualRefs))->toBase()->get(self::COLUMNS);
            if ($rows->count() !== count($actualRefs)) {
                throw new RuntimeException('Actual calendar hydration count mismatch.');
            }
            foreach ($rows as $row) {
                $ref = $actualRefs[ClassCalendarIdentity::positiveId($row->id)] ?? throw new RuntimeException('Unexpected actual calendar row.');
                if ($ref['groupId'] !== ClassCalendarIdentity::positiveId($row->group_id) || $ref['startsAt'] !== $row->starts_at) {
                    throw new RuntimeException('Actual calendar reference changed inside snapshot.');
                }
            }
            foreach ($this->hydrateActual($rows->all(), $request) as $item) {
                $actual[$item['id']] = $item;
            }
        }
        $names = [];
        sort($nameIds, SORT_NUMERIC);
        foreach (array_chunk($nameIds, Budget::CHUNK) as $chunk) {
            $rows = DB::connection()->table('employees')->useWritePdo()->whereIn('id', $chunk)->get(['id', 'name']);
            foreach ($rows as $row) {
                $id = ClassCalendarIdentity::positiveId($row->id);
                if (! in_array($id, $chunk, true) || isset($names[$id])) {
                    throw new RuntimeException('Unexpected expected trainer name.');
                }
                $names[$id] = ['id' => $id, 'name' => $row->name];
            }
        }
        if (count($names) !== count($nameIds)) {
            throw new RuntimeException('Missing expected trainer name.');
        }

        $items = [];
        foreach ($selected as $ref) {
            if ($ref['id'] !== null) {
                $items[] = $actual[$ref['id']] ?? throw new RuntimeException('Missing actual calendar page row.');

                continue;
            }

            $group = $projection['groups'][$ref['groupId']] ?? throw new RuntimeException('Missing expected calendar group.');
            $trainers = [];
            foreach ($projection['trainers'][$ref['groupId']][$ref['date']] as $id) {
                $trainers[] = $names[$id] ?? throw new RuntimeException('Missing expected calendar trainer.');
            }
            $items[] = (new ActivityClassResource([
                'class' => (object) [
                    'id' => null, 'group_id' => $ref['groupId'], 'group_name' => $group->group_name,
                    'activity_id' => $group->activity_id, 'activity_name' => $group->activity_name,
                    'starts_at' => $ref['startsAt'], 'ends_at' => $ref['endsAt'],
                    'status' => null, 'is_exceptional' => false,
                    'slot_key' => $ref['slotKey'], 'occurrence_week' => $ref['occurrenceWeek'],
                ],
                'trainers' => $trainers,
            ]))->resolve($request);
        }

        return $items;
    }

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
            $id = ClassCalendarIdentity::positiveId($row->id);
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
            $classId = ClassCalendarIdentity::positiveId($assignment->class_id);
            $employeeId = ClassCalendarIdentity::positiveId($assignment->employee_id);
            if (! isset($trainers[$classId]) || isset($trainers[$classId][$employeeId])) {
                throw new RuntimeException('Unexpected actual trainer assignment.');
            }
            $trainers[$classId][$employeeId] = ['id' => $employeeId, 'name' => $assignment->name];
        }

        $items = [];
        foreach ($rows as $row) {
            $items[] = (new ActivityClassResource([
                'class' => $row,
                'trainers' => array_values($trainers[ClassCalendarIdentity::positiveId($row->id)]),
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
