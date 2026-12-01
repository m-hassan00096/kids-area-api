<?php

namespace Modules\Employees\Support;

use App\Exceptions\BusinessException;
use Carbon\CarbonImmutable;
use DateTimeImmutable;
use DateTimeZone;
use LogicException;
use Modules\Employees\Models\EmploymentContract;
use RuntimeException;
use SensitiveParameter;

final class ContractState
{
    public static function today(): string
    {
        $zone = config('app.business_timezone');
        if (! is_string($zone) || ! in_array($zone, DateTimeZone::listIdentifiers(DateTimeZone::ALL_WITH_BC), true)) {
            throw new LogicException('Invalid configured business timezone.');
        }

        return CarbonImmutable::now($zone)->toDateString();
    }

    public static function dayBefore(string $date): string
    {
        // Calendar arithmetic on an already validated date must not depend
        // on Carbon's application/test clock or the current UTC offset.
        $day = DateTimeImmutable::createFromFormat('!Y-m-d', $date, new DateTimeZone('UTC'));
        if ($day === false || $day->format('Y-m-d') !== $date) {
            throw new LogicException('Invalid canonical contract date.');
        }

        return $day->modify('-1 day')->format('Y-m-d');
    }

    public static function assertVersion(EmploymentContract $contract, int $version): void
    {
        if ($contract->version !== $version) {
            self::conflict('contract_version_conflict', 'CONTRACT_VERSION_CONFLICT');
        }
    }

    public static function conflict(string $message = 'contract_state_changed', string $code = 'CONTRACT_STATE_CHANGED'): never
    {
        throw new BusinessException(__('employees.'.$message), 409, $code);
    }

    public static function saveChange(EmploymentContract $contract, int $actorId): void
    {
        if (! $contract->isDirty()) {
            return;
        }
        // Never overflow the unsigned INT or wrap to a reusable version.
        if ($contract->version >= ContractInput::MAX_VERSION) {
            self::conflict('contract_version_conflict', 'CONTRACT_VERSION_CONFLICT');
        }
        $contract->version++;
        $contract->updated_by_user_id = $actorId;
        if (! $contract->save()) {
            throw new RuntimeException('Unable to update employment contract.');
        }
    }

    public static function fillTerms(EmploymentContract $contract, #[SensitiveParameter] array $fields): void
    {
        $contract->fill([
            'compensation_type' => $fields['compensationType'],
            'monthly_salary' => $fields['monthlySalary'],
            'class_rate' => $fields['classRate'],
            'start_date' => $fields['startDate'],
            'end_date' => $fields['endDate'],
            'notes' => $fields['notes'],
        ]);
    }
}
