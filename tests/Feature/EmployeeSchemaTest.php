<?php

namespace Tests\Feature;

use Closure;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Modules\Employees\Enums\AttendanceType;
use Modules\Employees\Enums\EmployeeStatus;
use Modules\Employees\Enums\JobStatus;
use Modules\Employees\Models\Employee;
use Modules\Employees\Models\Job;
use Modules\Employees\Providers\EmployeesServiceProvider;
use Modules\Identity\Models\User;
use Tests\Support\AuthenticationHttpServer;

class EmployeeSchemaTest extends IdentityDatabaseTestCase
{
    public function test_discovered_migrations_match_exact_verified_candidate_schema(): void
    {
        $this->assertInstanceOf(EmployeesServiceProvider::class, app()->getProvider(EmployeesServiceProvider::class));
        $this->assertSame(15, DB::table('migrations')->count());
        $this->assertSame([
            '2026_11_30_000014_create_jobs_table',
            '2026_11_30_000015_create_employees_table',
        ], DB::table('migrations')->orderByDesc('id')->limit(2)->pluck('migration')->reverse()->values()->all());
        $this->assertSame(0, DB::table('jobs')->count());
        $this->assertSame(0, DB::table('employees')->count());
        $this->assertSame(0, DB::table('permissions')->count());
        $this->assertSame(0, DB::table('identity_feature_provisions')->count());
        $db = DB::connection();

        $expectedIndexes = [
            'jobs' => ['PRIMARY' => [0, 'id'], 'uq_jobs_name' => [0, 'name']],
            'employees' => [
                'PRIMARY' => [0, 'id'],
                'ix_employees_job_id' => [1, 'job_id'],
                'uq_employees_phone' => [0, 'phone'],
                'uq_employees_photo_path' => [0, 'photo_path'],
                'uq_employees_user_id' => [0, 'user_id'],
            ],
        ];
        $expectedChecks = [
            'jobs' => ['chk_jobs_name', 'chk_jobs_status'],
            'employees' => ['chk_employees_attendance_type', 'chk_employees_name', 'chk_employees_notes', 'chk_employees_phone', 'chk_employees_status'],
        ];
        $expectedColumns = [
            'jobs' => [
                'id' => ['bigint unsigned', 'NO', null, null],
                'name' => ['varchar(255)', 'NO', 'utf8mb4_unicode_ci', null],
                'is_active' => ['tinyint unsigned', 'NO', null, '1'],
                'created_at' => ['timestamp', 'YES', null, null],
                'updated_at' => ['timestamp', 'YES', null, null],
            ],
            'employees' => [
                'id' => ['bigint unsigned', 'NO', null, null],
                'job_id' => ['bigint unsigned', 'NO', null, null],
                'user_id' => ['bigint unsigned', 'YES', null, null],
                'name' => ['varchar(255)', 'NO', 'utf8mb4_unicode_ci', null],
                'phone' => ['varchar(11)', 'YES', 'ascii_bin', null],
                'address' => ['varchar(500)', 'YES', 'utf8mb4_unicode_ci', null],
                'photo_path' => ['varchar(255)', 'YES', 'ascii_bin', null],
                'attendance_type' => ['tinyint unsigned', 'NO', null, null],
                'notes' => ['text', 'YES', 'utf8mb4_unicode_ci', null],
                'is_active' => ['tinyint unsigned', 'NO', null, '1'],
                'created_at' => ['timestamp', 'YES', null, null],
                'updated_at' => ['timestamp', 'YES', null, null],
            ],
        ];
        foreach ($expectedColumns as $table => $expected) {
            $columns = $db->table('information_schema.COLUMNS')->whereRaw('TABLE_SCHEMA = DATABASE()')->where('TABLE_NAME', $table)
                ->orderBy('ORDINAL_POSITION')->get(['COLUMN_NAME as name', 'COLUMN_TYPE as type', 'IS_NULLABLE as nullable', 'COLLATION_NAME as collation_name', 'COLUMN_DEFAULT as default_value', 'EXTRA as extra']);
            $actual = [];
            foreach ($columns as $column) {
                $actual[$column->name] = [$column->type, $column->nullable, $column->collation_name, $column->default_value === null ? null : (string) $column->default_value];
            }
            $this->assertTrue($actual === $expected && $columns->first()->extra === 'auto_increment', 'Unexpected column metadata: '.$table);
            $indexes = $db->table('information_schema.STATISTICS')->whereRaw('TABLE_SCHEMA = DATABASE()')->where('TABLE_NAME', $table)
                ->orderBy('INDEX_NAME')->orderBy('SEQ_IN_INDEX')->get(['INDEX_NAME as name', 'COLUMN_NAME as column_name', 'NON_UNIQUE as non_unique']);
            $actualIndexes = [];
            foreach ($indexes as $index) {
                $this->assertTrue(! isset($actualIndexes[$index->name]), 'Unexpected multi-column index.');
                $actualIndexes[$index->name] = [(int) $index->non_unique, $index->column_name];
            }
            // INFORMATION_SCHEMA ordering follows its own collation, not PHP key order.
            $expectedIndexSet = $expectedIndexes[$table];
            ksort($actualIndexes, SORT_STRING);
            ksort($expectedIndexSet, SORT_STRING);
            $this->assertTrue($actualIndexes === $expectedIndexSet, 'Unexpected indexes: '.$table);
            $checks = $db->table('information_schema.TABLE_CONSTRAINTS')->whereRaw('TABLE_SCHEMA = DATABASE()')->where('TABLE_NAME', $table)
                ->where('CONSTRAINT_TYPE', 'CHECK')->orderBy('CONSTRAINT_NAME')->get(['CONSTRAINT_NAME as name', 'ENFORCED as enforced']);
            $this->assertTrue($checks->pluck('name')->all() === $expectedChecks[$table]
                && $checks->every(static fn (object $check): bool => $check->enforced === 'YES'), 'Unexpected CHECK enforcement: '.$table);
            $metadata = $db->table('information_schema.TABLES')->whereRaw('TABLE_SCHEMA = DATABASE()')->where('TABLE_NAME', $table)
                ->first(['ENGINE as engine', 'TABLE_COLLATION as collation_name']);
            $this->assertTrue($metadata->engine === 'InnoDB' && $metadata->collation_name === 'utf8mb4_unicode_ci', 'Unexpected table engine/collation.');
        }
        $foreign = $db->table('information_schema.REFERENTIAL_CONSTRAINTS')->whereRaw('CONSTRAINT_SCHEMA = DATABASE()')->where('TABLE_NAME', 'employees')
            ->orderBy('CONSTRAINT_NAME')->get(['CONSTRAINT_NAME as name', 'REFERENCED_TABLE_NAME as parent', 'UPDATE_RULE as update_rule', 'DELETE_RULE as delete_rule']);
        $this->assertTrue($foreign->pluck('parent', 'name')->all() === ['fk_employees_job' => 'jobs', 'fk_employees_user' => 'users']
            && $foreign->every(static fn (object $key): bool => $key->update_rule === 'RESTRICT' && $key->delete_rule === 'RESTRICT'), 'Unexpected foreign key metadata.');
        $foreignColumns = $db->table('information_schema.KEY_COLUMN_USAGE')->whereRaw('CONSTRAINT_SCHEMA = DATABASE()')->where('TABLE_NAME', 'employees')
            ->whereIn('CONSTRAINT_NAME', ['fk_employees_job', 'fk_employees_user'])->orderBy('CONSTRAINT_NAME')
            ->get(['CONSTRAINT_NAME as name', 'COLUMN_NAME as source', 'REFERENCED_COLUMN_NAME as target']);
        $this->assertTrue($foreignColumns->pluck('source', 'name')->all() === ['fk_employees_job' => 'job_id', 'fk_employees_user' => 'user_id']
            && $foreignColumns->every(static fn (object $key): bool => $key->target === 'id'), 'Unexpected foreign key columns.');
    }

    public function test_actual_migrations_reject_invalid_writes_and_preserve_collation_and_literal_search(): void
    {
        $db = DB::connection();
        $job = static fn (string $name, array $fields = []): int => $db->table('jobs')->insertGetId(array_replace(['name' => $name], $fields));
        $employee = static fn (int $jobId, string $name, array $fields = []): int => $db->table('employees')->insertGetId(array_replace(['job_id' => $jobId, 'name' => $name, 'attendance_type' => 1], $fields));
        $observations = [];
        $literal = [];
        $passed = [];
        $db->beginTransaction();
        try {
            $a = $job('Synthetic active job');
            $b = $job('Synthetic inactive job', ['is_active' => 0]);
            $user = $db->table('users')->insertGetId(['name' => 'Synthetic account', 'username' => 'synthetic.preflight', 'password' => AuthenticationHttpServer::TEST_DUMMY]);
            $c = $employee($a, 'Synthetic same name');
            $d = $employee($b, 'Synthetic same name', ['attendance_type' => 2, 'is_active' => 0, 'notes' => str_repeat('ع', 2000)]);
            $e = $employee($a, 'Synthetic linked', ['user_id' => $user, 'phone' => '01234567890', 'photo_path' => str_repeat('a', 32).'.png']);
            $this->assertTrue((int) $db->table('jobs')->where('id', $a)->value('is_active') === 1
                && (int) $db->table('employees')->where('id', $c)->value('is_active') === 1
                && $db->table('employees')->whereNull('phone')->count() === 2
                && $db->table('employees')->whereNull('user_id')->count() === 2
                && $db->table('employees')->whereNull('photo_path')->count() === 2
                && $db->table('employees')->where('id', $e)->value('phone') === '01234567890'
                && (int) $db->table('employees')->where('id', $d)->value('attendance_type') === 2, 'Valid fixture values/defaults changed.');
            $passed = ['defaults', 'multiple_nullable_uniques', 'duplicate_employee_names_allowed', 'leading_zero_phone', 'valid_enum_and_notes_boundary'];
            $fixtureSnapshot = static fn (): array => [$db->table('jobs')->orderBy('id')->get()->all(), $db->table('employees')->orderBy('id')->get()->all(), $db->table('users')->orderBy('id')->get()->all()];
            $fixtureBefore = $fixtureSnapshot();
            $cases = [
                ['duplicate_job_active', fn () => $job('Synthetic active job'), 1062, 'uq_jobs_name'],
                ['duplicate_job_inactive', fn () => $job('Synthetic inactive job'), 1062, 'uq_jobs_name'],
                ['duplicate_job_update', fn () => $db->table('jobs')->where('id', $a)->update(['name' => 'Synthetic inactive job']), 1062, 'uq_jobs_name'],
                ['blank_job', fn () => $job('   '), 3819, 'chk_jobs_name'],
                ['invalid_job_status', fn () => $job('Synthetic other', ['is_active' => 2]), 3819, 'chk_jobs_status'],
                ['long_job_name', fn () => $job(str_repeat('x', 256)), 1406, null],
                ['duplicate_phone', fn () => $employee($a, 'Synthetic other', ['phone' => '01234567890']), 1062, 'uq_employees_phone'],
                ['duplicate_phone_update', fn () => $db->table('employees')->where('id', $d)->update(['phone' => '01234567890']), 1062, 'uq_employees_phone'],
                ['duplicate_user', fn () => $employee($a, 'Synthetic other', ['user_id' => $user]), 1062, 'uq_employees_user_id'],
                ['duplicate_photo', fn () => $employee($a, 'Synthetic other', ['photo_path' => str_repeat('a', 32).'.png']), 1062, 'uq_employees_photo_path'],
                ['short_phone', fn () => $employee($a, 'Synthetic other', ['phone' => '0123456789']), 3819, 'chk_employees_phone'],
                ['long_phone', fn () => $employee($a, 'Synthetic other', ['phone' => '012345678901']), 1406, null],
                ['letter_phone', fn () => $employee($a, 'Synthetic other', ['phone' => '0123456789a']), 3819, 'chk_employees_phone'],
                ['space_phone', fn () => $employee($a, 'Synthetic other', ['phone' => '01234 67890']), 3819, 'chk_employees_phone'],
                ['newline_phone', fn () => $employee($a, 'Synthetic other', ['phone' => "0123456789\n"]), 3819, 'chk_employees_phone'],
                ['non_ascii_phone', fn () => $employee($a, 'Synthetic other', ['phone' => '٠١٢٣٤٥٦٧٨٩٠']), [1366, 3854, 3988], null],
                ['blank_employee', fn () => $employee($a, '   '), 3819, 'chk_employees_name'],
                ['long_employee_name', fn () => $employee($a, str_repeat('x', 256)), 1406, null],
                ['invalid_attendance', fn () => $employee($a, 'Synthetic other', ['attendance_type' => 3]), 3819, 'chk_employees_attendance_type'],
                ['invalid_status', fn () => $employee($a, 'Synthetic other', ['is_active' => 2]), 3819, 'chk_employees_status'],
                ['long_notes', fn () => $employee($a, 'Synthetic other', ['notes' => str_repeat('ع', 2001)]), 3819, 'chk_employees_notes'],
                ['long_address', fn () => $employee($a, 'Synthetic other', ['address' => str_repeat('x', 501)]), 1406, null],
                ['missing_job', fn () => $employee(9999999, 'Synthetic other'), 1452, 'fk_employees_job'],
                ['missing_user', fn () => $employee($a, 'Synthetic other', ['user_id' => 9999999]), 1452, 'fk_employees_user'],
                ['restrict_job_delete', fn () => $db->table('jobs')->where('id', $b)->delete(), 1451, 'fk_employees_job'],
                ['restrict_job_update', fn () => $db->table('jobs')->where('id', $a)->update(['id' => 9999999]), 1451, 'fk_employees_job'],
                ['restrict_user_delete', fn () => $db->table('users')->where('id', $user)->delete(), 1451, 'fk_employees_user'],
                ['restrict_user_update', fn () => $db->table('users')->where('id', $user)->update(['id' => 9999999]), 1451, 'fk_employees_user'],
            ];
            foreach ($cases as [$label, $operation, $error, $constraint]) {
                $this->reject($label, $operation, $error, $constraint);
                $this->assertTrue($fixtureSnapshot() == $fixtureBefore, 'Invalid write changed fixture rows: '.$label);
                $passed[] = $label;
            }

            // Probe real equality and unique enforcement, including Arabic and Unicode.
            $pairs = [
                ['case', 'Alpha', 'alpha'], ['accent', 'Cafe', 'Café'],
                ['trailing_space', 'Tail', 'Tail '], ['canonical', 'Café', "Cafe\u{0301}"],
                ['arabic_diacritic', 'عمل', 'عَمَل'], ['alef_hamza', 'امل', 'أمل'],
                ['alef_madda', 'امل', 'آمل'], ['ya_maqsura', 'علي', 'على'],
                ['ta_marbuta', 'مدرسة', 'مدرسه'], ['tatweel', 'عمل', 'عـمل'],
                ['distinct', 'شيفت', 'حصص'],
            ];
            foreach ($pairs as $index => [$label, $left, $right]) {
                $left = 'Synthetic '.$index.' '.$left;
                $right = 'Synthetic '.$index.' '.$right;
                $first = $job($left);
                $equal = $db->table('jobs')->where('id', $first)->where('name', $right)->exists();
                $like = $db->table('jobs')->where('id', $first)->whereRaw("name LIKE ? ESCAPE '!'", [$right])->exists();
                if ($equal) {
                    $this->reject('collation_'.$label, fn () => $job($right), 1062, 'uq_jobs_name');
                } else {
                    $job($right);
                }
                $observations[] = ['case' => $label, 'equal' => $equal, 'like' => $like, 'uniqueConflict' => $equal];
            }
            $search = static function (int $jobId, string $term) use ($db): array {
                $pattern = '%'.strtr($term, ['!' => '!!', '%' => '!%', '_' => '!_']).'%';

                return $db->table('employees')->where('job_id', $jobId)->where('is_active', 1)
                    ->where(static function ($group) use ($pattern, $term): void {
                        $group->whereRaw("name LIKE ? ESCAPE '!'", [$pattern]);
                        if (preg_match('/\A[\x00-\x7F]*\z/', $term) === 1) {
                            $group->orWhereRaw("phone LIKE ? ESCAPE '!'", [$pattern]);
                        }
                    })->orderBy('id')->pluck('id')->map(static fn ($id): int => (int) $id)->all();
            };
            foreach (['%', '_', '!', '\\', ',', 'عينة'] as $index => $needle) {
                $j = $job('Synthetic search '.$index);
                $hit = $employee($j, 'Synthetic before '.$needle.' after');
                $employee($j, 'Synthetic inactive '.$needle, ['is_active' => 0]);
                $employee($j, 'Synthetic unrelated');
                $employee($b, 'Synthetic other job '.$needle);
                $this->assertTrue($search($j, $needle) === [$hit], 'Grouped literal employee search failed.');
                $literal[] = ['case' => 'name', 'needle' => $needle, 'matchedLiteral' => true];
            }
            $this->assertTrue($search($a, '345678') === [$e], 'Employee phone search failed.');
            $literal[] = ['case' => 'phone', 'matchedLiteral' => true];
            $this->assertCount(33, $passed);
            $this->assertCount(7, $literal);
            $this->assertSame([true, true, true, true, true, false, false, false, false, false, false], array_column($observations, 'equal'));
            $this->assertSame([true, true, false, false, false, false, false, false, false, false, false], array_column($observations, 'like'));
        } finally {
            $db->rollBack();
        }
        $this->assertSame(0, $db->table('jobs')->count());
        $this->assertSame(0, $db->table('employees')->count());
        $this->assertSame(0, $db->table('users')->count());
    }

    public function test_models_enum_labels_defaults_relationships_and_sensitive_keys(): void
    {
        $this->assertSame([0, 1], array_column(JobStatus::cases(), 'value'));
        $this->assertSame([0, 1], array_column(EmployeeStatus::cases(), 'value'));
        $this->assertSame([1, 2], array_column(AttendanceType::cases(), 'value'));
        $this->assertSame(['غير نشط', 'نشط'], array_map(static fn (JobStatus $case): string => $case->label(), JobStatus::cases()));
        $this->assertSame(['غير نشط', 'نشط'], array_map(static fn (EmployeeStatus $case): string => $case->label(), EmployeeStatus::cases()));
        $this->assertSame(['شيفت', 'حصص'], array_map(static fn (AttendanceType $case): string => $case->label(), AttendanceType::cases()));
        $job = Job::query()->create(['name' => 'Synthetic job']);
        $this->assertSame(['name'], $job->getFillable());
        $this->assertSame(JobStatus::ACTIVE, $job->fresh()->is_active);
        $employee = new Employee(['name' => 'Synthetic employee', 'phone' => '01234567890', 'attendance_type' => AttendanceType::SHIFT]);
        $this->assertSame(['name', 'phone', 'address', 'attendance_type', 'notes'], $employee->getFillable());
        $this->assertSame(EmployeeStatus::ACTIVE, $employee->is_active);
        $employee->job()->associate($job);
        $employee->save();
        $this->assertSame($job->id, $employee->fresh()->job->id);
        $this->assertSame([$employee->id], $job->employees()->pluck('id')->all());
        $this->assertNull($employee->fresh()->user);
        $this->assertNull($employee->fresh()->photo_path);
        $this->assertSame('01234567890', $employee->fresh()->phone);
        $this->assertSame(AttendanceType::SHIFT, $employee->fresh()->attendance_type);
        $this->assertSame('UTC', $employee->fresh()->created_at->getTimezone()->getName());

        $user = User::query()->create(['name' => 'Synthetic employee', 'username' => 'schema.employee', 'password' => AuthenticationHttpServer::TEST_DUMMY]);
        $employee->user()->associate($user);
        $employee->photo_path = str_repeat('b', 32).'.png';
        $employee->attendance_type = AttendanceType::CLASS_ATTENDANCE;
        $employee->is_active = EmployeeStatus::INACTIVE;
        $employee->save();
        $fresh = $employee->fresh(['user', 'job']);
        $this->assertSame($user->id, $fresh->user->id);
        $this->assertSame(AttendanceType::CLASS_ATTENDANCE, $fresh->attendance_type);
        $this->assertSame(EmployeeStatus::INACTIVE, $fresh->is_active);
        $this->assertSame(2, (int) DB::table('employees')->where('id', $fresh->id)->value('attendance_type'));
        $this->assertSame(0, (int) DB::table('employees')->where('id', $fresh->id)->value('is_active'));
        $this->assertArrayNotHasKey('photo_path', $fresh->toArray());
        $this->assertArrayNotHasKey('user_id', $fresh->toArray());
        $this->assertArrayNotHasKey('user', $fresh->toArray());
    }

    private function reject(string $label, Closure $operation, int|array $code, ?string $constraint = null): void
    {
        try {
            $operation();
        } catch (QueryException $failure) {
            $actual = (int) ($failure->errorInfo[1] ?? 0);
            $this->assertContains($actual, (array) $code, $label);
            if ($constraint !== null) {
                $this->assertTrue(str_contains((string) ($failure->errorInfo[2] ?? ''), $constraint), $label);
            }
            if (in_array($actual, [1062, 1451, 1452], true)) {
                $this->assertSame('23000', (string) ($failure->errorInfo[0] ?? ''), $label);
            }

            return;
        }

        $this->fail('MySQL accepted invalid synthetic fixture: '.$label);
    }
}
