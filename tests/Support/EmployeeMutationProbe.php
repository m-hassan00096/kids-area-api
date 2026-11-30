<?php

namespace Tests\Support;

use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Modules\Employees\Enums\EmployeeStatus;
use Modules\Employees\Http\Requests\CreateEmployeeAccountRequest;
use Modules\Employees\Http\Requests\StoreJobRequest;
use Modules\Employees\Http\Requests\UpdateEmployeeAccountRequest;
use Modules\Employees\Http\Requests\UpdateEmployeeRequest;
use Modules\Employees\Services\EmployeeMutation;
use Modules\Employees\Services\EmployeeMutationContext;
use Modules\Employees\Services\EmployeeMutationOutcome;
use Modules\Identity\Services\LinkedEmployeeAccounts;
use Modules\Identity\Services\UserAccountWriter;
use RuntimeException;
use SensitiveParameter;

final class EmployeeMutationProbe
{
    public function storeJob(StoreJobRequest $form): JsonResponse
    {
        $fields = $form->fields();

        return $this->execute('job.store', null, static function () use ($fields): int {
            $id = DB::table('jobs')->insertGetId(['name' => $fields['name']]);
            if (request()->headers->get('X-Identity-Test-Mode') === 'employees-boundary-duplicate') {
                DB::table('jobs')->insert(['name' => $fields['name']]);
            }

            return $id;
        });
    }

    public function createAccount(CreateEmployeeAccountRequest $form): JsonResponse
    {
        $fields = $form->fields();
        $hash = app(UserAccountWriter::class)->hash($fields['password']);
        unset($fields['password']);

        return $this->execute('account.store', null, static function (EmployeeMutationContext $context) use ($fields, $hash): int {
            app(LinkedEmployeeAccounts::class)->create($context, $fields, $hash);

            return (int) $context->employee->id;
        });
    }

    public function updateAccount(UpdateEmployeeAccountRequest $form): JsonResponse
    {
        $fields = $form->fields();
        $hash = app(UserAccountWriter::class)->hash($fields['password']);
        unset($fields['password']);

        return $this->execute('account.update', null, static function (EmployeeMutationContext $context) use ($fields, $hash): int {
            app(LinkedEmployeeAccounts::class)->update($context, $fields, $hash);

            return (int) $context->employee->id;
        });
    }

    public function updateEmployee(UpdateEmployeeRequest $form): JsonResponse
    {
        $fields = $form->fields();

        return $this->execute('employee.update', $fields['jobId'], static function (EmployeeMutationContext $context) use ($fields): int {
            // Synthetic DML only. Production Employee Actions are still T19-T26.
            $employee = $context->employee;
            $employee->name = $fields['name'];
            $employee->job()->associate($context->job($fields['jobId']));
            $employee->is_active = EmployeeStatus::from($fields['isActive']);
            if (! $employee->save()) {
                throw new RuntimeException('Synthetic Employee save failed.');
            }
            app(LinkedEmployeeAccounts::class)->syncName($context);
            if ($employee->is_active === EmployeeStatus::INACTIVE) {
                app(LinkedEmployeeAccounts::class)->disableForEmployee($context);
            }

            return (int) $employee->id;
        });
    }

    private function execute(string $operation, ?int $jobId, #[SensitiveParameter] Closure $write): JsonResponse
    {
        $request = request();
        $mode = $request->headers->get('X-Identity-Test-Mode');
        $connection = DB::connection();
        $connection->statement('SET SESSION innodb_lock_wait_timeout = 9');
        $calls = 0;
        $fault = null;
        $order = [];
        $connection->beforeExecuting(static function (string $sql) use (&$order): void {
            $sql = strtolower(str_replace(chr(96), '', $sql));
            if (str_contains($sql, 'for update') && preg_match('/\bfrom (roles|users|model_has_roles|model_has_permissions|permissions|role_has_permissions|sessions|jobs|employees)\b/', $sql, $match) === 1) {
                $order[] = $match[1];
            }
        });
        if ($mode === 'employees-boundary-ack') {
            $fault = new AuthenticationCommitFault($connection->getPdo(), $connection);
            $connection->setPdo($fault);
        }
        if ($mode === 'employees-boundary-revoke' || $mode === 'employees-boundary-revoke-account') {
            $actor = $request->attributes->get('staff_binding')->auth_user_id;
            $roleId = DB::table('model_has_roles')->where('model_id', $actor)->value('role_id');
            $key = $mode === 'employees-boundary-revoke' ? 'employees.jobs.store' : 'identity.users.create';
            $permission = DB::table('permissions')->where('name', $key)->value('id');
            DB::table('role_has_permissions')->where('role_id', $roleId)->where('permission_id', $permission)->delete();
        }
        if ($mode === 'employees-boundary-session') {
            DB::table('sessions')->where('id', $request->session()->getId())->delete();
        }
        $outcome = new EmployeeMutationOutcome;
        try {
            $id = app(EmployeeMutation::class)->execute($request, $operation, $jobId, static function (EmployeeMutationContext $context) use ($write, $mode, &$calls): int {
                $calls++;
                if (DB::transactionLevel() !== 1 || (int) DB::selectOne('SELECT @@SESSION.innodb_lock_wait_timeout AS value')->value !== 5) {
                    throw new RuntimeException('Synthetic Employees transaction boundary failed.');
                }
                $id = $write($context);
                if ($mode === 'employees-boundary-rollback') {
                    throw new RuntimeException('Synthetic Employees rollback.');
                }
                if ($mode === 'employees-boundary-deadlock-code') {
                    DB::statement("SIGNAL SQLSTATE '40001' SET MYSQL_ERRNO = 1213, MESSAGE_TEXT = 'Synthetic deadlock mapping'");
                }

                return $id;
            }, $outcome);
        } finally {
            $request->attributes->set('_test_employees_calls', $calls);
            $request->attributes->set('_test_employees_wait', (int) DB::selectOne('SELECT @@SESSION.innodb_lock_wait_timeout AS value')->value);
            $request->attributes->set('_test_employees_commits', $fault?->commits ?? 0);
            $request->attributes->set('_test_employees_order', implode(',', $order));
            $request->attributes->set('_test_employees_file_outcome', $outcome->fileOutcome());
        }

        return response()->json(['id' => $id]);
    }
}
