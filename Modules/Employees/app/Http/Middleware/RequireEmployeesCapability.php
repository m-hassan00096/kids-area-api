<?php

namespace Modules\Employees\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Modules\Employees\Support\EmployeeInput;
use Modules\Employees\Support\EmployeesPermissions;
use SensitiveParameter;
use Symfony\Component\HttpFoundation\Response;

final class RequireEmployeesCapability
{
    public function handle(#[SensitiveParameter] Request $request, Closure $next, string ...$capabilities): Response
    {
        $context = $request->attributes->get('staff_context');
        $approved = [...EmployeesPermissions::keys(), ...EmployeesPermissions::contractKeys(), 'identity.users.create', 'identity.users.update'];
        abort_unless($capabilities !== [] && array_diff($capabilities, $approved) === []
            && is_object($request->attributes->get('staff_binding'))
            && is_array($context) && array_diff($capabilities, $context['permissions'] ?? []) === [], 403);

        foreach (['job', 'employee'] as $parameter) {
            $raw = $request->route($parameter);
            if ($raw !== null) {
                $id = EmployeeInput::positiveToken($raw);
                abort_if($id === null, 404);
                $request->attributes->set('employees_target_id', $id);
            }
        }

        $contract = $request->route('contract');
        if ($contract !== null) {
            $id = EmployeeInput::positiveToken($contract);
            abort_if($id === null, 404);
            $request->attributes->set('employees_contract_id', $id);
        }

        return $next($request);
    }
}
