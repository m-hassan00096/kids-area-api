<?php

namespace Tests\Feature;

use Closure;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Tests\Support\ClassExceptionFixtureMigrations;

class ClassExceptionsSchemaTest extends IdentityDatabaseTestCase
{
    protected function fixtureMigrationPaths(): array
    {
        return ClassExceptionFixtureMigrations::full();
    }

    public function test_fresh_schema_has_only_approved_additive_columns_tables_and_constraints(): void
    {
        $this->assertSame(array_map(static fn (string $path): string => basename($path, '.php'), ClassExceptionFixtureMigrations::full()), DB::table('migrations')->orderBy('id')->pluck('migration')->all());
        $this->assertEqualsCanonicalizing([...ClassExceptionFixtureMigrations::LEGACY_TABLES, ...ClassExceptionFixtureMigrations::EXCEPTION_TABLES], DB::table('information_schema.TABLES')->whereRaw('TABLE_SCHEMA=DATABASE()')->pluck('TABLE_NAME')->all());

        $expected = [
            'activity_classes' => ['id', 'group_id', 'schedule_id', 'slot_key', 'occurrence_week', 'starts_at', 'ends_at', 'status', 'is_exceptional', 'created_at', 'updated_at', 'revision'],
            'activity_class_changes' => ['id', 'class_id', 'actor_user_id', 'operation', 'reason', 'before_revision', 'after_revision', 'before_starts_at', 'before_ends_at', 'after_starts_at', 'after_ends_at', 'before_status', 'after_status', 'is_compensable', 'occurred_at'],
            'activity_class_change_trainers' => ['id', 'change_id', 'employee_id', 'was_assigned', 'is_assigned'],
            'activity_class_command_receipts' => ['id', 'actor_user_id', 'operation', 'context_id', 'key_hash', 'request_hash', 'target_is_exceptional', 'result_class_id', 'occurred_at'],
        ];
        $indexes = [
            'activity_classes' => ['PRIMARY' => ['id'], 'ix_ac_group_start' => ['group_id', 'starts_at'], 'ix_ac_schedule' => ['group_id', 'schedule_id', 'slot_key'], 'ix_ac_start_status' => ['starts_at', 'status'], 'uq_ac_occurrence' => ['group_id', 'slot_key', 'occurrence_week']],
            'activity_class_changes' => ['PRIMARY' => ['id'], 'ix_acc_actor' => ['actor_user_id', 'id'], 'uq_acc_class_revision' => ['class_id', 'after_revision']],
            'activity_class_change_trainers' => ['PRIMARY' => ['id'], 'ix_acct_employee' => ['employee_id', 'change_id'], 'uq_acct_change_employee' => ['change_id', 'employee_id']],
            'activity_class_command_receipts' => ['PRIMARY' => ['id'], 'uq_accr_scope' => ['actor_user_id', 'operation', 'context_id', 'key_hash']],
        ];
        $checks = [
            'activity_classes' => ['chk_ac_identity', 'chk_ac_revision', 'chk_ac_status', 'chk_ac_time', 'chk_ac_week'],
            'activity_class_changes' => ['chk_acc_after_interval', 'chk_acc_before_shape', 'chk_acc_compensation', 'chk_acc_operation', 'chk_acc_reason', 'chk_acc_revision', 'chk_acc_transition', 'chk_acc_unchanged_interval'],
            'activity_class_change_trainers' => ['chk_acct_membership'],
            'activity_class_command_receipts' => ['chk_accr_kind', 'chk_accr_operation', 'chk_accr_result', 'chk_accr_scope'],
        ];
        $foreignKeys = [
            'activity_classes' => ['fk_ac_group' => [['group_id', 'activity_groups', 'id']], 'fk_ac_schedule' => [['group_id', 'activity_group_schedules', 'group_id'], ['schedule_id', 'activity_group_schedules', 'id'], ['slot_key', 'activity_group_schedules', 'slot_key']]],
            'activity_class_changes' => ['fk_acc_actor' => [['actor_user_id', 'users', 'id']], 'fk_acc_class' => [['class_id', 'activity_classes', 'id']]],
            'activity_class_change_trainers' => ['fk_acct_change' => [['change_id', 'activity_class_changes', 'id']], 'fk_acct_employee' => [['employee_id', 'employees', 'id']]],
            'activity_class_command_receipts' => [],
        ];
        foreach ($expected as $table => $names) {
            $columns = DB::select('SELECT COLUMN_NAME AS name, COLUMN_TYPE AS type, IS_NULLABLE AS nullable, COLUMN_DEFAULT AS default_value, COLLATION_NAME AS collation_name FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=? ORDER BY ORDINAL_POSITION', [$table]);
            $this->assertSame($names, array_column($columns, 'name'));
            $metadata = [];
            foreach ($columns as $column) {
                $metadata[$column->name] = [$column->type, $column->nullable, $column->default_value, $column->collation_name];
                if ($column->name === 'id' || str_ends_with($column->name, '_id')) {
                    $this->assertSame('bigint unsigned', $column->type);
                }
            }
            $actualIndexes = [];
            foreach (DB::select('SELECT INDEX_NAME AS name, NON_UNIQUE AS non_unique, COLUMN_NAME AS column_name, SUB_PART AS prefix_length FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=? ORDER BY INDEX_NAME, SEQ_IN_INDEX', [$table]) as $index) {
                $actualIndexes[$index->name][] = $index->column_name;
                $this->assertSame(str_starts_with($index->name, 'ix_') ? 1 : 0, (int) $index->non_unique);
                $this->assertNull($index->prefix_length);
            }
            // Index-name order is not a schema invariant; column order within each index is.
            $expectedIndexes = $indexes[$table];
            ksort($expectedIndexes, SORT_STRING);
            ksort($actualIndexes, SORT_STRING);
            $this->assertSame($expectedIndexes, $actualIndexes);
            $actualChecks = DB::select("SELECT CONSTRAINT_NAME AS name, ENFORCED AS enforced FROM information_schema.TABLE_CONSTRAINTS WHERE CONSTRAINT_SCHEMA=DATABASE() AND TABLE_NAME=? AND CONSTRAINT_TYPE='CHECK' ORDER BY CONSTRAINT_NAME", [$table]);
            $this->assertSame($checks[$table], array_column($actualChecks, 'name'));
            foreach ($actualChecks as $check) {
                $this->assertSame('YES', $check->enforced);
            }
            $actualFks = [];
            foreach (DB::select('SELECT k.CONSTRAINT_NAME AS name,k.COLUMN_NAME AS child,k.REFERENCED_TABLE_NAME AS parent,k.REFERENCED_COLUMN_NAME AS parent_column,r.DELETE_RULE AS delete_rule,r.UPDATE_RULE AS update_rule FROM information_schema.KEY_COLUMN_USAGE k JOIN information_schema.REFERENTIAL_CONSTRAINTS r ON r.CONSTRAINT_SCHEMA=k.CONSTRAINT_SCHEMA AND r.TABLE_NAME=k.TABLE_NAME AND r.CONSTRAINT_NAME=k.CONSTRAINT_NAME WHERE k.CONSTRAINT_SCHEMA=DATABASE() AND k.TABLE_NAME=? AND k.REFERENCED_TABLE_NAME IS NOT NULL ORDER BY k.CONSTRAINT_NAME,k.ORDINAL_POSITION', [$table]) as $fk) {
                $actualFks[$fk->name][] = [$fk->child, $fk->parent, $fk->parent_column];
                $this->assertSame('RESTRICT', $fk->delete_rule);
                $this->assertSame('RESTRICT', $fk->update_rule);
            }
            $this->assertSame($foreignKeys[$table], $actualFks);
            $this->assertSame('InnoDB', DB::table('information_schema.TABLES')->whereRaw('TABLE_SCHEMA=DATABASE()')->where('TABLE_NAME', $table)->value('ENGINE'));
            $this->assertSame('utf8mb4_unicode_ci', DB::table('information_schema.TABLES')->whereRaw('TABLE_SCHEMA=DATABASE()')->where('TABLE_NAME', $table)->value('TABLE_COLLATION'));
            $this->assertSame(0, DB::table($table)->count());
            if ($table === 'activity_classes') {
                $this->assertSame(['bigint unsigned', 'NO', '1', null], $metadata['revision']);
            }
            if ($table === 'activity_class_changes') {
                $this->assertSame(['varchar(500)', 'NO', null, 'utf8mb4_unicode_ci'], $metadata['reason']);
                $this->assertSame(['datetime(6)', 'NO', null, null], $metadata['occurred_at']);
                foreach (['before_revision', 'before_starts_at', 'before_ends_at', 'before_status', 'is_compensable'] as $column) {
                    $this->assertSame('YES', $metadata[$column][1]);
                }
            }
            if ($table === 'activity_class_command_receipts') {
                $this->assertSame(['binary(32)', 'NO', null, null], $metadata['key_hash']);
                $this->assertSame(['binary(32)', 'NO', null, null], $metadata['request_hash']);
            }
            fwrite(STDOUT, 'F04_SCHEMA '.json_encode(['table' => $table, 'columns' => $metadata, 'indexes' => $actualIndexes, 'checks' => $checks[$table], 'foreignKeys' => $actualFks], JSON_THROW_ON_ERROR).PHP_EOL);
        }
    }

    public function test_native_revision_history_and_receipt_constraints_preserve_real_dependencies(): void
    {
        $db = DB::connection();
        $db->beginTransaction();
        try {
            $actor = $db->table('users')->insertGetId(['name' => 'Synthetic actor', 'username' => 'fixture.actor', 'password' => 'synthetic-not-a-login']);
            $otherActor = $db->table('users')->insertGetId(['name' => 'Synthetic receipt actor', 'username' => 'fixture.receipt', 'password' => 'synthetic-not-a-login']);
            $job = $db->table('jobs')->insertGetId(['name' => 'Synthetic trainer job']);
            $trainer = $db->table('employees')->insertGetId(['job_id' => $job, 'name' => 'Synthetic trainer', 'attendance_type' => 2]);
            $activity = $db->table('activities')->insertGetId(['name' => 'Synthetic activity', 'supports_hourly' => 0, 'supports_subscription' => 1, 'monthly_price' => '100.00']);
            $group = $db->table('activity_groups')->insertGetId(['activity_id' => $activity, 'name' => 'Synthetic group', 'start_date' => '2027-01-03']);
            $slot = 'd57ea6d6-463b-4d85-a37f-4475b8d25f87';
            $schedule = $db->table('activity_group_schedules')->insertGetId(['group_id' => $group, 'slot_key' => $slot, 'day_of_week' => 0, 'start_time' => '10:00:00', 'end_time' => '11:00:00', 'effective_from' => '2027-01-03']);
            $ordinary = ['group_id' => $group, 'schedule_id' => $schedule, 'slot_key' => $slot, 'occurrence_week' => '2027-01-03', 'starts_at' => '2027-01-03 10:00:00', 'ends_at' => '2027-01-03 11:00:00'];
            $pristine = $db->table('activity_classes')->insertGetId($ordinary);
            $class = $db->table('activity_classes')->insertGetId(array_replace($ordinary, ['schedule_id' => null, 'slot_key' => null, 'occurrence_week' => null, 'is_exceptional' => 1]));
            $this->assertSame(1, (int) $db->table('activity_classes')->where('id', $class)->value('revision'));
            $this->reject(fn () => $db->table('activity_classes')->where('id', $class)->update(['revision' => 0]), 3819, 'chk_ac_revision');
            $this->reject(fn () => $db->table('activity_classes')->where('id', $class)->update(['revision' => null]), 1048);
            $this->assertSame(1, $db->table('activity_classes')->where('id', $class)->update(['revision' => 9007199254740991]));
            $this->reject(fn () => $db->table('activity_classes')->where('id', $class)->update(['revision' => 9007199254740992]), 3819, 'chk_ac_revision');
            $this->assertSame(1, $db->table('activity_classes')->where('id', $class)->update(['revision' => 1]));

            $event = [
                'class_id' => $class, 'actor_user_id' => $actor, 'operation' => 1, 'reason' => 'سبب اصطناعي',
                'before_revision' => null, 'after_revision' => 1, 'before_starts_at' => null, 'before_ends_at' => null,
                'after_starts_at' => $ordinary['starts_at'], 'after_ends_at' => $ordinary['ends_at'],
                'before_status' => null, 'after_status' => 0, 'is_compensable' => null, 'occurred_at' => '2027-01-01 12:00:00.123456',
            ];
            $change = $db->table('activity_class_changes')->insertGetId($event);
            $this->assertSame('2027-01-01 12:00:00.123456', $db->table('activity_class_changes')->where('id', $change)->value('occurred_at'));
            $this->reject(fn () => $db->table('activity_class_changes')->insert($event), 1062, 'uq_acc_class_revision');
            $next = array_replace($event, ['operation' => 2, 'before_revision' => 1, 'after_revision' => 2, 'before_starts_at' => $ordinary['starts_at'], 'before_ends_at' => $ordinary['ends_at'], 'before_status' => 0, 'after_starts_at' => '2027-01-04 10:00:00', 'after_ends_at' => '2027-01-04 11:00:00']);
            foreach ([
                [['before_revision' => null], 'chk_acc_before_shape'],
                [['before_status' => null], 'chk_acc_before_shape'],
                [['before_starts_at' => null], 'chk_acc_before_shape'],
                [['before_ends_at' => null], 'chk_acc_before_shape'],
                [['after_revision' => 4], 'chk_acc_revision'],
                [['reason' => ''], 'chk_acc_reason'],
                [['after_status' => 2], 'chk_acc_transition'],
                [['is_compensable' => 0], 'chk_acc_compensation'],
            ] as [$delta, $constraint]) {
                // A null before_revision violates two named CHECKs; the
                // server may report either first, but must reject it.
                $this->reject(fn () => $db->table('activity_class_changes')->insert(array_replace($next, $delta)), 3819, array_key_exists('before_revision', $delta) ? null : $constraint);
            }
            $this->reject(fn () => $db->table('activity_class_changes')->insert(array_replace($next, ['actor_user_id' => 999999])), 1452, 'fk_acc_actor');
            $this->reject(fn () => $db->table('activity_class_changes')->insert(array_replace($next, ['class_id' => 999999])), 1452, 'fk_acc_class');
            $cancel = array_replace($next, ['operation' => 4, 'after_status' => 2, 'after_starts_at' => $ordinary['starts_at'], 'after_ends_at' => $ordinary['ends_at']]);
            $this->reject(fn () => $db->table('activity_class_changes')->insert($cancel), 3819, 'chk_acc_compensation');
            $this->reject(fn () => $db->table('activity_class_changes')->insert(array_replace($cancel, ['is_compensable' => 2])), 3819, 'chk_acc_compensation');
            $this->reject(fn () => $db->table('activity_class_changes')->insert(array_replace($cancel, ['is_compensable' => 0, 'after_ends_at' => '2027-01-03 12:00:00'])), 3819, 'chk_acc_unchanged_interval');
            $db->table('activity_classes')->where('id', $class)->update(['status' => 2, 'revision' => 2]);
            $cancelId = $db->table('activity_class_changes')->insertGetId(array_replace($cancel, ['is_compensable' => 0]));

            $link = ['change_id' => $change, 'employee_id' => $trainer, 'was_assigned' => 0, 'is_assigned' => 1];
            $db->table('activity_class_change_trainers')->insert($link);
            $db->table('activity_class_change_trainers')->insert(array_replace($link, ['change_id' => $cancelId, 'was_assigned' => 1]));
            $this->reject(fn () => $db->table('activity_class_change_trainers')->insert($link), 1062, 'uq_acct_change_employee');
            $this->reject(fn () => $db->table('activity_class_change_trainers')->insert(array_replace($link, ['employee_id' => 999999])), 1452, 'fk_acct_employee');
            $this->reject(fn () => $db->table('activity_class_change_trainers')->insert(array_replace($link, ['change_id' => 999999])), 1452, 'fk_acct_change');
            $this->reject(fn () => $db->table('activity_class_change_trainers')->where('change_id', $change)->update(['is_assigned' => 0]), 3819, 'chk_acct_membership');
            $this->reject(fn () => $db->table('activity_class_change_trainers')->where('change_id', $change)->update(['was_assigned' => 2]), 3819, 'chk_acct_membership');
            $this->reject(fn () => $db->table('activity_classes')->where('id', $class)->delete(), 1451, 'fk_acc_class');
            $this->reject(fn () => $db->table('users')->where('id', $actor)->delete(), 1451, 'fk_acc_actor');
            $this->reject(fn () => $db->table('employees')->where('id', $trainer)->delete(), 1451, 'fk_acct_employee');
            $this->reject(fn () => $db->table('activity_class_changes')->where('id', $change)->delete(), 1451, 'fk_acct_change');

            $receipt = ['actor_user_id' => $otherActor, 'operation' => 2, 'context_id' => $pristine, 'key_hash' => hash('sha256', 'synthetic-key', true), 'request_hash' => hash('sha256', 'synthetic-request', true), 'target_is_exceptional' => 0, 'result_class_id' => null, 'occurred_at' => '2027-01-01 12:00:00.123456'];
            $receiptId = $db->table('activity_class_command_receipts')->insertGetId($receipt);
            $this->assertSame($receipt['key_hash'], $db->table('activity_class_command_receipts')->where('id', $receiptId)->value('key_hash'));
            $this->reject(fn () => $db->table('activity_class_command_receipts')->insert($receipt), 1062, 'uq_accr_scope');
            foreach ([
                [['context_id' => 0], 'chk_accr_scope'],
                [['actor_user_id' => 0], 'chk_accr_scope'],
                [['operation' => 9], 'chk_accr_operation'],
                [['target_is_exceptional' => 2], 'chk_accr_kind'],
                [['operation' => 1, 'target_is_exceptional' => 1], 'chk_accr_result'],
                [['operation' => 1, 'target_is_exceptional' => 1, 'result_class_id' => 0], 'chk_accr_result'],
                [['result_class_id' => $class], 'chk_accr_result'],
            ] as $i => [$delta, $constraint]) {
                // Invalid operation can violate the result CHECK too.
                $this->reject(fn () => $db->table('activity_class_command_receipts')->insert(array_replace($receipt, ['key_hash' => hash('sha256', 'bad-key-'.$i, true)], $delta)), 3819, isset($delta['operation']) && $delta['operation'] === 9 ? null : $constraint);
            }
            $db->table('activity_class_command_receipts')->insert(array_replace($receipt, ['actor_user_id' => $actor]));
            $db->table('activity_class_command_receipts')->insert(array_replace($receipt, ['operation' => 3]));
            $db->table('activity_class_command_receipts')->insert(array_replace($receipt, ['context_id' => $class]));
            $db->table('activity_class_command_receipts')->insert(array_replace($receipt, ['operation' => 1, 'context_id' => $group, 'target_is_exceptional' => 1, 'result_class_id' => $class]));
            // No-op logical identifiers deliberately do not prevent genuine
            // disposable class or receipt-only actor deletion.
            $this->assertSame(1, $db->table('activity_classes')->where('id', $pristine)->delete());
            $this->assertSame(1, $db->table('users')->where('id', $otherActor)->delete());
            $this->assertSame(5, $db->table('activity_class_command_receipts')->count());
            $this->assertSame(2, $db->table('activity_class_changes')->count());
            $this->assertSame(2, $db->table('activity_class_change_trainers')->count());
            fwrite(STDOUT, 'F04_NATIVE_CONSTRAINTS '.json_encode(['revisionBounds' => true, 'nativeCheckUniqueFk' => true, 'historyRestrictsRealReferences' => true, 'receiptLogicalScope' => true], JSON_THROW_ON_ERROR).PHP_EOL);
        } finally {
            $db->rollBack();
        }
    }

    private function reject(Closure $write, int $errno, ?string $constraint = null): void
    {
        try {
            $write();
            $this->fail('Expected native MySQL rejection.');
        } catch (QueryException $failure) {
            $this->assertSame($errno, (int) $failure->errorInfo[1]);
            if ($constraint !== null) {
                $this->assertStringContainsString($constraint, (string) $failure->errorInfo[2]);
            }
        }
    }
}
