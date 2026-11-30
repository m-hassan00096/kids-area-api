<?php

namespace Modules\Identity\Services;

use App\Exceptions\BusinessException;
use Illuminate\Support\Facades\DB;
use LogicException;
use Modules\Employees\Enums\EmployeeStatus;
use Modules\Employees\Models\Employee;
use Modules\Employees\Services\EmployeeMutationContext;
use Modules\Identity\Models\User;
use RuntimeException;
use SensitiveParameter;

final readonly class LinkedEmployeeAccounts
{
    public function __construct(private UserAccountWriter $writer, private CredentialRevocation $revocation) {}

    public function create(#[SensitiveParameter] EmployeeMutationContext $context, #[SensitiveParameter] array $fields, #[SensitiveParameter] string $hash): void
    {
        $employee = $this->employee($context, 'account.store');
        if ($employee->user_id !== null) {
            throw new BusinessException(__('employees.account_already_exists'), 409, 'EMPLOYEE_ACCOUNT_ALREADY_EXISTS');
        }
        $this->requireActive($employee);
        $user = $this->writer->create([
            'name' => $employee->name,
            'username' => $fields['username'],
            'email' => $fields['email'],
            'phone' => null,
            'roleId' => $fields['roleId'],
        ], $hash);
        $employee->user()->associate($user);
        if (! $employee->save()) {
            throw new RuntimeException('Unable to link Employee account.');
        }
    }

    public function update(#[SensitiveParameter] EmployeeMutationContext $context, #[SensitiveParameter] array $fields, #[SensitiveParameter] ?string $hash): void
    {
        $employee = $this->employee($context, 'account.update');
        $target = $this->linked($context, $employee);
        if ($fields['isActive']) {
            $this->requireActive($employee);
        }
        $context->outcome->selfRevoked = $this->writer->update($context->actor, $target, [
            'name' => $employee->name,
            'username' => $fields['username'],
            'email' => $fields['email'],
            'phone' => $target->phone,
            'roleId' => $fields['roleId'],
            'isActive' => $fields['isActive'],
        ], $hash);
    }

    public function syncName(#[SensitiveParameter] EmployeeMutationContext $context): void
    {
        $employee = $this->employee($context, 'employee.update');
        if ($employee->user_id === null) {
            return;
        }
        $target = $this->linked($context, $employee);
        if ($target->name !== $employee->name) {
            $target->name = $employee->name;
            if (! $target->save()) {
                throw new RuntimeException('Unable to synchronize Employee name.');
            }
        }
    }

    public function disableForEmployee(#[SensitiveParameter] EmployeeMutationContext $context): void
    {
        $employee = $this->employee($context, 'employee.update');
        if ($employee->is_active !== EmployeeStatus::INACTIVE) {
            throw new LogicException('Account cascade requires an inactive Employee.');
        }
        if ($employee->user_id === null) {
            return;
        }
        $target = $this->linked($context, $employee);
        if (! $target->is_active) {
            return;
        }
        abort_unless($context->canUpdateAccount, 403);
        $target->is_active = false;
        if (! $target->save()) {
            throw new RuntimeException('Unable to disable linked account.');
        }
        $this->revocation->revoke($target);
        $context->outcome->selfRevoked = $context->actor->id === $target->id;
    }

    private function employee(#[SensitiveParameter] EmployeeMutationContext $context, string $operation): Employee
    {
        if (DB::transactionLevel() !== 1 || $context->operation !== $operation || ! $context->employee instanceof Employee) {
            throw new LogicException('Linked account operation requires its authorized outer Employee transaction.');
        }

        return $context->employee;
    }

    private function linked(#[SensitiveParameter] EmployeeMutationContext $context, Employee $employee): User
    {
        $target = $context->linkedUser;
        abort_unless($target instanceof User && $target->id > 1 && (int) $employee->user_id === $target->id, 404);

        return $target;
    }

    private function requireActive(Employee $employee): void
    {
        if ($employee->is_active !== EmployeeStatus::ACTIVE) {
            throw new BusinessException(__('employees.inactive_account'), 409, 'EMPLOYEE_INACTIVE');
        }
    }
}
