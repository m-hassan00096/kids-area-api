<?php

namespace Modules\Employees\Actions;

use Illuminate\Http\Request;
use Modules\Employees\Enums\ContractStatus;
use Modules\Employees\Services\EmployeeMutation;
use Modules\Employees\Services\EmployeeMutationContext;
use Modules\Employees\Services\EmployeeMutationOutcome;
use Modules\Employees\Support\ContractInput;
use Modules\Employees\Support\ContractState;
use SensitiveParameter;

final readonly class TerminateEmploymentContractAction
{
    public function __construct(private EmployeeMutation $mutation) {}

    public function execute(#[SensitiveParameter] Request $request, #[SensitiveParameter] array $fields): void
    {
        $this->mutation->assertAdmitted($request, 'contract.terminate');
        $fields = ContractInput::terminate($fields);
        $this->mutation->execute($request, 'contract.terminate', null, static function (EmployeeMutationContext $context) use ($fields): void {
            $scope = $context->contractScope();
            $contract = $scope->requireTarget();
            ContractState::assertVersion($contract, $fields['version']);
            if ($contract->statusOn($scope->today) !== ContractStatus::ACTIVE
                || $fields['endDate'] < $scope->today
                || ($contract->end_date !== null && $fields['endDate'] >= $contract->end_date->toDateString())) {
                ContractState::conflict();
            }
            $contract->end_date = $fields['endDate'];
            $contract->termination_reason = $fields['reason'];
            ContractState::saveChange($contract, (int) $context->actor->id);
        }, new EmployeeMutationOutcome);
    }
}
