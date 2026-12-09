<?php

namespace Tests\Feature;

use App\Exceptions\BusinessException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use LogicException;
use Modules\Employees\Services\TrainerEligibility;
use Modules\Identity\Actions\SeedIdentityCatalogueAction;
use Modules\Identity\Services\IdentityMutex;

class GroupsTrainerEligibilityTest extends IdentityDatabaseTestCase
{
    public function test_current_scoped_contract_coverage_without_job_account_or_pay_dependency(): void
    {
        app(SeedIdentityCatalogueAction::class)->execute();
        $actor = DB::table('users')->insertGetId(['name' => 'Synthetic creator', 'username' => 'groups.trainer.creator', 'password' => 'synthetic-not-a-login']);
        $job = DB::table('jobs')->insertGetId(['name' => 'Synthetic unrelated role']);
        $ids = [];
        foreach (['fixed', 'class', 'combined', 'future', 'expired', 'none', 'shift', 'inactive', 'gap'] as $name) {
            $ids[$name] = DB::table('employees')->insertGetId([
                'name' => 'Synthetic '.$name,
                'job_id' => $job,
                'attendance_type' => $name === 'shift' ? 1 : 2,
                'is_active' => $name === 'inactive' ? 0 : 1,
            ]);
        }
        $this->contract($actor, $ids['fixed'], 1, '2026-12-01', '2026-12-10');
        $this->contract($actor, $ids['fixed'], 1, '2026-12-11', '2026-12-31');
        $this->contract($actor, $ids['class'], 2, '2026-12-01', null);
        $this->contract($actor, $ids['combined'], 3, '2026-12-01', null);
        $this->contract($actor, $ids['future'], 1, '2027-01-01', null);
        $this->contract($actor, $ids['expired'], 1, '2026-11-01', '2026-12-02');
        $this->contract($actor, $ids['shift'], 1, '2026-12-01', null);
        $this->contract($actor, $ids['inactive'], 1, '2026-12-01', null);
        $this->contract($actor, $ids['gap'], 2, '2026-12-01', '2026-12-10');
        $this->contract($actor, $ids['gap'], 2, '2026-12-12', null);
        $service = app(TrainerEligibility::class);
        $today = '2026-12-03';
        $db = DB::connection();
        $queries = [];
        $db->beforeExecuting(static function (string $sql) use (&$queries): void {
            if (str_starts_with(strtolower($sql), 'select') && (str_contains($sql, 'employment_contracts') || str_contains($sql, 'from `employees`'))) {
                $queries[] = $sql;
            }
        });
        $db->transaction(function () use ($ids, $service, $today, $db, &$queries): void {
            app(IdentityMutex::class)->lock();
            $db->table('employees')->whereIn('id', array_values($ids))->orderBy('id')->lockForUpdate()->get(['id']);
            $queries = [];
            $result = $service->requireEligibleLocked([
                $ids['fixed'] => ['2026-12-10', '2026-12-11', '2026-12-31'],
                $ids['class'] => ['2027-12-31'],
                $ids['combined'] => ['2026-12-03'],
                $ids['future'] => [],
            ], $today);
            $this->assertCount(2, $queries);
            foreach ($queries as $sql) {
                foreach (['monthly_salary', 'class_rate', 'compensation_type', 'user_id', 'job_id', 'notes', 'phone', 'select *'] as $private) {
                    $this->assertStringNotContainsString($private, strtolower($sql));
                }
                $this->assertStringContainsString('for update', strtolower($sql));
            }
            $this->assertSame([['from' => '2026-12-01', 'through' => '2026-12-31']], $result[$ids['fixed']]['intervals']);
            $this->assertSame([['from' => '2027-01-01', 'through' => null]], $result[$ids['future']]['intervals']);
            $this->assertSame(['active', 'classAttendance', 'intervals'], array_keys($result[$ids['combined']]));
            foreach (['expired', 'none', 'shift', 'inactive'] as $name) {
                $this->conflict(fn () => $service->requireEligibleLocked([$ids[$name] => []], $today), 'TRAINER_NOT_ELIGIBLE');
            }
            foreach (['gap' => '2026-12-11', 'fixed' => '2027-01-01', 'future' => $today] as $name => $date) {
                $this->conflict(fn () => $service->requireEligibleLocked([$ids[$name] => [$date]], $today), 'TRAINER_CONTRACT_NOT_COVERED');
            }
            $this->assertSame([], $service->snapshotLocked([$ids['future']], $today, '2026-12-31')[$ids['future']]['intervals']);
            try {
                $service->requireEligibleLocked([999999 => []], $today);
                $this->fail('Missing Employee accepted.');
            } catch (ValidationException $exception) {
                $this->assertArrayHasKey('trainerIds', $exception->errors());
            }
        });
        $this->assertSame(0, $db->transactionLevel());
    }

    public function test_interval_merge_leap_dates_and_open_ends(): void
    {
        $merged = TrainerEligibility::merge([
            ['from' => '2028-03-01', 'through' => '2028-03-15'],
            ['from' => '2028-02-28', 'through' => '2028-02-29'],
            ['from' => '2028-03-17', 'through' => null],
            ['from' => '2028-04-01', 'through' => '2028-04-02'],
        ]);
        $this->assertSame([
            ['from' => '2028-02-28', 'through' => '2028-03-15'],
            ['from' => '2028-03-17', 'through' => null],
        ], $merged);
        $this->assertTrue(TrainerEligibility::covers($merged, '2028-02-29'));
        $this->assertFalse(TrainerEligibility::covers($merged, '2028-03-16'));
        $this->assertTrue(TrainerEligibility::covers($merged, '9999-12-31'));
        $this->assertSame([['from' => '9999-12-31', 'through' => '9999-12-31']], TrainerEligibility::merge([['from' => '9999-12-31', 'through' => '9999-12-31']]));
        $this->expectException(LogicException::class);
        app(TrainerEligibility::class)->snapshotLocked([1], '2026-12-03');
    }

    public function test_classes_require_only_finite_missing_dates_and_bound_contract_rows(): void
    {
        app(SeedIdentityCatalogueAction::class)->execute();
        $actor = DB::table('users')->insertGetId(['name' => 'Synthetic finite creator', 'username' => 'classes.trainer.creator', 'password' => 'synthetic-not-a-login']);
        $job = DB::table('jobs')->insertGetId(['name' => 'Synthetic finite job']);
        $ids = [];
        foreach (['fixed', 'class', 'combined', 'inactive', 'shift', 'future', 'none'] as $name) {
            $ids[$name] = DB::table('employees')->insertGetId([
                'name' => 'Synthetic '.$name, 'job_id' => $job,
                'attendance_type' => $name === 'shift' ? 1 : 2, 'is_active' => $name !== 'inactive',
            ]);
        }
        $this->contract($actor, $ids['fixed'], 1, '2026-12-01', '2026-12-10');
        $this->contract($actor, $ids['fixed'], 1, '2026-12-11', '2026-12-20');
        $this->contract($actor, $ids['fixed'], 1, '2027-01-01', null);
        $this->contract($actor, $ids['class'], 2, '2026-12-10', '2026-12-10');
        $this->contract($actor, $ids['combined'], 3, '2026-12-03', null);
        $this->contract($actor, $ids['inactive'], 1, '2026-12-03', null);
        $this->contract($actor, $ids['shift'], 1, '2026-12-03', null);
        $this->contract($actor, $ids['future'], 1, '2027-01-01', null);

        $db = DB::connection();
        $queries = [];
        $db->beforeExecuting(static function (string $sql, array $bindings) use (&$queries): void {
            if (str_contains($sql, 'employment_contracts') || str_contains($sql, 'from '.chr(96).'employees'.chr(96))) {
                $queries[] = [strtolower($sql), $bindings];
            }
        });
        $db->transaction(function () use ($ids, $db, &$queries): void {
            app(IdentityMutex::class)->lock();
            $db->table('employees')->whereIn('id', array_values($ids))->orderBy('id')->lockForUpdate()->get(['id']);
            $queries = [];
            $service = app(TrainerEligibility::class);
            $this->assertSame([], $service->requireMissingDatesLocked([], '2026-12-03'));
            $this->assertSame([], $queries);
            $snapshot = $service->requireMissingDatesLocked([
                $ids['combined'] => ['2026-12-12'], $ids['fixed'] => ['2026-12-10', '2026-12-11'], $ids['class'] => ['2026-12-10'],
            ], '2026-12-03');
            $this->assertCount(2, $queries);
            $this->assertSame([$ids['fixed'], $ids['class'], $ids['combined'], '2026-12-10', '2026-12-12'], $queries[1][1]);
            $this->assertStringContainsString('limit 6001', $queries[1][0]);
            $this->assertSame([['from' => '2026-12-01', 'through' => '2026-12-20']], $snapshot[$ids['fixed']]['intervals']);
            foreach (['inactive', 'shift'] as $name) {
                $this->conflict(fn () => $service->requireMissingDatesLocked([$ids[$name] => ['2026-12-10']], '2026-12-03'), 'TRAINER_NOT_ELIGIBLE');
            }
            foreach (['fixed', 'class', 'future', 'none'] as $name) {
                $this->conflict(fn () => $service->requireMissingDatesLocked([$ids[$name] => ['2026-12-21']], '2026-12-03'), 'TRAINER_CONTRACT_NOT_COVERED');
            }
            $this->assertSame([['from' => '2026-12-01', 'through' => '2026-12-20']], $service->snapshotLocked([$ids['fixed']], '2026-12-10', '2026-12-12', 2)[$ids['fixed']]['intervals']);
            $this->conflict(fn () => $service->snapshotLocked([$ids['fixed']], '2026-12-10', '2026-12-12', 1), 'GROUP_GENERATION_LIMIT');
            try {
                $service->requireMissingDatesLocked([$ids['fixed'] => []], '2026-12-03');
                $this->fail('Empty-date member accepted.');
            } catch (LogicException $failure) {
                $this->assertSame('Invalid required missing trainer dates.', $failure->getMessage());
            }
        }, 1);
        $this->assertSame(0, $db->transactionLevel());
    }

    private function contract(int $actor, int $employee, int $type, string $from, ?string $end): void
    {
        DB::table('employment_contracts')->insert([
            'employee_id' => $employee,
            'compensation_type' => $type,
            'monthly_salary' => $type === 2 ? null : '100.00',
            'class_rate' => $type === 1 ? null : '10.00',
            'start_date' => $from,
            'end_date' => $end,
            'created_by_user_id' => $actor,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function conflict(callable $operation, string $code): void
    {
        try {
            $operation();
            $this->fail('Invalid trainer eligibility accepted.');
        } catch (BusinessException $exception) {
            $this->assertSame(409, $exception->httpStatus);
            $this->assertSame($code, $exception->errorCode);
            $this->assertMatchesRegularExpression('/\p{Arabic}/u', $exception->getMessage());
        }
    }
}
