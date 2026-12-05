<?php

namespace Tests\Feature;

use Closure;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Modules\Activities\Enums\ClassStatus;
use Modules\Activities\Enums\DayOfWeek;
use Modules\Activities\Models\Activity;
use Modules\Activities\Models\ActivityClass;
use Modules\Activities\Models\ActivityClassTrainer;
use Modules\Activities\Models\ActivityGroup;
use Modules\Activities\Models\ActivityGroupSchedule;
use Modules\Activities\Models\ActivityGroupTrainer;
use Modules\Employees\Models\Employee;

class GroupsSchemaTest extends IdentityDatabaseTestCase
{
    public function test_registered_migrations_match_verified_candidate_schema(): void
    {
        $this->assertSame(21, DB::table('migrations')->count());
        $this->assertSame([
            '2026_12_02_000017_create_activity_groups_table',
            '2026_12_02_000018_create_activity_group_trainers_table',
            '2026_12_02_000019_create_activity_group_schedules_table',
            '2026_12_02_000020_create_activity_classes_table',
            '2026_12_02_000021_create_activity_class_trainers_table',
        ], DB::table('migrations')->orderBy('id')->offset(16)->limit(5)->pluck('migration')->all());
        $db = DB::connection();
        $expected = [
            'activity_groups' => [
                'columns' => ['id', 'activity_id', 'name', 'capacity', 'start_date', 'end_date', 'is_active', 'created_at', 'updated_at'],
                'indexes' => ['PRIMARY' => ['id'], 'ix_ag_activity_active' => ['activity_id', 'is_active'], 'uq_ag_activity_name' => ['activity_id', 'name']],
                'fks' => ['fk_ag_activity' => 'activities'],
                'checks' => ['chk_ag_active', 'chk_ag_capacity', 'chk_ag_dates', 'chk_ag_name'],
            ],
            'activity_group_trainers' => [
                'columns' => ['id', 'group_id', 'employee_id', 'effective_from', 'effective_to', 'created_at', 'updated_at'],
                'indexes' => ['PRIMARY' => ['id'], 'ix_agt_employee_period' => ['employee_id', 'effective_from', 'effective_to'], 'ix_agt_group_period' => ['group_id', 'effective_from', 'effective_to'], 'uq_agt_version' => ['group_id', 'employee_id', 'effective_from']],
                'fks' => ['fk_agt_employee' => 'employees', 'fk_agt_group' => 'activity_groups'],
                'checks' => ['chk_agt_period'],
            ],
            'activity_group_schedules' => [
                'columns' => ['id', 'group_id', 'slot_key', 'day_of_week', 'start_time', 'end_time', 'effective_from', 'effective_to', 'created_at', 'updated_at'],
                'indexes' => ['PRIMARY' => ['id'], 'ix_ags_group_day_period' => ['group_id', 'day_of_week', 'effective_from'], 'uq_ags_group_id_slot' => ['group_id', 'id', 'slot_key'], 'uq_ags_version' => ['group_id', 'slot_key', 'effective_from']],
                'fks' => ['fk_ags_group' => 'activity_groups'],
                'checks' => ['chk_ags_day', 'chk_ags_period', 'chk_ags_times'],
            ],
            'activity_classes' => [
                'columns' => ['id', 'group_id', 'schedule_id', 'slot_key', 'occurrence_week', 'starts_at', 'ends_at', 'status', 'is_exceptional', 'created_at', 'updated_at'],
                'indexes' => ['PRIMARY' => ['id'], 'ix_ac_group_start' => ['group_id', 'starts_at'], 'ix_ac_schedule' => ['group_id', 'schedule_id', 'slot_key'], 'ix_ac_start_status' => ['starts_at', 'status'], 'uq_ac_occurrence' => ['group_id', 'slot_key', 'occurrence_week']],
                'fks' => ['fk_ac_group' => 'activity_groups', 'fk_ac_schedule' => 'activity_group_schedules'],
                'checks' => ['chk_ac_identity', 'chk_ac_status', 'chk_ac_time', 'chk_ac_week'],
            ],
            'activity_class_trainers' => [
                'columns' => ['id', 'class_id', 'employee_id', 'created_at', 'updated_at'],
                'indexes' => ['PRIMARY' => ['id'], 'ix_act_employee_class' => ['employee_id', 'class_id'], 'uq_act_class_employee' => ['class_id', 'employee_id']],
                'fks' => ['fk_act_class' => 'activity_classes', 'fk_act_employee' => 'employees'],
                'checks' => [],
            ],
        ];
        foreach ($expected as $table => $definition) {
            $columns = $db->select('SELECT COLUMN_NAME AS name, COLUMN_TYPE AS type, IS_NULLABLE AS nullable, COLLATION_NAME AS collation_name, COLUMN_DEFAULT AS default_value FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? ORDER BY ORDINAL_POSITION', [$table]);
            $this->assertTrue(array_map(static fn (object $column): string => $column->name, $columns) === $definition['columns'], 'Unexpected columns: '.$table);
            $metadata = [];
            foreach ($columns as $column) {
                $metadata[$column->name] = [$column->type, $column->nullable, $column->collation_name, $column->default_value];
                if ($column->name === 'id' || str_ends_with($column->name, '_id')) {
                    $this->assertTrue($column->type === 'bigint unsigned', 'Unexpected ID type: '.$table);
                }
            }
            $indexes = [];
            foreach ($db->select('SELECT INDEX_NAME AS name, NON_UNIQUE AS non_unique, COLUMN_NAME AS column_name FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? ORDER BY INDEX_NAME, SEQ_IN_INDEX', [$table]) as $index) {
                $indexes[$index->name][] = $index->column_name;
                $this->assertTrue((int) $index->non_unique === (str_starts_with($index->name, 'ix_') ? 1 : 0), 'Unexpected unique flag: '.$table);
            }
            ksort($indexes, SORT_STRING);
            $this->assertTrue($indexes === $definition['indexes'], 'Unexpected indexes: '.$table);
            $fks = [];
            foreach ($db->select('SELECT CONSTRAINT_NAME AS name, REFERENCED_TABLE_NAME AS parent, DELETE_RULE AS delete_rule, UPDATE_RULE AS update_rule FROM information_schema.REFERENTIAL_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = ? ORDER BY CONSTRAINT_NAME', [$table]) as $fk) {
                $fks[$fk->name] = $fk->parent;
                $this->assertTrue($fk->delete_rule === 'RESTRICT' && $fk->update_rule === 'RESTRICT', 'Unexpected FK actions: '.$table);
            }
            $this->assertTrue($fks === $definition['fks'], 'Unexpected FK targets: '.$table);
            $constraints = $db->select("SELECT CONSTRAINT_NAME AS name, ENFORCED AS enforced FROM information_schema.TABLE_CONSTRAINTS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND CONSTRAINT_TYPE = 'CHECK' ORDER BY CONSTRAINT_NAME", [$table]);
            $this->assertTrue(array_map(static fn (object $row): string => $row->name, $constraints) === $definition['checks'], 'Unexpected CHECK inventory: '.$table);
            foreach ($constraints as $constraint) {
                $this->assertTrue($constraint->enforced === 'YES', 'Unenforced CHECK: '.$table);
            }
            $this->emit('GROUPS_PREFLIGHT_DDL', ['table' => $table, 'columns' => $metadata, 'indexes' => $indexes, 'foreignKeys' => $fks, 'checks' => $definition['checks']]);
        }
        $composite = $db->select("SELECT COLUMN_NAME AS child, REFERENCED_COLUMN_NAME AS parent FROM information_schema.KEY_COLUMN_USAGE WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'activity_classes' AND CONSTRAINT_NAME = 'fk_ac_schedule' ORDER BY ORDINAL_POSITION");
        $this->assertTrue(array_map(static fn (object $row): array => [$row->child, $row->parent], $composite) === [['group_id', 'group_id'], ['schedule_id', 'id'], ['slot_key', 'slot_key']], 'Composite FK mismatch.');
        $collation = $db->selectOne("SELECT COLLATION_NAME AS name, PAD_ATTRIBUTE AS pad FROM information_schema.COLLATIONS WHERE COLLATION_NAME = 'utf8mb4_0900_as_ci'");
        $this->assertTrue($collation !== null && $collation->pad === 'NO PAD', 'Unexpected name collation.');
    }

    public function test_actual_migrations_enforce_candidate_constraints_and_name_collation(): void
    {
        $db = DB::connection();
        $passed = [];
        $db->beginTransaction();
        try {
            $activity = $db->table('activities')->insertGetId(['name' => 'Synthetic activity A', 'supports_hourly' => 0, 'supports_subscription' => 1, 'monthly_price' => '100.00']);
            $otherActivity = $db->table('activities')->insertGetId(['name' => 'Synthetic activity B', 'supports_hourly' => 0, 'supports_subscription' => 1, 'monthly_price' => '100.00']);
            $job = $db->table('jobs')->insertGetId(['name' => 'Synthetic unrelated job']);
            $employee = $db->table('employees')->insertGetId(['job_id' => $job, 'name' => 'Synthetic employee', 'attendance_type' => 2]);
            $otherEmployee = $db->table('employees')->insertGetId(['job_id' => $job, 'name' => 'Synthetic other', 'attendance_type' => 2]);
            $groupDefaults = ['activity_id' => $activity, 'name' => 'Synthetic group', 'capacity' => null, 'start_date' => '2027-01-03', 'end_date' => null, 'is_active' => 0];
            $group = $db->table('activity_groups')->insertGetId($groupDefaults);
            $otherGroup = $db->table('activity_groups')->insertGetId(array_replace($groupDefaults, ['activity_id' => $otherActivity, 'capacity' => 4294967295, 'end_date' => '2027-01-03']));
            $trainer = ['group_id' => $group, 'employee_id' => $employee, 'effective_from' => '2027-01-03', 'effective_to' => null];
            $db->table('activity_group_trainers')->insert($trainer);
            $slot = 'd57ea6d6-463b-4d85-a37f-4475b8d25f87';
            $schedule = ['group_id' => $group, 'slot_key' => $slot, 'day_of_week' => 0, 'start_time' => '00:00:00', 'end_time' => '01:00:00', 'effective_from' => '2027-01-03', 'effective_to' => null];
            $scheduleId = $db->table('activity_group_schedules')->insertGetId($schedule);
            $otherScheduleId = $db->table('activity_group_schedules')->insertGetId(array_replace($schedule, ['group_id' => $otherGroup]));
            $class = ['group_id' => $group, 'schedule_id' => $scheduleId, 'slot_key' => $slot, 'occurrence_week' => '2027-01-03', 'starts_at' => '2027-01-03 10:00:00', 'ends_at' => '2027-01-03 11:00:00'];
            $classId = $db->table('activity_classes')->insertGetId($class);
            $assignment = ['class_id' => $classId, 'employee_id' => $employee];
            $db->table('activity_class_trainers')->insert($assignment);
            $db->table('activity_class_trainers')->insert(array_replace($assignment, ['employee_id' => $otherEmployee]));
            $exception = array_replace($class, ['is_exceptional' => 1, 'schedule_id' => null, 'slot_key' => null, 'occurrence_week' => null]);
            $db->table('activity_classes')->insert($exception);
            $db->table('activity_classes')->insert(array_replace($exception, ['starts_at' => '2027-01-04 10:00:00', 'ends_at' => '2027-01-04 11:00:00']));
            $this->assertTrue($db->table('activity_classes')->count() === 3 && (int) $db->table('activity_classes')->where('id', $classId)->value('status') === 0, 'Ordinary/exceptional identity or default status invalid.');
            $passed[] = 'valid_cross_activity_name_capacity_null_max_ordinary_exceptional_null_identity';
            $rejectInsert = function (string $label, string $table, array $row, int|array $code, ?string $constraint = null) use ($db, &$passed): void {
                $this->reject($label, static fn () => $db->table($table)->insert($row), $code, $constraint);
                $passed[] = $label;
            };
            $rejectGroup = static function (string $label, array $changes, int|array $code, ?string $constraint = null) use ($rejectInsert, $groupDefaults): void {
                $rejectInsert($label, 'activity_groups', array_replace($groupDefaults, ['name' => 'Group '.$label], $changes), $code, $constraint);
            };
            $rejectGroup('duplicate_disabled_group', ['name' => 'synthetic GROUP', 'is_active' => 1], 1062, 'uq_ag_activity_name');
            $rejectGroup('empty_name', ['name' => ''], 3819, 'chk_ag_name');
            $rejectGroup('space_name', ['name' => '   '], 3819, 'chk_ag_name');
            $rejectGroup('name_overflow', ['name' => str_repeat('ع', 256)], 1406);
            $rejectGroup('capacity_zero', ['capacity' => 0], 3819, 'chk_ag_capacity');
            $rejectGroup('capacity_negative', ['capacity' => 0 - 1], 1264);
            $rejectGroup('capacity_overflow', ['capacity' => 4294967296], 1264);
            $rejectGroup('end_before_start', ['end_date' => '2027-01-02'], 3819, 'chk_ag_dates');
            $rejectGroup('bad_date', ['start_date' => '2027-02-30'], 1292);
            $rejectGroup('zero_date', ['start_date' => '0000-00-00'], 1292);
            $rejectGroup('bad_active', ['is_active' => 2], 3819, 'chk_ag_active');
            $rejectGroup('missing_activity', ['activity_id' => 999999], 1452, 'fk_ag_activity');

            $rejectInsert('duplicate_trainer_version', 'activity_group_trainers', $trainer, 1062, 'uq_agt_version');
            $rejectInsert('empty_trainer_period', 'activity_group_trainers', array_replace($trainer, ['effective_from' => '2027-02-01', 'effective_to' => '2027-02-01']), 3819, 'chk_agt_period');
            $rejectInsert('missing_trainer_employee', 'activity_group_trainers', array_replace($trainer, ['employee_id' => 999999]), 1452, 'fk_agt_employee');
            $rejectInsert('missing_trainer_group', 'activity_group_trainers', array_replace($trainer, ['group_id' => 999999]), 1452, 'fk_agt_group');

            $rejectInsert('duplicate_schedule_version', 'activity_group_schedules', $schedule, 1062, 'uq_ags_version');
            foreach ([
                ['bad_weekday', ['day_of_week' => 7], 'chk_ags_day'],
                ['negative_time', ['start_time' => '-01:00:00'], 'chk_ags_times'],
                ['midnight_end', ['end_time' => '24:00:00'], 'chk_ags_times'],
                ['seconds_not_minutes', ['end_time' => '01:00:01'], 'chk_ags_times'],
                ['equal_times', ['end_time' => '00:00:00'], 'chk_ags_times'],
                ['reversed_times', ['start_time' => '02:00:00'], 'chk_ags_times'],
                ['empty_schedule_period', ['effective_to' => '2027-02-01'], 'chk_ags_period'],
            ] as [$label, $changes, $constraint]) {
                $rejectInsert($label, 'activity_group_schedules', array_replace($schedule, ['effective_from' => '2027-02-01'], $changes), 3819, $constraint);
            }
            $rejectInsert('missing_schedule_group', 'activity_group_schedules', array_replace($schedule, ['group_id' => 999999]), 1452, 'fk_ags_group');
            $laterSchedule = $db->table('activity_group_schedules')->insertGetId(array_replace($schedule, ['effective_from' => '2027-02-01']));
            $rejectInsert('same_occurrence_other_version', 'activity_classes', array_replace($class, ['schedule_id' => $laterSchedule]), 1062, 'uq_ac_occurrence');
            $rejectClass = static function (string $label, array $changes, int|array $code, ?string $constraint = null) use ($rejectInsert, $class): void {
                $rejectInsert($label, 'activity_classes', array_replace($class, ['occurrence_week' => '2027-01-10'], $changes), $code, $constraint);
            };
            $rejectClass('wrong_schedule_group', ['schedule_id' => $otherScheduleId], 1452, 'fk_ac_schedule');
            $rejectClass('wrong_schedule_slot', ['slot_key' => 'b57ea6d6-463b-4d85-a37f-4475b8d25f87'], 1452, 'fk_ac_schedule');
            $rejectClass('ordinary_null_slot', ['slot_key' => null], 3819, 'chk_ac_identity');
            $rejectClass('ordinary_null_schedule', ['schedule_id' => null], 3819, 'chk_ac_identity');
            $rejectClass('ordinary_null_week', ['occurrence_week' => null], 3819, 'chk_ac_identity');
            $rejectClass('exceptional_with_identity', ['is_exceptional' => 1], 3819, 'chk_ac_identity');
            $rejectClass('bad_exception_flag', ['is_exceptional' => 2], 3819, 'chk_ac_identity');
            $rejectClass('non_sunday_week', ['occurrence_week' => '2027-01-11'], 3819, 'chk_ac_week');
            $rejectClass('bad_class_status', ['status' => 3], 3819, 'chk_ac_status');
            $rejectClass('equal_class_times', ['ends_at' => $class['starts_at']], 3819, 'chk_ac_time');
            $rejectInsert('duplicate_assignment', 'activity_class_trainers', $assignment, 1062, 'uq_act_class_employee');
            $rejectInsert('missing_assignment_employee', 'activity_class_trainers', array_replace($assignment, ['employee_id' => 999999]), 1452, 'fk_act_employee');
            $rejectInsert('missing_assignment_class', 'activity_class_trainers', array_replace($assignment, ['class_id' => 999999]), 1452, 'fk_act_class');

            foreach ([
                ['restrict_activity', 'activities', $activity, 'fk_ag_activity'],
                ['restrict_employee', 'employees', $employee, null],
                ['restrict_group', 'activity_groups', $group, null],
                ['restrict_schedule', 'activity_group_schedules', $scheduleId, 'fk_ac_schedule'],
                ['restrict_class', 'activity_classes', $classId, 'fk_act_class'],
            ] as [$label, $table, $id, $constraint]) {
                $this->reject($label, static fn () => $db->table($table)->where('id', $id)->delete(), 1451, $constraint);
                $passed[] = $label;
            }
            $this->reject('invalid_update', static fn () => $db->table('activity_groups')->where('id', $group)->update(['capacity' => 0]), 3819, 'chk_ag_capacity');
            $this->assertTrue($db->table('activity_groups')->where('id', $group)->value('capacity') === null, 'Rejected update altered group.');
            $passed[] = 'invalid_update';

            $observations = [
                ['english-case', 'Swimming', 'swimming', true, true],
                ['trimmed-edges', Str::trim(' Swimming '), 'Swimming', true, true],
                ['arabic-identical', 'ألعاب الأطفال', 'ألعاب الأطفال', true, true],
                ['english-accent', 'Cafe', 'Café', false, false],
                ['arabic-diacritic', 'الرسم', 'الرَسم', false, false],
                ['internal-spaces', 'كرة قدم', 'كرة  قدم', false, false],
                ['alef-hamza', 'ا', 'أ', false, false],
                ['alef-hamza-below', 'ا', 'إ', false, false],
                ['alef-madda', 'ا', 'آ', false, false],
                ['yeh-maqsura', 'ي', 'ى', false, false],
                ['heh-teh-marbuta', 'ه', 'ة', false, false],
                ['tatweel', 'الرسم', 'الـرسم', true, false],
                ['canonical-accent', 'Café', "Cafe\u{0301}", true, false],
                ['mixed-script', 'سباحة Swim', 'سباحة SWIM', true, true],
                ['supplementary', '🎨', '🎭', false, false],
                ['nbsp-internal', 'كرة قدم', "كرة\u{00A0}قدم", true, true],
                ['trailing-space-db-only', 'Swimming', 'Swimming ', false, false],
                ['unicode-trim', Str::trim("\u{00A0}Swimming\u{2003}"), 'Swimming', true, true],
            ];

            foreach ($observations as [$label, $left, $right, $expectedEqual, $expectedLike]) {
                $left = $label.' '.$left;
                $right = $label.' '.$right;
                $equality = $db->selectOne('SELECT CONVERT(? USING utf8mb4) COLLATE utf8mb4_0900_as_ci = CONVERT(? USING utf8mb4) COLLATE utf8mb4_0900_as_ci AS eq', [$left, $right]);
                $like = $db->selectOne('SELECT CONVERT(? USING utf8mb4) COLLATE utf8mb4_0900_as_ci LIKE CONVERT(? USING utf8mb4) COLLATE utf8mb4_0900_as_ci AS matched', [$left, $right]);
                $db->table('activity_groups')->insert(array_replace($groupDefaults, ['name' => $left]));
                $candidate = array_replace($groupDefaults, ['name' => $right, 'is_active' => 1]);
                if ($expectedEqual) {
                    $rejectInsert('collation_'.$label, 'activity_groups', $candidate, 1062, 'uq_ag_activity_name');
                } else {
                    $db->table('activity_groups')->insert($candidate);
                }
                $db->table('activity_groups')->insert(array_replace($candidate, ['activity_id' => $otherActivity]));
                $this->assertTrue((bool) $equality->eq === $expectedEqual && (bool) $like->matched === $expectedLike, 'Collation or LIKE changed: '.$label);
                $this->emit('GROUPS_PREFLIGHT_COLLATION', ['case' => $label, 'equal' => $expectedEqual, 'like' => $expectedLike, 'sameActivityConflict' => $expectedEqual, 'otherActivityAllowed' => true]);
            }
            $passed[] = 'name_collation_matrix';
        } finally {
            $db->rollBack();
        }
        $this->assertCount(55, $passed);
        foreach (['activity_groups', 'activity_group_trainers', 'activity_group_schedules', 'activity_classes', 'activity_class_trainers'] as $table) {
            $this->assertSame(0, $db->table($table)->count());
        }
    }

    public function test_model_relationships_enum_defaults_and_temporal_casts(): void
    {
        config()->set('app.locale', 'ar');
        app()->setLocale('ar');
        $activity = Activity::query()->create([
            'name' => 'Synthetic model activity',
            'supports_hourly' => false,
            'supports_subscription' => true,
            'monthly_price' => '100.00',
        ]);
        $job = DB::table('jobs')->insertGetId(['name' => 'Synthetic unrelated job']);
        $employee = Employee::query()->findOrFail(DB::table('employees')->insertGetId([
            'job_id' => $job, 'name' => 'Synthetic employee', 'attendance_type' => 2,
        ]));
        $group = $activity->groups()->create([
            'name' => 'Synthetic model group', 'capacity' => 15, 'start_date' => '2027-01-03',
        ]);
        $trainer = new ActivityGroupTrainer(['effective_from' => '2027-01-03']);
        $trainer->group()->associate($group);
        $trainer->employee()->associate($employee);
        $trainer->saveOrFail();
        $schedule = new ActivityGroupSchedule([
            'day_of_week' => DayOfWeek::SUNDAY, 'start_time' => '10:00:00', 'end_time' => '11:00:00',
            'effective_from' => '2027-01-03',
        ]);
        $schedule->group()->associate($group);
        $schedule->slot_key = 'd57ea6d6-463b-4d85-a37f-4475b8d25f87';
        $schedule->saveOrFail();
        $class = new ActivityClass(['starts_at' => '2027-01-03 08:00:00', 'ends_at' => '2027-01-03 09:00:00']);
        $class->group()->associate($group);
        $class->schedule()->associate($schedule);
        $class->slot_key = $schedule->slot_key;
        $class->occurrence_week = '2027-01-03';
        $class->saveOrFail();
        $assignment = new ActivityClassTrainer;
        $assignment->activityClass()->associate($class);
        $assignment->employee()->associate($employee);
        $assignment->saveOrFail();
        $group = ActivityGroup::query()->with(['activity', 'trainers.employee', 'schedules', 'classes.trainers.employee'])->findOrFail($group->id);
        $this->assertTrue($group->is_active);
        $this->assertSame(15, $group->capacity);
        $this->assertSame('2027-01-03', $group->start_date->toDateString());
        $this->assertNull($group->end_date);
        $this->assertSame($activity->id, $group->activity->id);
        $this->assertSame($employee->id, $group->trainers->sole()->employee->id);
        $this->assertSame(DayOfWeek::SUNDAY, $group->schedules->sole()->day_of_week);
        $this->assertSame('10:00:00', $group->schedules->sole()->start_time);
        $actual = $group->classes->sole();
        $this->assertSame(ClassStatus::SCHEDULED, $actual->status);
        $this->assertFalse($actual->is_exceptional);
        $this->assertSame($schedule->id, $actual->schedule->id);
        $this->assertSame('2027-01-03 08:00:00', $actual->starts_at->format('Y-m-d H:i:s'));
        $this->assertSame('UTC', $actual->starts_at->getTimezone()->getName());
        $this->assertSame($employee->id, $actual->trainers->sole()->employee->id);
        $this->assertSame($actual->id, $assignment->fresh()->activityClass->id);
        $this->assertSame(range(0, 6), array_map(static fn (DayOfWeek $day): int => $day->value, DayOfWeek::cases()));
        $this->assertSame([0, 1, 2], array_map(static fn (ClassStatus $status): int => $status->value, ClassStatus::cases()));
        $this->assertSame('الأحد', DayOfWeek::SUNDAY->label());
        $this->assertSame('مجدولة', ClassStatus::SCHEDULED->label());
    }

    private function emit(string $label, array $data): void
    {
        fwrite(STDOUT, $label.' '.json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE).PHP_EOL);
    }

    private function reject(string $label, Closure $operation, int|array $code, string|array|null $constraint = null): void
    {
        try {
            $operation();
        } catch (QueryException $failure) {
            $actual = (int) ($failure->errorInfo[1] ?? 0);
            $this->assertContains($actual, (array) $code, $label);
            if ($constraint !== null) {
                $this->assertStringContainsString((string) $constraint, (string) ($failure->errorInfo[2] ?? ''), $label);
            }

            return;
        }
        $this->fail('Unexpected accepted invalid fixture: '.$label);
    }
}
