<?php

namespace Modules\Employees\Support;

use Modules\Identity\Support\UserCredentialRules;
use SensitiveParameter;

final class EmployeeAccountInput
{
    public static function canonical(#[SensitiveParameter] array $fields, bool $updating): array
    {
        EmployeeInput::only($fields, ['username', 'email', 'roleId', 'isActive', 'password']);
        if (! UserCredentialRules::validUsername($fields['username'] ?? null)) {
            EmployeeInput::invalid('username');
        }
        if (! array_key_exists('email', $fields) || ! UserCredentialRules::validEmail($fields['email'])) {
            EmployeeInput::invalid('email');
        }
        if (! is_int($fields['roleId'] ?? null) || $fields['roleId'] < 1) {
            EmployeeInput::invalid('roleId');
        }
        if (! is_bool($fields['isActive'] ?? null) || (! $updating && ! $fields['isActive'])) {
            EmployeeInput::invalid('isActive');
        }
        if (! array_key_exists('password', $fields)
            || ((! $updating || $fields['password'] !== null) && ! UserCredentialRules::validPassword($fields['password']))) {
            EmployeeInput::invalid('password');
        }

        return $fields;
    }
}
