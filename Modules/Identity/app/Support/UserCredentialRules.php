<?php

namespace Modules\Identity\Support;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Modules\Identity\Models\User;
use SensitiveParameter;

final class UserCredentialRules
{
    public static function validUsername(#[SensitiveParameter] mixed $value): bool
    {
        return is_string($value) && preg_match('/\A[A-Za-z0-9._-]{3,50}\z/', $value) === 1;
    }

    public static function validEmail(#[SensitiveParameter] mixed $value): bool
    {
        return $value === null || (is_string($value) && $value !== '' && $value === Str::trim($value)
            && mb_check_encoding($value, 'UTF-8')
            && ! Validator::make(['email' => $value], ['email' => ['required', 'email:rfc', 'max:254']])->fails());
    }

    public static function validPassword(#[SensitiveParameter] mixed $value): bool
    {
        return is_string($value) && mb_check_encoding($value, 'UTF-8') && mb_strlen($value) >= 8;
    }

    // Preliminary validation only; the owning Action rechecks role state
    // under the Identity transaction and handles real unique-key races.
    public static function validateAvailability(#[SensitiveParameter] array $fields, ?User $target, callable $invalid): void
    {
        $roleId = $fields['roleId'];
        $role = DB::table('roles')->useWritePdo()->where('id', $roleId)->first(['id', 'guard_name', 'is_active']);
        if ($role === null || $role->guard_name !== 'web') {
            $invalid('roleId');
        } elseif (! (bool) $role->is_active) {
            $memberships = $target === null ? collect() : DB::table('model_has_roles')->useWritePdo()
                ->where('model_type', $target->getMorphClass())->where('model_id', $target->id)->pluck('role_id');
            if ($target === null || $memberships->count() !== 1 || (int) $memberships->first() !== $roleId
                || (! $target->is_active && $fields['isActive'])) {
                $invalid('roleId');
            }
        }
        foreach (['username', 'email', 'phone'] as $field) {
            $value = $fields[$field] ?? null;
            if ($value === null) {
                continue;
            }
            $rule = Rule::unique('users', $field);
            if ($target !== null) {
                $rule->ignore($target->id, 'id');
            }
            if (Validator::make([$field => $value], [$field => [$rule]])->fails()) {
                $invalid($field);
            }
        }
    }
}
