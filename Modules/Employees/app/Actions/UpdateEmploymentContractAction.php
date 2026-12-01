<?php

namespace Modules\Employees\Actions;

use Illuminate\Http\Request;
use Modules\Employees\Enums\ContractStatus;
use Modules\Employees\Enums\EmployeeStatus;
use Modules\Employees\Models\Employee;
use Modules\Employees\Services\EmployeeMutation;
use Modules\Employees\Services\EmployeeMutationContext;
use Modules\Employees\Services\EmployeeMutationOutcome;
use Modules\Employees\Support\ContractInput;
use Modules\Employees\Support\ContractState;
use SensitiveParameter;

final readonly class UpdateEmploymentContractAction
{
    public function __construct(private EmployeeMutation $mutation) {}

    public function execute(#[SensitiveParameter] Request $request, #[SensitiveParameter] array $fields): void
    {
        $this->mutation->assertAdmitted($request, 'contract.update');
        $fields = ContractInput::update($fields);
        $full = array_key_exists('compensationType', $fields);
        $range = $full ? ['startDate' => $fields['startDate'], 'endDate' => $fields['endDate']] : null;
        $this->mutation->execute($request, 'contract.update', null, static function (EmployeeMutationContext $context) use ($fields, $full): void {
            $employee = $context->employee;
            abort_unless($employee instanceof Employee, 404);
            $scope = $context->contractScope();
            $contract = $scope->requireTarget();
            ContractState::assertVersion($contract, $fields['version']);
            if ($full) {
                if ($employee->is_active !== EmployeeStatus::ACTIVE
                    || $contract->statusOn($scope->today) !== ContractStatus::UPCOMING
                    || $fields['startDate'] < $scope->today) {
                    ContractState::conflict();
                }
                if ($scope->overlaps->isNotEmpty()) {
                    ContractState::conflict('contract_overlap', 'CONTRACT_OVERLAP');
                }
                ContractState::fillTerms($contract, $fields);
            } else {
                $contract->notes = $fields['notes'];
            }
            ContractState::saveChange($contract, (int) $context->actor->id);
        }, new EmployeeMutationOutcome, $range);
    }
}
