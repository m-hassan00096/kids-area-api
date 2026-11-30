<?php

namespace Modules\Employees\Http\Controllers;

use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Modules\Employees\Actions\CreateEmploymentContractAction;
use Modules\Employees\Actions\DeleteEmploymentContractAction;
use Modules\Employees\Actions\TerminateEmploymentContractAction;
use Modules\Employees\Actions\UpdateEmploymentContractAction;
use Modules\Employees\Http\Requests\DeleteEmploymentContractRequest;
use Modules\Employees\Http\Requests\EmploymentContractsIndexRequest;
use Modules\Employees\Http\Requests\StoreEmploymentContractRequest;
use Modules\Employees\Http\Requests\TerminateEmploymentContractRequest;
use Modules\Employees\Http\Requests\UpdateEmploymentContractRequest;
use Modules\Employees\Queries\EmploymentContractsQuery;

final class EmploymentContractsController
{
    public function index(EmploymentContractsIndexRequest $request, EmploymentContractsQuery $query): JsonResponse
    {
        return ApiResponse::success($query->index($this->target(request(), 'employees_target_id'), $request->fields(), request()));
    }

    public function show(Request $request, EmploymentContractsQuery $query): JsonResponse
    {
        return ApiResponse::success($query->detail($this->target($request, 'employees_target_id'), $this->target($request, 'employees_contract_id'), $request));
    }

    public function store(StoreEmploymentContractRequest $request, CreateEmploymentContractAction $action): JsonResponse
    {
        $action->execute(request(), $request->fields());

        return ApiResponse::success(message: ApiResponse::text('employees.contract_created'), status: 201);
    }

    public function update(UpdateEmploymentContractRequest $request, UpdateEmploymentContractAction $action): JsonResponse
    {
        $action->execute(request(), $request->fields());

        return ApiResponse::success(message: ApiResponse::text('employees.contract_updated'));
    }

    public function terminate(TerminateEmploymentContractRequest $request, TerminateEmploymentContractAction $action): JsonResponse
    {
        $action->execute(request(), $request->fields());

        return ApiResponse::success(message: ApiResponse::text('employees.contract_terminated'));
    }

    public function destroy(DeleteEmploymentContractRequest $request, DeleteEmploymentContractAction $action): JsonResponse
    {
        $action->execute(request(), $request->fields());

        return ApiResponse::success(message: ApiResponse::text('employees.contract_deleted'));
    }

    private function target(Request $request, string $attribute): int
    {
        $id = $request->attributes->get($attribute);
        abort_unless(is_int($id) && $id > 0, 404);

        return $id;
    }
}
