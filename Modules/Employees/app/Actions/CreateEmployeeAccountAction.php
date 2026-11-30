<?php

namespace Modules\Employees\Actions;

use Illuminate\Http\Request;
use Modules\Employees\Services\EmployeeMutation;
use Modules\Employees\Services\EmployeeMutationContext;
use Modules\Employees\Services\EmployeeMutationOutcome;
use Modules\Employees\Support\EmployeeAccountInput;
use Modules\Identity\Services\LinkedEmployeeAccounts;
use Modules\Identity\Services\UserAccountWriter;
use SensitiveParameter;

final readonly class CreateEmployeeAccountAction
{
    public function __construct(private EmployeeMutation $mutation, private UserAccountWriter $writer, private LinkedEmployeeAccounts $accounts) {}

    public function execute(#[SensitiveParameter] Request $request, #[SensitiveParameter] array $fields): void
    {
        $this->mutation->assertAdmitted($request, 'account.store');
        $fields = EmployeeAccountInput::canonical($fields, false);
        $hash = $this->writer->hash($fields['password']);
        unset($fields['password']);

        $this->mutation->execute($request, 'account.store', null, function (EmployeeMutationContext $context) use ($fields, $hash): void {
            $this->accounts->create($context, $fields, $hash);
        }, new EmployeeMutationOutcome);
    }
}
