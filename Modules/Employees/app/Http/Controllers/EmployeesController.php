<?php

namespace Modules\Employees\Http\Controllers;

use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Modules\Employees\Actions\CreateEmployeeAction;
use Modules\Employees\Actions\DeleteEmployeeAction;
use Modules\Employees\Actions\UpdateEmployeeAction;
use Modules\Employees\Http\Requests\EmployeeIndexRequest;
use Modules\Employees\Http\Requests\StoreEmployeeRequest;
use Modules\Employees\Http\Requests\UpdateEmployeeRequest;
use Modules\Employees\Queries\EmployeesQuery;

final class EmployeesController
{
    public function index(EmployeeIndexRequest $request, EmployeesQuery $query): JsonResponse
    {
        return ApiResponse::success($query->index($request->criteria(), request()));
    }

    public function show(Request $request, EmployeesQuery $query): JsonResponse
    {
        $id = $request->attributes->get('employees_target_id');
        abort_unless(is_int($id), 404);

        return ApiResponse::success($query->detail($id, $request));
    }

    public function store(StoreEmployeeRequest $request, CreateEmployeeAction $action): JsonResponse
    {
        $id = $action->execute(request(), $request->fields(), $request->photo());

        return ApiResponse::success(['id' => $id], message: ApiResponse::text('employees.employee_created'), status: 201);
    }

    public function update(UpdateEmployeeRequest $request, UpdateEmployeeAction $action): JsonResponse
    {
        $action->execute(request(), $request->fields(), $request->photo());

        return ApiResponse::success(message: ApiResponse::text('employees.employee_updated'));
    }

    public function destroy(Request $request, DeleteEmployeeAction $action): JsonResponse
    {
        $action->execute($request);

        return ApiResponse::success(message: ApiResponse::text('employees.employee_deleted'));
    }
}
