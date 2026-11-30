<?php

namespace Modules\Employees\Http\Controllers;

use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Modules\Employees\Actions\CreateJobAction;
use Modules\Employees\Actions\DeleteJobAction;
use Modules\Employees\Actions\UpdateJobAction;
use Modules\Employees\Http\Requests\JobsIndexRequest;
use Modules\Employees\Http\Requests\StoreJobRequest;
use Modules\Employees\Http\Requests\UpdateJobRequest;
use Modules\Employees\Queries\JobsQuery;

final class JobsController
{
    public function index(JobsIndexRequest $request, JobsQuery $query): JsonResponse
    {
        return ApiResponse::success($query->index($request->criteria(), request()));
    }

    public function show(Request $request, JobsQuery $query): JsonResponse
    {
        $id = $request->attributes->get('employees_target_id');
        abort_unless(is_int($id), 404);

        return ApiResponse::success($query->detail($id, $request));
    }

    public function store(StoreJobRequest $request, CreateJobAction $action): JsonResponse
    {
        $action->execute(request(), $request->fields());

        return ApiResponse::success(message: ApiResponse::text('employees.job_created'), status: 201);
    }

    public function update(UpdateJobRequest $request, UpdateJobAction $action): JsonResponse
    {
        $action->execute(request(), $request->fields());

        return ApiResponse::success(message: ApiResponse::text('employees.job_updated'));
    }

    public function destroy(Request $request, DeleteJobAction $action): JsonResponse
    {
        $action->execute($request);

        return ApiResponse::success(message: ApiResponse::text('employees.job_deleted'));
    }
}
