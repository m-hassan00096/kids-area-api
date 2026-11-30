<?php

namespace Modules\Employees\Http\Requests;

use App\Exceptions\BusinessException;
use Illuminate\Support\Facades\DB;
use Modules\Employees\Support\EmployeeInput;
use Modules\Identity\Models\User;
use Modules\Identity\Support\UserCredentialRules;

abstract class EmployeeAccountRequest extends EmployeesWriteRequest
{
    abstract protected function updating(): bool;

    protected function capabilities(): array
    {
        return ['employees.employees.show', $this->updating() ? 'identity.users.update' : 'identity.users.create'];
    }

    protected function canonicalize(array $data): array
    {
        $updating = $this->updating();
        $allowed = ['username', 'email', 'roleId', 'password', 'passwordConfirmation'];
        EmployeeInput::only($data, $updating ? [...$allowed, 'isActive'] : $allowed);
        $username = $data['username'] ?? null;
        $email = $data['email'] ?? null;
        $roleId = $data['roleId'] ?? null;
        $active = $updating ? ($data['isActive'] ?? null) : true;
        if (! UserCredentialRules::validUsername($username)) {
            EmployeeInput::invalid('username');
        }
        if (($updating && ! array_key_exists('email', $data)) || ! UserCredentialRules::validEmail($email === '' ? null : $email)) {
            EmployeeInput::invalid('email');
        }
        if (! is_int($roleId) || $roleId < 1) {
            EmployeeInput::invalid('roleId');
        }
        if (! is_bool($active)) {
            EmployeeInput::invalid('isActive');
        }
        $password = $data['password'] ?? null;
        $confirmation = $data['passwordConfirmation'] ?? null;
        if ($updating && ($password === null || $password === '')) {
            $password = null;
            if ($confirmation !== null && $confirmation !== '') {
                EmployeeInput::invalid('passwordConfirmation');
            }
        } else {
            if (! UserCredentialRules::validPassword($password)) {
                EmployeeInput::invalid('password');
            }
            if (! is_string($confirmation) || $confirmation !== $password) {
                EmployeeInput::invalid('passwordConfirmation');
            }
        }

        // Preliminary authorized lookup; the Action must repeat all link and
        // state checks under the permanent Identity mutex and row locks.
        $employee = DB::table('employees')->useWritePdo()->where('id', $this->targetId())->first(['id', 'user_id']);
        abort_if($employee === null, 404);
        $target = null;
        if ($updating) {
            abort_if($employee->user_id === null || (int) $employee->user_id <= 1, 404);
            $target = User::query()->useWritePdo()->whereKey($employee->user_id)->first(['id', 'is_active']);
            abort_unless($target instanceof User, 404);
            abort_if($password !== null && (int) request()->attributes->get('staff_binding')->auth_user_id === (int) $target->id, 403);
        } elseif ($employee->user_id !== null) {
            throw new BusinessException(__('employees.account_already_exists'), 409, 'EMPLOYEE_ACCOUNT_ALREADY_EXISTS');
        }
        $fields = [
            'username' => $username, 'email' => $email === '' ? null : $email,
            'roleId' => $roleId, 'isActive' => $active, 'password' => $password,
        ];
        UserCredentialRules::validateAvailability($fields, $target, static fn (string $field) => EmployeeInput::invalid($field));

        return $fields;
    }
}
