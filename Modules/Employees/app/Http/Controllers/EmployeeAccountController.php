<?php

namespace Modules\Employees\Http\Controllers;

use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Modules\Employees\Actions\CreateEmployeeAccountAction;
use Modules\Employees\Actions\UpdateEmployeeAccountAction;
use Modules\Employees\Http\Requests\CreateEmployeeAccountRequest;
use Modules\Employees\Http\Requests\UpdateEmployeeAccountRequest;

final class EmployeeAccountController
{
    public function store(CreateEmployeeAccountRequest $request, CreateEmployeeAccountAction $action): JsonResponse
    {
        $action->execute(request(), $request->fields());

        return ApiResponse::success(message: ApiResponse::text('employees.account_created'), status: 201);
    }

    public function update(UpdateEmployeeAccountRequest $request, UpdateEmployeeAccountAction $action): JsonResponse
    {
        $action->execute(request(), $request->fields());

        return ApiResponse::success(message: ApiResponse::text('employees.account_updated'));
    }
}
