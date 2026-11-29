<?php

namespace Modules\People\Support;

use Modules\People\Enums\GuardianStatus;
use SensitiveParameter;

final class GuardianInput
{
    public static function validate(#[SensitiveParameter] array $data, string $prefix = ''): array
    {
        if (array_diff(array_keys($data), ['name', 'phone', 'address']) !== []) {
            FamilyInput::invalid($prefix === '' ? 'request' : rtrim($prefix, '.'));
        }

        $name = FamilyInput::text($data['name'] ?? null, $prefix.'name', 255, required: true);
        $phone = FamilyInput::text($data['phone'] ?? null, $prefix.'phone', 11, required: true);
        if (preg_match('/\A[0-9]{11}\z/', $phone) !== 1) {
            FamilyInput::invalid($prefix.'phone');
        }

        return [
            'name' => $name,
            'phone' => $phone,
            'address' => FamilyInput::text($data['address'] ?? null, $prefix.'address', 500),
        ];
    }

    public static function status(#[SensitiveParameter] array $data): array
    {
        FamilyInput::only($data, ['isActive']);
        $status = $data['isActive'] ?? null;
        if (! is_int($status) || GuardianStatus::tryFrom($status) === null) {
            FamilyInput::invalid('isActive');
        }

        return ['isActive' => $status];
    }
}
