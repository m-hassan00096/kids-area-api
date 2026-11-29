<?php

namespace Tests\Feature;

use App\Exceptions\BusinessException;
use Closure;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use LogicException;
use Modules\People\Services\Families\FamilyConstraintErrors;
use Modules\People\Services\Families\ResolveGuardian;
use Symfony\Component\HttpKernel\Exception\HttpException;

class FamilyConstraintErrorsTest extends IdentityDatabaseTestCase
{
    public function test_only_exact_native_named_family_constraints_map(): void
    {
        $guardian = DB::table('guardians')->insertGetId(['name' => 'Guardian', 'phone' => '01000000001']);
        $other = DB::table('guardians')->insertGetId(['name' => 'Other', 'phone' => '01000000002']);
        $child = DB::table('children')->insertGetId(['guardian_id' => $guardian, 'name' => 'Child', 'gender' => 1, 'photo_path' => 'synthetic.png']);
        $sibling = DB::table('children')->insertGetId(['guardian_id' => $guardian, 'name' => 'Sibling', 'gender' => 1]);
        $mapper = app(FamilyConstraintErrors::class);
        foreach ([
            ['GUARDIAN_PHONE_ALREADY_EXISTS', fn () => DB::table('guardians')->insert(['name' => 'Duplicate', 'phone' => '01000000001'])],
            ['GUARDIAN_PHONE_ALREADY_EXISTS', fn () => DB::table('guardians')->where('id', $other)->update(['phone' => '01000000001'])],
            ['CHILD_NAME_ALREADY_EXISTS', fn () => DB::table('children')->insert(['guardian_id' => $guardian, 'name' => 'Child', 'gender' => 2])],
            ['CHILD_NAME_ALREADY_EXISTS', fn () => DB::table('children')->where('id', $sibling)->update(['name' => 'Child'])],
        ] as [$code, $operation]) {
            $failure = $this->failure($operation);
            $this->assertSame(1062, (int) $failure->errorInfo[1]);
            $mapped = $mapper->translate($failure);
            $this->assertInstanceOf(BusinessException::class, $mapped);
            $this->assertSame(409, $mapped->httpStatus);
            $this->assertSame($code, $mapped->errorCode);
        }
        foreach ([
            [1062, fn () => DB::table('children')->where('id', $sibling)->update(['photo_path' => 'synthetic.png'])],
            [1062, fn () => DB::table('children')->insert(['id' => $child, 'guardian_id' => $guardian, 'name' => 'Other', 'gender' => 1])],
            [3819, fn () => DB::table('children')->where('id', $child)->update(['gender' => 3])],
            [1452, fn () => DB::table('children')->where('id', $child)->update(['guardian_id' => PHP_INT_MAX])],
            [1451, fn () => DB::table('guardians')->where('id', $guardian)->delete()],
        ] as [$code, $operation]) {
            $failure = $this->failure($operation);
            $this->assertSame($code, (int) $failure->errorInfo[1]);
            $this->assertSame($failure, $mapper->translate($failure));
        }
        $this->assertSame(2, DB::table('children')->count());
        $this->assertSame(2, DB::table('guardians')->count());
    }

    public function test_resolver_locks_existing_guardians_in_order_and_does_not_modify_source(): void
    {
        $first = DB::table('guardians')->insertGetId(['name' => 'First', 'phone' => '01000000001']);
        $second = DB::table('guardians')->insertGetId(['name' => 'Second', 'phone' => '01000000002', 'is_active' => 0]);
        $before = DB::table('guardians')->orderBy('id')->get()->map(fn ($row) => (array) $row)->all();
        $locks = [];
        DB::connection()->beforeExecuting(function (string $sql, array $bindings) use (&$locks): void {
            $sql = strtolower(str_replace(chr(96), '', $sql));
            if (str_contains($sql, 'from guardians') && str_contains($sql, 'for update')) {
                $locks[] = (int) $bindings[0];
            }
        });
        $resolved = DB::transaction(fn () => app(ResolveGuardian::class)->execute(['guardianId' => $first], $second), 1);
        $this->assertSame($first, $resolved->id);
        $this->assertSame([$first, $second], $locks);
        $this->assertSame($before, DB::table('guardians')->orderBy('id')->get()->map(fn ($row) => (array) $row)->all());
        try {
            DB::transaction(fn () => app(ResolveGuardian::class)->execute(['guardianId' => PHP_INT_MAX], $first), 1);
            $this->fail('Missing Guardian must not resolve.');
        } catch (HttpException $failure) {
            $this->assertSame(404, $failure->getStatusCode());
        }
        $this->assertSame(0, DB::transactionLevel());
        $this->expectException(LogicException::class);
        app(ResolveGuardian::class)->execute(['guardianId' => $first]);
    }

    private function failure(Closure $operation): QueryException
    {
        try {
            DB::transaction($operation, 1);
        } catch (QueryException $failure) {
            $this->assertSame(0, DB::transactionLevel());

            return $failure;
        }

        $this->fail('Expected actual MySQL constraint error.');
    }
}
