<?php

namespace Modules\Identity\Services;

use App\Exceptions\BusinessException;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * Exact staged Activities schema readiness. Fixed-size metadata only;
 * no application rows, cross-request cache, or grant mutation.
 */
final class ActivitiesClassSchemaProfile
{
    public const LEGACY = 'legacy21';

    public const FULL = 'full25';

    public const EXCEPTION_FEATURE_KEY = 'activities.class-exceptions.v1';

    private const EARLIER_MIGRATIONS = [
        '2026_11_25_000001_create_users_table',
        '2026_11_25_000002_create_permission_tables',
        '2026_11_25_000003_enforce_single_staff_role',
        '2026_11_25_000004_add_auth_version_to_users',
        '2026_11_25_000005_create_sessions_table',
        '2026_11_25_000006_create_identity_login_throttles_table',
        '2026_11_25_000007_add_avatar_key_to_users',
        '2026_11_26_000008_remove_alias_name_from_roles',
        '2026_11_26_000009_create_identity_feature_provisions_table',
        '2026_11_26_000010_create_activities_table',
        '2026_11_28_000011_create_customers_table',
        '2026_11_29_000012_create_guardians_table',
        '2026_11_29_000013_create_children_table',
        '2026_11_30_000014_create_jobs_table',
        '2026_11_30_000015_create_employees_table',
        '2026_11_30_000016_create_employment_contracts_table',
    ];

    public const GROUP_MIGRATIONS = [
        '2026_12_02_000017_create_activity_groups_table',
        '2026_12_02_000018_create_activity_group_trainers_table',
        '2026_12_02_000019_create_activity_group_schedules_table',
        '2026_12_02_000020_create_activity_classes_table',
        '2026_12_02_000021_create_activity_class_trainers_table',
    ];

    public const EXCEPTION_MIGRATIONS = [
        '2026_12_09_000022_add_activity_class_revision',
        '2026_12_09_000023_create_activity_class_changes_table',
        '2026_12_09_000024_create_activity_class_change_trainers_table',
        '2026_12_09_000025_create_activity_class_command_receipts_table',
    ];

    private const LEGACY_TABLES = [
        'activity_class_trainers',
        'activity_classes',
        'activity_group_schedules',
        'activity_group_trainers',
        'activity_groups',
    ];

    // Ordered columns: type, nullable, default, collation. Reviewed against
    // migrations 17–25 and native MySQL metadata from CI #344.
    private const COLUMNS = [
        'activity_class_change_trainers' => [
            'id' => ['bigint unsigned', 'NO', null, null],
            'change_id' => ['bigint unsigned', 'NO', null, null],
            'employee_id' => ['bigint unsigned', 'NO', null, null],
            'was_assigned' => ['tinyint unsigned', 'NO', null, null],
            'is_assigned' => ['tinyint unsigned', 'NO', null, null],
        ],
        'activity_class_changes' => [
            'id' => ['bigint unsigned', 'NO', null, null],
            'class_id' => ['bigint unsigned', 'NO', null, null],
            'actor_user_id' => ['bigint unsigned', 'NO', null, null],
            'operation' => ['tinyint unsigned', 'NO', null, null],
            'reason' => ['varchar(500)', 'NO', null, 'utf8mb4_unicode_ci'],
            'before_revision' => ['bigint unsigned', 'YES', null, null],
            'after_revision' => ['bigint unsigned', 'NO', null, null],
            'before_starts_at' => ['datetime', 'YES', null, null],
            'before_ends_at' => ['datetime', 'YES', null, null],
            'after_starts_at' => ['datetime', 'NO', null, null],
            'after_ends_at' => ['datetime', 'NO', null, null],
            'before_status' => ['tinyint unsigned', 'YES', null, null],
            'after_status' => ['tinyint unsigned', 'NO', null, null],
            'is_compensable' => ['tinyint unsigned', 'YES', null, null],
            'occurred_at' => ['datetime(6)', 'NO', null, null],
        ],
        'activity_class_command_receipts' => [
            'id' => ['bigint unsigned', 'NO', null, null],
            'actor_user_id' => ['bigint unsigned', 'NO', null, null],
            'operation' => ['tinyint unsigned', 'NO', null, null],
            'context_id' => ['bigint unsigned', 'NO', null, null],
            'key_hash' => ['binary(32)', 'NO', null, null],
            'request_hash' => ['binary(32)', 'NO', null, null],
            'target_is_exceptional' => ['tinyint unsigned', 'NO', null, null],
            'result_class_id' => ['bigint unsigned', 'YES', null, null],
            'occurred_at' => ['datetime(6)', 'NO', null, null],
        ],
        'activity_class_trainers' => [
            'id' => ['bigint unsigned', 'NO', null, null],
            'class_id' => ['bigint unsigned', 'NO', null, null],
            'employee_id' => ['bigint unsigned', 'NO', null, null],
            'created_at' => ['timestamp', 'YES', null, null],
            'updated_at' => ['timestamp', 'YES', null, null],
        ],
        'activity_classes' => [
            'id' => ['bigint unsigned', 'NO', null, null],
            'group_id' => ['bigint unsigned', 'NO', null, null],
            'schedule_id' => ['bigint unsigned', 'YES', null, null],
            'slot_key' => ['char(36)', 'YES', null, 'ascii_bin'],
            'occurrence_week' => ['date', 'YES', null, null],
            'starts_at' => ['datetime', 'NO', null, null],
            'ends_at' => ['datetime', 'NO', null, null],
            'status' => ['tinyint unsigned', 'NO', '0', null],
            'is_exceptional' => ['tinyint unsigned', 'NO', '0', null],
            'created_at' => ['timestamp', 'YES', null, null],
            'updated_at' => ['timestamp', 'YES', null, null],
            'revision' => ['bigint unsigned', 'NO', '1', null],
        ],
        'activity_group_schedules' => [
            'id' => ['bigint unsigned', 'NO', null, null],
            'group_id' => ['bigint unsigned', 'NO', null, null],
            'slot_key' => ['char(36)', 'NO', null, 'ascii_bin'],
            'day_of_week' => ['tinyint unsigned', 'NO', null, null],
            'start_time' => ['time', 'NO', null, null],
            'end_time' => ['time', 'NO', null, null],
            'effective_from' => ['date', 'NO', null, null],
            'effective_to' => ['date', 'YES', null, null],
            'created_at' => ['timestamp', 'YES', null, null],
            'updated_at' => ['timestamp', 'YES', null, null],
        ],
        'activity_group_trainers' => [
            'id' => ['bigint unsigned', 'NO', null, null],
            'group_id' => ['bigint unsigned', 'NO', null, null],
            'employee_id' => ['bigint unsigned', 'NO', null, null],
            'effective_from' => ['date', 'NO', null, null],
            'effective_to' => ['date', 'YES', null, null],
            'created_at' => ['timestamp', 'YES', null, null],
            'updated_at' => ['timestamp', 'YES', null, null],
        ],
        'activity_groups' => [
            'id' => ['bigint unsigned', 'NO', null, null],
            'activity_id' => ['bigint unsigned', 'NO', null, null],
            'name' => ['varchar(255)', 'NO', null, 'utf8mb4_0900_as_ci'],
            'capacity' => ['int unsigned', 'YES', null, null],
            'start_date' => ['date', 'NO', null, null],
            'end_date' => ['date', 'YES', null, null],
            'is_active' => ['tinyint unsigned', 'NO', '1', null],
            'created_at' => ['timestamp', 'YES', null, null],
            'updated_at' => ['timestamp', 'YES', null, null],
        ],
    ];

    private const INDEXES = [
        'activity_class_change_trainers' => [
            'PRIMARY' => ['id'],
            'ix_acct_employee' => ['employee_id', 'change_id'],
            'uq_acct_change_employee' => ['change_id', 'employee_id'],
        ],
        'activity_class_changes' => [
            'PRIMARY' => ['id'],
            'ix_acc_actor' => ['actor_user_id', 'id'],
            'uq_acc_class_revision' => ['class_id', 'after_revision'],
        ],
        'activity_class_command_receipts' => [
            'PRIMARY' => ['id'],
            'uq_accr_scope' => ['actor_user_id', 'operation', 'context_id', 'key_hash'],
        ],
        'activity_class_trainers' => [
            'PRIMARY' => ['id'],
            'ix_act_employee_class' => ['employee_id', 'class_id'],
            'uq_act_class_employee' => ['class_id', 'employee_id'],
        ],
        'activity_classes' => [
            'PRIMARY' => ['id'],
            'ix_ac_group_start' => ['group_id', 'starts_at'],
            'ix_ac_schedule' => ['group_id', 'schedule_id', 'slot_key'],
            'ix_ac_start_status' => ['starts_at', 'status'],
            'uq_ac_occurrence' => ['group_id', 'slot_key', 'occurrence_week'],
        ],
        'activity_group_schedules' => [
            'PRIMARY' => ['id'],
            'ix_ags_group_day_period' => ['group_id', 'day_of_week', 'effective_from'],
            'uq_ags_group_id_slot' => ['group_id', 'id', 'slot_key'],
            'uq_ags_version' => ['group_id', 'slot_key', 'effective_from'],
        ],
        'activity_group_trainers' => [
            'PRIMARY' => ['id'],
            'ix_agt_employee_period' => ['employee_id', 'effective_from', 'effective_to'],
            'ix_agt_group_period' => ['group_id', 'effective_from', 'effective_to'],
            'uq_agt_version' => ['group_id', 'employee_id', 'effective_from'],
        ],
        'activity_groups' => [
            'PRIMARY' => ['id'],
            'ix_ag_activity_active' => ['activity_id', 'is_active'],
            'uq_ag_activity_name' => ['activity_id', 'name'],
        ],
    ];

    // Exact server-rendered CHECK predicates from reviewed MySQL 8.0.46
    // (CI #345). A same-name constraint with different logic is invalid.
    // A different server serialization must be separately verified, never
    // silently accepted by dropping parentheses, quotes or operators.
    private const CHECKS = [
        'activity_class_change_trainers' => [
            'chk_acct_membership' => '((`was_assigned` in (0,1)) and (`is_assigned` in (0,1)) and ((`was_assigned` = 1) or (`is_assigned` = 1)))',
        ],
        'activity_class_changes' => [
            'chk_acc_after_interval' => '(`after_ends_at` > `after_starts_at`)',
            'chk_acc_before_shape' => '(((`operation` = 1) and (`before_revision` is null) and (`before_starts_at` is null) and (`before_ends_at` is null) and (`before_status` is null)) or ((`operation` in (2,3,4)) and (`before_revision` is not null) and (`before_starts_at` is not null) and (`before_ends_at` is not null) and (`before_status` is not null) and (`before_status` = 0) and (`before_ends_at` > `before_starts_at`)))',
            'chk_acc_compensation' => '(((`operation` = 4) and (`is_compensable` is not null) and (`is_compensable` in (0,1))) or ((`operation` in (1,2,3)) and (`is_compensable` is null)))',
            'chk_acc_operation' => '(`operation` in (1,2,3,4))',
            'chk_acc_reason' => '(char_length(`reason`) between 1 and 500)',
            'chk_acc_revision' => '(((`operation` = 1) and (`before_revision` is null) and (`after_revision` = 1)) or ((`operation` in (2,3,4)) and (`before_revision` is not null) and (`before_revision` between 1 and 9007199254740990) and (`after_revision` between 2 and 9007199254740991) and (`after_revision` = (`before_revision` + 1))))',
            'chk_acc_transition' => '(((`operation` = 4) and (`after_status` = 2)) or ((`operation` in (1,2,3)) and (`after_status` = 0)))',
            'chk_acc_unchanged_interval' => '((`operation` not in (3,4)) or ((`before_starts_at` is not null) and (`before_ends_at` is not null) and (`before_starts_at` = `after_starts_at`) and (`before_ends_at` = `after_ends_at`)))',
        ],
        'activity_class_command_receipts' => [
            'chk_accr_kind' => '(`target_is_exceptional` in (0,1))',
            'chk_accr_operation' => '(`operation` in (1,2,3,4))',
            'chk_accr_result' => '(((`operation` = 1) and (`target_is_exceptional` = 1) and (`result_class_id` is not null) and (`result_class_id` > 0)) or ((`operation` in (2,3,4)) and (`result_class_id` is null)))',
            'chk_accr_scope' => '((`actor_user_id` > 0) and (`context_id` > 0))',
        ],
        'activity_class_trainers' => [],
        'activity_classes' => [
            'chk_ac_identity' => '(((`is_exceptional` = 0) and (`schedule_id` is not null) and (`slot_key` is not null) and (`occurrence_week` is not null)) or ((`is_exceptional` = 1) and (`schedule_id` is null) and (`slot_key` is null) and (`occurrence_week` is null)))',
            'chk_ac_revision' => '(`revision` between 1 and 9007199254740991)',
            'chk_ac_status' => '(`status` in (0,1,2))',
            'chk_ac_time' => '(`ends_at` > `starts_at`)',
            'chk_ac_week' => '((`occurrence_week` is null) or (dayofweek(`occurrence_week`) = 1))',
        ],
        'activity_group_schedules' => [
            'chk_ags_day' => '(`day_of_week` between 0 and 6)',
            'chk_ags_period' => '((`effective_to` is null) or (`effective_to` > `effective_from`))',
            'chk_ags_times' => '((`start_time` >= _utf8mb4\\\'00:00:00\\\') and (`end_time` < _utf8mb4\\\'24:00:00\\\') and (`end_time` > `start_time`) and (second(`start_time`) = 0) and (second(`end_time`) = 0))',
        ],
        'activity_group_trainers' => [
            'chk_agt_period' => '((`effective_to` is null) or (`effective_to` > `effective_from`))',
        ],
        'activity_groups' => [
            'chk_ag_active' => '(`is_active` in (0,1))',
            'chk_ag_capacity' => '((`capacity` is null) or (`capacity` > 0))',
            'chk_ag_dates' => '((`end_date` is null) or (`end_date` >= `start_date`))',
            'chk_ag_name' => '(char_length(trim(`name`)) > 0)',
        ],
    ];

    private const FOREIGN_KEYS = [
        'activity_class_change_trainers' => [
            'fk_acct_change' => [['change_id', 'activity_class_changes', 'id']],
            'fk_acct_employee' => [['employee_id', 'employees', 'id']],
        ],
        'activity_class_changes' => [
            'fk_acc_actor' => [['actor_user_id', 'users', 'id']],
            'fk_acc_class' => [['class_id', 'activity_classes', 'id']],
        ],
        'activity_class_command_receipts' => [],
        'activity_class_trainers' => [
            'fk_act_class' => [['class_id', 'activity_classes', 'id']],
            'fk_act_employee' => [['employee_id', 'employees', 'id']],
        ],
        'activity_classes' => [
            'fk_ac_group' => [['group_id', 'activity_groups', 'id']],
            'fk_ac_schedule' => [['group_id', 'activity_group_schedules', 'group_id'], ['schedule_id', 'activity_group_schedules', 'id'], ['slot_key', 'activity_group_schedules', 'slot_key']],
        ],
        'activity_group_schedules' => [
            'fk_ags_group' => [['group_id', 'activity_groups', 'id']],
        ],
        'activity_group_trainers' => [
            'fk_agt_employee' => [['employee_id', 'employees', 'id']],
            'fk_agt_group' => [['group_id', 'activity_groups', 'id']],
        ],
        'activity_groups' => [
            'fk_ag_activity' => [['activity_id', 'activities', 'id']],
        ],
    ];

    /**
     * Null is the genuine earlier stage before the five Groups tables.
     * Every other observed state must match one complete approved profile.
     */
    public function detect(bool $locked): ?string
    {
        if ($locked && DB::transactionLevel() !== 1) {
            throw new LogicException('Locked Activities schema inspection requires the caller-owned Identity transaction.');
        }

        $query = DB::table('migrations')->useWritePdo()->orderBy('migration');
        if ($locked) {
            $query->lockForUpdate();
        }
        $records = $query->pluck('migration')->all();

        $tables = [];
        foreach (DB::table('information_schema.TABLES')->useWritePdo()
            ->whereRaw('TABLE_SCHEMA = DATABASE()')
            ->whereRaw("LEFT(TABLE_NAME, 9) = 'activity_'")
            ->get(['TABLE_NAME as name', 'TABLE_TYPE as kind', 'ENGINE as engine', 'TABLE_COLLATION as collation_name']) as $row) {
            if ($row->kind !== 'BASE TABLE' || $row->engine !== 'InnoDB' || $row->collation_name !== 'utf8mb4_unicode_ci') {
                $this->invalid();
            }
            $tables[] = $row->name;
        }
        sort($tables, SORT_STRING);

        $marker = DB::table('identity_feature_provisions')->useWritePdo()
            ->where('feature_key', self::EXCEPTION_FEATURE_KEY)->first(['feature_key']);
        if ($marker !== null && $marker->feature_key !== self::EXCEPTION_FEATURE_KEY) {
            $this->invalid();
        }

        if ($tables === [] && $marker === null
            && array_diff($records, self::EARLIER_MIGRATIONS) === []
            && count($records) === count(array_unique($records))) {
            return null;
        }

        $legacy = [...self::EARLIER_MIGRATIONS, ...self::GROUP_MIGRATIONS];
        $full = [...$legacy, ...self::EXCEPTION_MIGRATIONS];
        if ($records === $legacy && $tables === self::LEGACY_TABLES && $marker === null) {
            $profile = self::LEGACY;
        } elseif ($records === $full && $tables === array_keys(self::COLUMNS)) {
            $profile = self::FULL;
        } else {
            $this->invalid();
        }

        $this->assertColumns($tables, $profile);
        $this->assertIndexes($tables);
        $this->assertConstraints($tables, $profile);
        $this->assertForeignKeys($tables);

        return $profile;
    }

    private function assertColumns(array $tables, string $profile): void
    {
        $expected = array_intersect_key(self::COLUMNS, array_flip($tables));
        if ($profile === self::LEGACY) {
            unset($expected['activity_classes']['revision']);
        }

        $actual = [];
        $rows = DB::table('information_schema.COLUMNS')->useWritePdo()
            ->whereRaw('TABLE_SCHEMA = DATABASE()')->whereIn('TABLE_NAME', $tables)
            ->orderBy('TABLE_NAME')->orderBy('ORDINAL_POSITION')
            ->get(['TABLE_NAME as table_name', 'COLUMN_NAME as name', 'COLUMN_TYPE as type', 'IS_NULLABLE as nullable', 'COLUMN_DEFAULT as default_value', 'COLLATION_NAME as collation_name', 'EXTRA as extra']);
        foreach ($rows as $row) {
            if ($row->extra !== ($row->name === 'id' ? 'auto_increment' : '')) {
                $this->invalid();
            }
            $actual[$row->table_name][$row->name] = [$row->type, $row->nullable, $row->default_value, $row->collation_name];
        }
        ksort($actual, SORT_STRING);
        if ($actual !== $expected) {
            $this->invalid();
        }
    }

    private function assertIndexes(array $tables): void
    {
        $expected = array_intersect_key(self::INDEXES, array_flip($tables));
        $actual = [];
        $rows = DB::table('information_schema.STATISTICS')->useWritePdo()
            ->whereRaw('TABLE_SCHEMA = DATABASE()')->whereIn('TABLE_NAME', $tables)
            ->orderBy('TABLE_NAME')->orderBy('INDEX_NAME')->orderBy('SEQ_IN_INDEX')
            ->get(['TABLE_NAME as table_name', 'INDEX_NAME as name', 'COLUMN_NAME as column_name', 'NON_UNIQUE as non_unique', 'SUB_PART as prefix_length', 'INDEX_TYPE as index_type', 'COLLATION as direction', 'IS_VISIBLE as visible', 'EXPRESSION as expression']);
        foreach ($rows as $row) {
            if ((int) $row->non_unique !== (str_starts_with($row->name, 'ix_') ? 1 : 0)
                || $row->prefix_length !== null || $row->index_type !== 'BTREE'
                || $row->direction !== 'A' || $row->visible !== 'YES' || $row->expression !== null) {
                $this->invalid();
            }
            $actual[$row->table_name][$row->name][] = $row->column_name;
        }
        ksort($actual, SORT_STRING);
        foreach ($actual as &$indexes) {
            ksort($indexes, SORT_STRING);
        }
        unset($indexes);
        if ($actual !== $expected) {
            $this->invalid();
        }
    }

    private function assertConstraints(array $tables, string $profile): void
    {
        $expected = [];
        foreach ($tables as $table) {
            $checks = array_keys(self::CHECKS[$table]);
            if ($profile === self::LEGACY && $table === 'activity_classes') {
                $checks = array_values(array_diff($checks, ['chk_ac_revision']));
            }
            $names = array_map(static fn (string $name): string => $name.':CHECK', $checks);
            foreach (array_keys(self::INDEXES[$table]) as $name) {
                if ($name === 'PRIMARY') {
                    $names[] = $name.':PRIMARY KEY';
                } elseif (str_starts_with($name, 'uq_')) {
                    $names[] = $name.':UNIQUE';
                }
            }
            foreach (array_keys(self::FOREIGN_KEYS[$table]) as $name) {
                $names[] = $name.':FOREIGN KEY';
            }
            sort($names, SORT_STRING);
            $expected[$table] = $names;
        }

        $actual = [];
        $rows = DB::table('information_schema.TABLE_CONSTRAINTS as t')->useWritePdo()
            ->leftJoin('information_schema.CHECK_CONSTRAINTS as c', function ($join): void {
                $join->on('c.CONSTRAINT_SCHEMA', '=', 't.CONSTRAINT_SCHEMA')
                    ->on('c.CONSTRAINT_NAME', '=', 't.CONSTRAINT_NAME')
                    ->where('t.CONSTRAINT_TYPE', 'CHECK');
            })
            ->whereRaw('t.CONSTRAINT_SCHEMA = DATABASE()')->whereIn('t.TABLE_NAME', $tables)
            ->get(['t.TABLE_NAME as table_name', 't.CONSTRAINT_NAME as name', 't.CONSTRAINT_TYPE as kind', 't.ENFORCED as enforced', 'c.CHECK_CLAUSE as clause']);
        foreach ($rows as $row) {
            if ($row->kind === 'CHECK' && ($row->enforced !== 'YES'
                || ! isset(self::CHECKS[$row->table_name][$row->name])
                || $row->clause !== self::CHECKS[$row->table_name][$row->name])) {
                $this->invalid();
            }
            $actual[$row->table_name][] = $row->name.':'.$row->kind;
        }
        ksort($actual, SORT_STRING);
        foreach ($actual as &$names) {
            sort($names, SORT_STRING);
        }
        unset($names);
        if ($actual !== $expected) {
            $this->invalid();
        }
    }

    private function assertForeignKeys(array $tables): void
    {
        $expected = array_intersect_key(self::FOREIGN_KEYS, array_flip($tables));
        $actual = array_fill_keys($tables, []);
        $rows = DB::table('information_schema.KEY_COLUMN_USAGE as k')->useWritePdo()
            ->join('information_schema.REFERENTIAL_CONSTRAINTS as r', function ($join): void {
                $join->on('r.CONSTRAINT_SCHEMA', '=', 'k.CONSTRAINT_SCHEMA')
                    ->on('r.TABLE_NAME', '=', 'k.TABLE_NAME')->on('r.CONSTRAINT_NAME', '=', 'k.CONSTRAINT_NAME');
            })
            ->whereRaw('k.CONSTRAINT_SCHEMA = DATABASE()')->whereIn('k.TABLE_NAME', $tables)
            ->whereNotNull('k.REFERENCED_TABLE_NAME')
            ->orderBy('k.TABLE_NAME')->orderBy('k.CONSTRAINT_NAME')->orderBy('k.ORDINAL_POSITION')
            ->get(['k.TABLE_NAME as table_name', 'k.CONSTRAINT_NAME as name', 'k.COLUMN_NAME as child', 'k.REFERENCED_TABLE_SCHEMA as parent_schema', 'k.REFERENCED_TABLE_NAME as parent', 'k.REFERENCED_COLUMN_NAME as parent_column', 'r.DELETE_RULE as delete_rule', 'r.UPDATE_RULE as update_rule']);
        foreach ($rows as $row) {
            if ($row->parent_schema !== DB::connection()->getDatabaseName()
                || $row->delete_rule !== 'RESTRICT' || $row->update_rule !== 'RESTRICT') {
                $this->invalid();
            }
            $actual[$row->table_name][$row->name][] = [$row->child, $row->parent, $row->parent_column];
        }
        foreach ($actual as &$keys) {
            ksort($keys, SORT_STRING);
        }
        unset($keys);
        if ($actual !== $expected) {
            $this->invalid();
        }
    }

    private function invalid(): never
    {
        throw new BusinessException(__('identity.seed_prerequisites'), errorCode: 'IDENTITY_SEED_REQUIRED');
    }
}
