<?php

namespace Modules\People\Support;

use Modules\People\Enums\ChildGender;
use Modules\People\Enums\ChildStatus;
use Modules\People\Enums\GuardianRelationship;
use SensitiveParameter;

final class ChildInput
{
    public static function store(#[SensitiveParameter] array $data, ?string $today = null): array
    {
        FamilyInput::only($data, ['name', 'gender', 'birthDate', 'relationship', 'notes', 'guardianId', 'guardian', 'photo']);

        return self::ordinary($data, $today) + self::guardianSelector($data);
    }

    public static function update(#[SensitiveParameter] array $data, ?string $today = null): array
    {
        FamilyInput::only($data, ['name', 'gender', 'birthDate', 'relationship', 'notes', 'photo', 'removePhoto']);
        if (array_key_exists('removePhoto', $data) && ! is_bool($data['removePhoto'])) {
            FamilyInput::invalid('removePhoto');
        }

        return self::ordinary($data, $today) + ['removePhoto' => $data['removePhoto'] ?? false];
    }

    public static function changeGuardian(#[SensitiveParameter] array $data): array
    {
        FamilyInput::only($data, ['guardianId', 'guardian', 'relationship']);

        return self::guardianSelector($data) + ['relationship' => self::relationship($data['relationship'] ?? null)];
    }

    public static function status(#[SensitiveParameter] array $data): array
    {
        FamilyInput::only($data, ['isActive']);
        $status = $data['isActive'] ?? null;
        if (! is_int($status) || ChildStatus::tryFrom($status) === null) {
            FamilyInput::invalid('isActive');
        }

        return ['isActive' => $status];
    }

    public static function guardianSelector(#[SensitiveParameter] array $data): array
    {
        $id = array_key_exists('guardianId', $data);
        $new = array_key_exists('guardian', $data);
        if ($id === $new) {
            FamilyInput::invalid('guardian');
        }
        if ($id) {
            if (! is_int($data['guardianId']) || $data['guardianId'] < 1) {
                FamilyInput::invalid('guardianId');
            }

            return ['guardianId' => $data['guardianId']];
        }
        if (! is_array($data['guardian'])) {
            FamilyInput::invalid('guardian');
        }

        return ['guardian' => GuardianInput::validate($data['guardian'], 'guardian.')];
    }

    private static function ordinary(#[SensitiveParameter] array $data, ?string $today): array
    {
        $gender = $data['gender'] ?? null;
        if (! is_int($gender) || ChildGender::tryFrom($gender) === null) {
            FamilyInput::invalid('gender');
        }
        if (($data['photo'] ?? null) !== null) {
            FamilyInput::invalid('photo');
        }

        $birthDate = $data['birthDate'] ?? null;
        $today ??= now('Africa/Cairo')->toDateString();
        if ($birthDate !== null && (! is_string($birthDate)
            || preg_match('/\A[0-9]{4}-[0-9]{2}-[0-9]{2}\z/', $birthDate) !== 1
            || strcmp($birthDate, '1000-01-01') < 0 || strcmp($birthDate, $today) > 0
            || ! checkdate((int) substr($birthDate, 5, 2), (int) substr($birthDate, 8, 2), (int) substr($birthDate, 0, 4)))) {
            FamilyInput::invalid('birthDate');
        }

        return [
            'name' => FamilyInput::text($data['name'] ?? null, 'name', 255, required: true),
            'gender' => $gender,
            'birthDate' => $birthDate,
            'relationship' => self::relationship($data['relationship'] ?? null),
            'notes' => FamilyInput::text($data['notes'] ?? null, 'notes', 2000),
        ];
    }

    private static function relationship(mixed $value): ?int
    {
        if ($value !== null && (! is_int($value) || GuardianRelationship::tryFrom($value) === null)) {
            FamilyInput::invalid('relationship');
        }

        return $value;
    }
}
