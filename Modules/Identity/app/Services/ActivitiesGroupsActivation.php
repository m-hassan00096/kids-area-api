<?php

namespace Modules\Identity\Services;

use App\Exceptions\BusinessException;
use Closure;
use Illuminate\Support\Facades\DB;
use LogicException;

final class ActivitiesGroupsActivation
{
    public const FEATURE_KEY = 'activities.groups.v1';

    private ?Closure $selectGate = null;

    public const MIGRATIONS = [
        '2026_12_02_000017_create_activity_groups_table',
        '2026_12_02_000018_create_activity_group_trainers_table',
        '2026_12_02_000019_create_activity_group_schedules_table',
        '2026_12_02_000020_create_activity_classes_table',
        '2026_12_02_000021_create_activity_class_trainers_table',
    ];

    private const COLUMNS = [
        'activity_class_trainers' => ['id', 'class_id', 'employee_id', 'created_at', 'updated_at'],
        'activity_classes' => ['id', 'group_id', 'schedule_id', 'slot_key', 'occurrence_week', 'starts_at', 'ends_at', 'status', 'is_exceptional', 'created_at', 'updated_at'],
        'activity_group_schedules' => ['id', 'group_id', 'slot_key', 'day_of_week', 'start_time', 'end_time', 'effective_from', 'effective_to', 'created_at', 'updated_at'],
        'activity_group_trainers' => ['id', 'group_id', 'employee_id', 'effective_from', 'effective_to', 'created_at', 'updated_at'],
        'activity_groups' => ['id', 'activity_id', 'name', 'capacity', 'start_date', 'end_date', 'is_active', 'created_at', 'updated_at'],
    ];

    private const CONSTRAINTS = [
        'activity_class_trainers' => ['PRIMARY:PRIMARY KEY', 'fk_act_class:FOREIGN KEY', 'fk_act_employee:FOREIGN KEY', 'uq_act_class_employee:UNIQUE'],
        'activity_classes' => ['PRIMARY:PRIMARY KEY', 'chk_ac_identity:CHECK', 'chk_ac_status:CHECK', 'chk_ac_time:CHECK', 'chk_ac_week:CHECK', 'fk_ac_group:FOREIGN KEY', 'fk_ac_schedule:FOREIGN KEY', 'uq_ac_occurrence:UNIQUE'],
        'activity_group_schedules' => ['PRIMARY:PRIMARY KEY', 'chk_ags_day:CHECK', 'chk_ags_period:CHECK', 'chk_ags_times:CHECK', 'fk_ags_group:FOREIGN KEY', 'uq_ags_group_id_slot:UNIQUE', 'uq_ags_version:UNIQUE'],
        'activity_group_trainers' => ['PRIMARY:PRIMARY KEY', 'chk_agt_period:CHECK', 'fk_agt_employee:FOREIGN KEY', 'fk_agt_group:FOREIGN KEY', 'uq_agt_version:UNIQUE'],
        'activity_groups' => ['PRIMARY:PRIMARY KEY', 'chk_ag_active:CHECK', 'chk_ag_capacity:CHECK', 'chk_ag_dates:CHECK', 'chk_ag_name:CHECK', 'fk_ag_activity:FOREIGN KEY', 'uq_ag_activity_name:UNIQUE'],
    ];

    public function __construct(private readonly EmploymentContractsActivation $contracts) {}

    // The shared singleton supplies one callback identity across the
    // three providers. It caches only the closure, never readiness or data.
    public function selectGate(): Closure
    {
        return $this->selectGate ??= $this->requireReadyForRead(...);
    }

    // Called under the permanent Manager mutex in the caller-owned transaction.
    public function completed(): bool
    {
        $this->requireTransaction();
        $marker = DB::table('identity_feature_provisions')->where('feature_key', self::FEATURE_KEY)->lockForUpdate()->first();
        if ($marker === null) {
            return false;
        }
        if ($marker->feature_key !== self::FEATURE_KEY) {
            $this->invalid();
        }
        $this->assertPrerequisites();

        return true;
    }

    public function assertPrerequisites(): void
    {
        $this->requireTransaction();
        $this->contracts->requireCompleted();
        if (! $this->schemaPresent(locked: true)) {
            $this->invalid();
        }
    }

    public function requireCompleted(): void
    {
        if (! $this->completed()) {
            $this->invalid();
        }
    }

    // Call after capability admission and before reading feature data.
    // A corrupt recorded activation fails closed; use the primary.
    public function readyForRead(): bool
    {
        $marker = DB::table('identity_feature_provisions')->useWritePdo()->where('feature_key', self::FEATURE_KEY)->first();
        if ($marker === null) {
            return false;
        }
        if ($marker->feature_key !== self::FEATURE_KEY || ! $this->schemaPresent(locked: false)) {
            $this->invalid();
        }
        $this->contracts->requireReadyForRead();

        return true;
    }

    public function requireReadyForRead(): void
    {
        if (! $this->readyForRead()) {
            $this->invalid();
        }
    }

    // Protect cross-owner dependencies as soon as real tables exist, even
    // before grant activation. Partial/inconsistent schema fails closed.
    public function schemaForDependencies(): bool
    {
        $this->requireTransaction();
        $present = $this->schemaPresent(locked: true);
        if ($this->completed() && ! $present) {
            $this->invalid();
        }

        return $present;
    }

    private function schemaPresent(bool $locked): bool
    {
        $query = DB::table('migrations')->useWritePdo()->whereIn('migration', self::MIGRATIONS)->orderBy('migration');
        if ($locked) {
            $query->lockForUpdate();
        }
        $records = $query->pluck('migration')->all();
        $rows = DB::table('information_schema.COLUMNS as c')->useWritePdo()
            ->join('information_schema.TABLES as t', function ($join): void {
                $join->on('t.TABLE_SCHEMA', '=', 'c.TABLE_SCHEMA')->on('t.TABLE_NAME', '=', 'c.TABLE_NAME');
            })
            ->whereRaw('c.TABLE_SCHEMA = DATABASE()')->whereIn('c.TABLE_NAME', array_keys(self::COLUMNS))
            ->orderBy('c.TABLE_NAME')->orderBy('c.ORDINAL_POSITION')
            ->get(['c.TABLE_NAME as table_name', 'c.COLUMN_NAME as column_name', 't.TABLE_TYPE as table_type', 't.ENGINE as engine']);
        if ($rows->isEmpty() && $records === []) {
            return false;
        }
        $columns = [];
        foreach ($rows as $row) {
            if ($row->table_type !== 'BASE TABLE' || $row->engine !== 'InnoDB') {
                $this->invalid();
            }
            $columns[$row->table_name][] = $row->column_name;
        }
        ksort($columns, SORT_STRING);
        if ($records !== self::MIGRATIONS || $columns !== self::COLUMNS) {
            $this->invalid();
        }

        $constraints = [];
        $rows = DB::table('information_schema.TABLE_CONSTRAINTS')->useWritePdo()
            ->whereRaw('CONSTRAINT_SCHEMA = DATABASE()')->whereIn('TABLE_NAME', array_keys(self::COLUMNS))
            ->get(['TABLE_NAME as table_name', 'CONSTRAINT_NAME as name', 'CONSTRAINT_TYPE as kind', 'ENFORCED as enforced']);
        foreach ($rows as $row) {
            if ($row->kind === 'CHECK' && $row->enforced !== 'YES') {
                $this->invalid();
            }
            $constraints[$row->table_name][] = $row->name.':'.$row->kind;
        }
        ksort($constraints, SORT_STRING);
        foreach ($constraints as &$names) {
            sort($names, SORT_STRING);
        }
        unset($names);
        if ($constraints !== self::CONSTRAINTS) {
            $this->invalid();
        }

        return true;
    }

    private function requireTransaction(): void
    {
        if (DB::transactionLevel() !== 1) {
            throw new LogicException('Activity Groups activation requires the caller-owned Identity transaction.');
        }
    }

    private function invalid(): never
    {
        throw new BusinessException(__('identity.seed_prerequisites'), errorCode: 'IDENTITY_SEED_REQUIRED');
    }
}
