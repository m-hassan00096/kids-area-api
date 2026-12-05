<?php

namespace Modules\Employees\Services;

use App\Exceptions\BusinessException;
use App\Support\ApiResponse;
use Illuminate\Database\QueryException;
use Illuminate\Validation\ValidationException;
use Modules\Identity\Services\UserConstraintErrors;
use SensitiveParameter;

final readonly class EmployeeConstraintErrors
{
    public function __construct(private UserConstraintErrors $users) {}

    public function translate(#[SensitiveParameter] QueryException $exception): QueryException|ValidationException|BusinessException
    {
        if ($exception->getConnectionName() !== config('database.default')) {
            return $exception;
        }
        $sql = strtolower(ltrim($exception->getSql()));
        $message = (string) ($exception->errorInfo[2] ?? '');
        $code = (int) ($exception->errorInfo[1] ?? 0);
        $contractWrite = preg_match('/\A(?:insert\s+into|update)\s+\x60?employment_contracts\x60?\s/i', $sql) === 1;
        if ($contractWrite && $code === 3819
            && preg_match("/Check constraint '([^']+)' is violated\\.\\z/i", $message, $check) === 1) {
            $field = match ($check[1]) {
                'chk_contracts_type' => 'compensationType',
                'chk_contracts_compensation' => 'request',
                'chk_contracts_dates' => 'endDate',
                'chk_contracts_version' => 'version',
                'chk_contracts_notes_length' => 'notes',
                'chk_contracts_reason' => 'reason',
                default => null,
            };
            if ($field !== null) {
                return ValidationException::withMessages([$field => ApiResponse::text('api.errors.validation')]);
            }
        }
        if (($exception->errorInfo[0] ?? null) !== '23000') {
            return $exception;
        }
        if ($contractWrite && $code === 1062
            && preg_match("/ for key '([^']+)'\\z/", $message, $contractKey) === 1
            && in_array($contractKey[1], ['uq_contracts_employee_start', 'employment_contracts.uq_contracts_employee_start'], true)) {
            return new BusinessException(__('employees.contract_overlap'), 409, 'CONTRACT_OVERLAP');
        }
        if ($code === 1062
            && preg_match('/\A(?:insert\s+into|update)\s+\x60?(jobs|employees)\x60?\s/i', $sql, $table) === 1
            && preg_match("/ for key '([^']+)'\\z/", $message, $key) === 1) {
            $name = $key[1];
            if ($table[1] === 'jobs' && in_array($name, ['uq_jobs_name', 'jobs.uq_jobs_name'], true)) {
                return ValidationException::withMessages(['name' => ApiResponse::text('api.errors.validation')]);
            }
            if ($table[1] === 'employees') {
                if (in_array($name, ['uq_employees_phone', 'employees.uq_employees_phone'], true)) {
                    return ValidationException::withMessages(['phone' => ApiResponse::text('api.errors.validation')]);
                }
                if (in_array($name, ['uq_employees_user_id', 'employees.uq_employees_user_id'], true)) {
                    return new BusinessException(__('employees.account_already_exists'), 409, 'EMPLOYEE_ACCOUNT_ALREADY_EXISTS');
                }
                // A duplicate generated photo key is an internal storage
                // failure, not a client-supplied field or known state conflict.
            }
        }
        if (preg_match('/CONSTRAINT \x60([A-Za-z0-9_]+)\x60 FOREIGN KEY/', $message, $constraint) === 1) {
            if ($code === 1451 && $constraint[1] === 'fk_contracts_employee'
                && preg_match('/\Adelete\s+from\s+\x60?employees\x60?\s/i', $sql) === 1) {
                return new BusinessException(__('employees.contract_employee_referenced'), 409, 'EMPLOYEE_REFERENCED');
            }
            if ($code === 1451 && in_array($constraint[1], ['fk_agt_employee', 'fk_act_employee'], true)
                && preg_match('/\Adelete\s+from\s+\x60?employees\x60?\s/i', $sql) === 1) {
                return new BusinessException(__('employees.trainer_referenced'), 409, 'EMPLOYEE_REFERENCED');
            }
            if ($code === 1451 && $constraint[1] === 'fk_employees_job'
                && preg_match('/\Adelete\s+from\s+\x60?jobs\x60?\s/i', $sql) === 1) {
                return new BusinessException(__('employees.job_referenced'), 409, 'JOB_REFERENCED');
            }
            if ($code === 1452 && $constraint[1] === 'fk_employees_job'
                && preg_match('/\A(?:insert\s+into|update)\s+\x60?employees\x60?\s/i', $sql) === 1) {
                return ValidationException::withMessages(['jobId' => ApiResponse::text('api.errors.validation')]);
            }
        }

        return $this->users->translate($exception);
    }
}
