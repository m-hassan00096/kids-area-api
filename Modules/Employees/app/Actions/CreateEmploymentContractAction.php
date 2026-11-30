<?php

namespace Modules\Employees\Actions;

use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Modules\Employees\Enums\ContractStatus;
use Modules\Employees\Enums\EmployeeStatus;
use Modules\Employees\Models\Employee;
use Modules\Employees\Models\EmploymentContract;
use Modules\Employees\Services\EmployeeMutation;
use Modules\Employees\Services\EmployeeMutationContext;
use Modules\Employees\Services\EmployeeMutationOutcome;
use Modules\Employees\Support\ContractInput;
use Modules\Employees\Support\ContractState;
use RuntimeException;
use SensitiveParameter;

final readonly class CreateEmploymentContractAction
{
    public function __construct(private EmployeeMutation $mutation) {}

    public function execute(#[SensitiveParameter] Request $request, #[SensitiveParameter] array $fields): int
    {
        $operation = array_key_exists('closePreviousContract', $fields) ? 'contract.replace' : 'contract.store';
        $this->mutation->assertAdmitted($request, $operation);
        $fields = ContractInput::store($fields, canonical: true);

        return $this->mutation->execute($request, $operation, null, static function (EmployeeMutationContext $context) use ($fields): int {
            $employee = $context->employee;
            abort_unless($employee instanceof Employee, 404);
            $scope = $context->contractScope();
            if ($employee->is_active !== EmployeeStatus::ACTIVE) {
                ContractState::conflict('contract_employee_inactive');
            }
            $confirmation = $fields['closePreviousContract'] ?? null;
            if ($scope->overlaps->isNotEmpty()) {
                $previous = $scope->overlaps->first();
                if ($scope->overlaps->count() !== 1 || $previous->end_date !== null
                    || $previous->statusOn($scope->today) !== ContractStatus::ACTIVE
                    || $fields['startDate'] < $scope->today
                    || $fields['startDate'] <= $previous->start_date->toDateString()) {
                    ContractState::conflict('contract_overlap', 'CONTRACT_OVERLAP');
                }
                if ($confirmation === null) {
                    ContractState::conflict('contract_confirmation_required', 'CONTRACT_CONFIRMATION_REQUIRED');
                }
                if ((int) $previous->id !== $confirmation['id']) {
                    ContractState::conflict();
                }
                ContractState::assertVersion($previous, $confirmation['version']);
                $previous->end_date = CarbonImmutable::parse($fields['startDate'], 'UTC')->subDay()->toDateString();
                $previous->termination_reason = $confirmation['reason'];
                ContractState::saveChange($previous, (int) $context->actor->id);
            } elseif ($confirmation !== null) {
                ContractState::conflict();
            }

            $contract = new EmploymentContract;
            ContractState::fillTerms($contract, $fields);
            $contract->employee_id = $employee->id;
            $contract->created_by_user_id = $context->actor->id;
            if (! $contract->save() || ! $contract->exists) {
                throw new RuntimeException('Unable to create employment contract.');
            }

            return (int) $contract->id;
        }, new EmployeeMutationOutcome, ['startDate' => $fields['startDate'], 'endDate' => $fields['endDate']]);
    }
}
