<?php

namespace Tests\Feature;

use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Modules\Employees\Enums\CompensationType;
use Modules\Employees\Enums\ContractStatus;
use Modules\Employees\Models\Employee;
use Modules\Employees\Models\EmploymentContract;
use Modules\Identity\Models\User;

class EmploymentContractSchemaTest extends IdentityDatabaseTestCase
{
    public function test_actual_migration_matches_verified_contract_schema(): void
    {
        $this->assertSame(21, DB::table('migrations')->count());
        $this->assertSame('2026_11_30_000016_create_employment_contracts_table', DB::table('migrations')->orderBy('id')->offset(15)->limit(1)->value('migration'));
        $this->assertSame(0, DB::table('employment_contracts')->count());
        $this->assertSame(0, DB::table('permissions')->count());
        $this->assertSame(0, DB::table('identity_feature_provisions')->count());
        $db = DB::connection();
        $table = $db->selectOne("SELECT ENGINE AS engine, TABLE_COLLATION AS collation_name FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'employment_contracts'");
        $this->assertSame('InnoDB', $table->engine);
        $this->assertSame('utf8mb4_unicode_ci', $table->collation_name);
        $columns = $db->select("SELECT COLUMN_NAME AS name, COLUMN_TYPE AS type, IS_NULLABLE AS nullable, COLUMN_DEFAULT AS default_value FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'employment_contracts' ORDER BY ORDINAL_POSITION");
        $actual = [];
        foreach ($columns as $column) {
            $actual[$column->name] = [$column->type, $column->nullable];
        }
        $expected = [
            'id' => ['bigint unsigned', 'NO'],
            'employee_id' => ['bigint unsigned', 'NO'],
            'compensation_type' => ['tinyint unsigned', 'NO'],
            'monthly_salary' => ['decimal(12,2)', 'YES'],
            'class_rate' => ['decimal(12,2)', 'YES'],
            'start_date' => ['date', 'NO'],
            'end_date' => ['date', 'YES'],
            'notes' => ['text', 'YES'],
            'termination_reason' => ['text', 'YES'],
            'version' => ['int unsigned', 'NO'],
            'created_by_user_id' => ['bigint unsigned', 'NO'],
            'updated_by_user_id' => ['bigint unsigned', 'YES'],
            'created_at' => ['timestamp', 'NO'],
            'updated_at' => ['timestamp', 'NO'],
        ];
        $this->assertTrue($actual === $expected && (string) $columns[9]->default_value === '1', 'Candidate columns/default mismatch.');
        $indexes = $db->select("SELECT INDEX_NAME AS name, NON_UNIQUE AS non_unique, COLUMN_NAME AS column_name FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'employment_contracts' ORDER BY INDEX_NAME, SEQ_IN_INDEX");
        $indexMap = [];
        foreach ($indexes as $index) {
            $indexMap[$index->name][] = [$index->column_name, (int) $index->non_unique];
        }
        ksort($indexMap, SORT_STRING);
        $expectedIndexes = [
            'PRIMARY' => [['id', 0]],
            'ix_contracts_created_by' => [['created_by_user_id', 1]],
            'ix_contracts_updated_by' => [['updated_by_user_id', 1]],
            'uq_contracts_employee_start' => [['employee_id', 0], ['start_date', 0]],
        ];
        $this->assertTrue($indexMap === $expectedIndexes, 'Candidate indexes mismatch.');
        $fks = $db->select("SELECT CONSTRAINT_NAME AS name, REFERENCED_TABLE_NAME AS parent, DELETE_RULE AS delete_rule, UPDATE_RULE AS update_rule FROM information_schema.REFERENTIAL_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'employment_contracts' ORDER BY CONSTRAINT_NAME");
        $this->assertTrue(count($fks) === 3, 'Candidate FK count mismatch.');
        $fkMap = [];
        foreach ($fks as $fk) {
            $fkMap[$fk->name] = $fk->parent;
            $this->assertTrue($fk->delete_rule === 'RESTRICT' && $fk->update_rule === 'RESTRICT', 'Candidate FK rule mismatch.');
        }
        $this->assertTrue($fkMap === ['fk_contracts_created_by' => 'users', 'fk_contracts_employee' => 'employees', 'fk_contracts_updated_by' => 'users'], 'Candidate FK target mismatch.');
        $checks = $db->select("SELECT CONSTRAINT_NAME AS name, ENFORCED AS enforced FROM information_schema.TABLE_CONSTRAINTS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'employment_contracts' AND CONSTRAINT_TYPE = 'CHECK' ORDER BY CONSTRAINT_NAME");
        $this->assertTrue(array_map(static fn (object $row): string => $row->name, $checks) === ['chk_contracts_compensation', 'chk_contracts_dates', 'chk_contracts_notes_length', 'chk_contracts_reason', 'chk_contracts_type', 'chk_contracts_version'], 'Candidate CHECK inventory mismatch.');
        foreach ($checks as $check) {
            $this->assertTrue($check->enforced === 'YES', 'Candidate CHECK not enforced.');
        }
        $columnsByName = $db->select("SELECT CONSTRAINT_NAME AS name, COLUMN_NAME AS source, REFERENCED_COLUMN_NAME AS target FROM information_schema.KEY_COLUMN_USAGE WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'employment_contracts' AND REFERENCED_TABLE_NAME IS NOT NULL ORDER BY CONSTRAINT_NAME");
        $this->assertSame(['created_by_user_id', 'employee_id', 'updated_by_user_id'], array_column($columnsByName, 'source'));
        $this->assertSame(['id', 'id', 'id'], array_column($columnsByName, 'target'));
    }

    public function test_actual_contract_table_rejects_invalid_writes(): void
    {
        $db = DB::connection();
        $passed = [];
        $db->beginTransaction();
        try {
            $actor = $db->table('users')->insertGetId(['name' => 'Synthetic actor', 'username' => 'contract.fixture', 'password' => 'synthetic-not-a-login']);
            $job = $db->table('jobs')->insertGetId(['name' => 'Synthetic contract job']);
            $employee = $db->table('employees')->insertGetId(['job_id' => $job, 'name' => 'Synthetic employee', 'attendance_type' => 1]);
            $other = $db->table('employees')->insertGetId(['job_id' => $job, 'name' => 'Synthetic other', 'attendance_type' => 2]);
            $valid = [
                'employee_id' => $employee,
                'compensation_type' => 1,
                'monthly_salary' => '4000.00',
                'class_rate' => null,
                'start_date' => '2027-01-01',
                'end_date' => '2027-01-31',
                'notes' => null,
                'termination_reason' => null,
                'created_by_user_id' => $actor,
                'updated_by_user_id' => null,
                'created_at' => '2026-11-30 12:00:00',
                'updated_at' => '2026-11-30 12:00:00',
            ];
            $insert = static fn (array $fields = []): int => $db->table('employment_contracts')->insertGetId(array_replace($valid, $fields));
            $first = $insert();
            $second = $insert(['compensation_type' => 2, 'monthly_salary' => null, 'class_rate' => '0.01', 'start_date' => '2027-02-01', 'end_date' => '2027-02-01']);
            $third = $insert(['compensation_type' => 3, 'monthly_salary' => '9999999999.99', 'class_rate' => '150.00', 'start_date' => '2027-03-01', 'end_date' => null, 'notes' => str_repeat('ع', 2000), 'updated_by_user_id' => $actor]);
            $insert(['employee_id' => $other]);
            $row = $db->table('employment_contracts')->where('id', $third)->first();
            $this->assertTrue($row->monthly_salary === '9999999999.99' && $row->class_rate === '150.00'
                && (int) $row->version === 1 && $row->end_date === null && mb_strlen($row->notes) === 2000, 'Exact monetary/default/text round-trip failed.');
            $passed[] = 'valid_three_types_one_day_open_end_distinct_employee_exact_decimal';
            $reject = function (string $label, array $fields, int|array $code, string|array|null $constraint = null) use ($insert, &$passed): void {
                $this->reject($label, static fn () => $insert(array_replace(['start_date' => '2028-01-01', 'end_date' => '2028-01-31'], $fields)), $code, $constraint);
                $passed[] = $label;
            };
            // An invalid enum violates both reviewed CHECKs. MySQL can report either
            // first; still require 3819 and one of these exact named constraints.
            $reject('invalid_type', ['compensation_type' => 4], 3819, ['chk_contracts_type', 'chk_contracts_compensation']);
            $reject('fixed_missing_amount', ['monthly_salary' => null], 3819, 'chk_contracts_compensation');
            $reject('fixed_zero_amount', ['monthly_salary' => '0.00'], 3819, 'chk_contracts_compensation');
            $reject('fixed_negative_amount', ['monthly_salary' => '-1.00'], 3819, 'chk_contracts_compensation');
            $reject('fixed_unused_class_rate', ['class_rate' => '1.00'], 3819, 'chk_contracts_compensation');
            $reject('class_missing_rate', ['compensation_type' => 2, 'monthly_salary' => null], 3819, 'chk_contracts_compensation');
            $reject('class_unused_salary', ['compensation_type' => 2, 'class_rate' => '1.00'], 3819, 'chk_contracts_compensation');
            $reject('class_zero_rate', ['compensation_type' => 2, 'monthly_salary' => null, 'class_rate' => '0.00'], 3819, 'chk_contracts_compensation');
            $reject('combined_missing_rate', ['compensation_type' => 3], 3819, 'chk_contracts_compensation');
            $reject('combined_missing_salary', ['compensation_type' => 3, 'monthly_salary' => null, 'class_rate' => '1.00'], 3819, 'chk_contracts_compensation');
            $reject('combined_negative_rate', ['compensation_type' => 3, 'class_rate' => '-1.00'], 3819, 'chk_contracts_compensation');
            $reject('end_before_start', ['end_date' => '2027-12-31'], 3819, 'chk_contracts_dates');
            $reject('invalid_calendar_date', ['start_date' => '2028-02-30'], 1292);
            $reject('zero_date', ['start_date' => '0000-00-00'], 1292);
            $reject('missing_start', ['start_date' => null], 1048);
            $reject('amount_overflow', ['monthly_salary' => '10000000000.00'], 1264);
            $reject('zero_version', ['version' => 0], 3819, 'chk_contracts_version');
            $reject('long_notes', ['notes' => str_repeat('ع', 2001)], 3819, 'chk_contracts_notes_length');
            $reject('blank_reason', ['termination_reason' => '   '], 3819, 'chk_contracts_reason');
            $reject('long_reason', ['termination_reason' => str_repeat('ع', 2001)], 3819, 'chk_contracts_reason');
            $reject('missing_employee', ['employee_id' => 999999], 1452, 'fk_contracts_employee');
            $reject('missing_creator', ['created_by_user_id' => 999999], 1452, 'fk_contracts_created_by');
            $reject('missing_editor', ['updated_by_user_id' => 999999], 1452, 'fk_contracts_updated_by');
            $reject('duplicate_start', ['start_date' => '2027-01-01', 'end_date' => '2027-01-31'], 1062, 'uq_contracts_employee_start');
            $this->reject('restrict_employee_delete', static fn () => $db->table('employees')->where('id', $employee)->delete(), 1451, 'fk_contracts_employee');
            $this->reject('restrict_actor_delete', static fn () => $db->table('users')->where('id', $actor)->delete(), 1451);
            $this->reject('invalid_update', static fn () => $db->table('employment_contracts')->where('id', $first)->update(['monthly_salary' => null]), 3819, 'chk_contracts_compensation');
            $this->assertTrue($db->table('employment_contracts')->count() === 4 && $db->table('employment_contracts')->where('id', $second)->exists(), 'Invalid writes changed retained fixtures.');
            array_push($passed, 'restrict_employee_delete', 'restrict_actor_delete', 'invalid_update');
        } finally {
            $db->rollBack();
        }
        $this->assertCount(28, $passed);
        $this->assertSame(0, $db->table('employment_contracts')->count());
        $this->assertSame(0, $db->table('employees')->count());
        $this->assertSame(0, $db->table('users')->count());
    }

    public function test_models_casts_relations_hidden_fields_and_inclusive_status(): void
    {
        $actor = DB::table('users')->insertGetId(['name' => 'Synthetic actor', 'username' => 'contract.schema.actor', 'password' => 'synthetic-not-a-login']);
        $job = DB::table('jobs')->insertGetId(['name' => 'Synthetic contract job']);
        $employee = Employee::query()->findOrFail(DB::table('employees')->insertGetId(['name' => 'Synthetic employee', 'job_id' => $job, 'attendance_type' => 1]));
        $contract = new EmploymentContract([
            'compensation_type' => CompensationType::FIXED_PLUS_CLASS,
            'monthly_salary' => '9999999999.99',
            'class_rate' => '0.01',
            'start_date' => '2027-01-01',
            'end_date' => '2027-01-01',
            'notes' => 'Synthetic private notes',
        ]);
        $contract->creator()->associate(User::query()->findOrFail($actor));
        $contract->editor()->associate(User::query()->findOrFail($actor));
        $this->assertInstanceOf(EmploymentContract::class, $employee->contracts()->save($contract));
        $contract->refresh();
        $this->assertSame(CompensationType::FIXED_PLUS_CLASS, $contract->compensation_type);
        $this->assertSame('9999999999.99', $contract->monthly_salary);
        $this->assertSame('0.01', $contract->class_rate);
        $this->assertSame(1, $contract->version);
        $this->assertSame('2027-01-01', $contract->start_date->toDateString());
        $this->assertSame($employee->id, $contract->employee->id);
        $this->assertSame($actor, $contract->creator->id);
        $this->assertSame($actor, $contract->editor->id);
        $this->assertSame($contract->id, $employee->contracts()->sole()->id);
        $this->assertSame(ContractStatus::UPCOMING, $contract->statusOn('2026-12-31'));
        $this->assertSame(ContractStatus::ACTIVE, $contract->statusOn('2027-01-01'));
        $this->assertSame(ContractStatus::EXPIRED, $contract->statusOn('2027-01-02'));
        $this->assertSame(ContractStatus::ACTIVE, ContractStatus::forDates('2020-01-01', null, '2027-01-01'));
        $instant = CarbonImmutable::parse('2026-12-31 22:00:00', 'UTC');
        $this->assertSame(ContractStatus::UPCOMING, $contract->statusOn($instant->toDateString()));
        $this->assertSame(ContractStatus::ACTIVE, $contract->statusOn($instant->setTimezone('Africa/Cairo')->toDateString()));
        $this->assertSame([1, 2, 3], array_column(CompensationType::cases(), 'value'));
        $this->assertSame([1, 2, 3], array_column(ContractStatus::cases(), 'value'));
        $this->assertSame(['راتب شهري ثابت', 'أجر بالحصة', 'راتب ثابت + أجر بالحصة'], array_map(static fn (CompensationType $type): string => $type->label(), CompensationType::cases()));
        $this->assertSame(['مستقبلي', 'ساري', 'منتهي'], array_map(static fn (ContractStatus $status): string => $status->label(), ContractStatus::cases()));
        foreach (['employee_id', 'monthly_salary', 'class_rate', 'notes', 'termination_reason', 'created_by_user_id', 'updated_by_user_id', 'employee', 'creator', 'editor', 'status'] as $key) {
            $this->assertArrayNotHasKey($key, $contract->toArray());
        }
        $this->assertArrayNotHasKey('contracts', $employee->load('contracts')->toArray());
        foreach (['id', 'employee_id', 'version', 'termination_reason', 'created_by_user_id', 'updated_by_user_id'] as $key) {
            $this->assertFalse($contract->isFillable($key));
        }
    }

    private function reject(string $label, Closure $operation, int|array $code, string|array|null $constraint = null): void
    {
        try {
            $operation();
            $this->fail('Invalid contract accepted: '.$label);
        } catch (QueryException $failure) {
            $this->assertContains((int) ($failure->errorInfo[1] ?? 0), (array) $code, $label);
            if ($constraint !== null) {
                $matches = array_filter((array) $constraint, static fn (string $name): bool => str_contains((string) ($failure->errorInfo[2] ?? ''), $name));
                $this->assertNotEmpty($matches, $label);
            }
        }
    }
}
