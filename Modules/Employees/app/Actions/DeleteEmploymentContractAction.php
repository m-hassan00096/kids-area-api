<?php

namespace Modules\Employees\Actions;

use Illuminate\Http\Request;
use Modules\Employees\Enums\ContractStatus;
use Modules\Employees\Services\EmployeeMutation;
use Modules\Employees\Services\EmployeeMutationContext;
use Modules\Employees\Services\EmployeeMutationOutcome;
use Modules\Employees\Support\ContractInput;
use Modules\Employees\Support\ContractState;
use RuntimeException;
use SensitiveParameter;

final readonly class DeleteEmploymentContractAction
{
    public function __construct(private EmployeeMutation $mutation) {}

    public function execute(#[SensitiveParameter] Request $request, #[SensitiveParameter] array $fields): void
    {
        $this->mutation->assertAdmitted($request, 'contract.delete');
        $fields = ContractInput::delete($fields, canonical: true);
        $this->mutation->execute($request, 'contract.delete', null, static function (EmployeeMutationContext $context) use ($fields): void {
            $scope = $context->contractScope();
            $contract = $scope->requireTarget();
            ContractState::assertVersion($contract, $fields['version']);
            if ($contract->statusOn($scope->today) !== ContractStatus::UPCOMING) {
                ContractState::conflict();
            }
            // Later owners must register real restrictive references before
            // enabling their features. No placeholder payroll/attendance data.
            if ($contract->delete() !== true) {
                throw new RuntimeException('Unable to delete employment contract.');
            }
        }, new EmployeeMutationOutcome);
    }
}
