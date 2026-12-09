<?php

namespace Modules\Activities\Http\Controllers;

use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Modules\Activities\Actions\MaterializeActivityClassAction;
use Modules\Activities\Actions\SynchronizeActivityClassesAction;
use Modules\Activities\Http\Requests\ActivityClassDetailRequest;
use Modules\Activities\Http\Requests\ActivityClassesIndexRequest;
use Modules\Activities\Http\Requests\MaterializeActivityClassRequest;
use Modules\Activities\Http\Requests\SynchronizeActivityClassesRequest;
use Modules\Activities\Queries\ActivityClassesQuery;

final class ActivityClassesController
{
    public function index(ActivityClassesIndexRequest $request, ActivityClassesQuery $query): JsonResponse
    {
        return ApiResponse::success($query->index($request->criteria(), request()));
    }

    public function show(ActivityClassDetailRequest $request, ActivityClassesQuery $query): JsonResponse
    {
        $id = $request->attributes->get('activity_classes_target_id');
        abort_unless(is_int($id) && $id > 0, 404);

        return ApiResponse::success($query->detail($id, $request));
    }

    public function store(MaterializeActivityClassRequest $request, MaterializeActivityClassAction $action): JsonResponse
    {
        $data = $action->execute(request(), $request->fields());

        return ApiResponse::success(
            data: $data,
            message: ApiResponse::text($data['created'] ? 'activities.class_created' : 'activities.class_already_materialized'),
            status: $data['created'] ? 201 : 200,
        );
    }

    public function synchronize(SynchronizeActivityClassesRequest $request, SynchronizeActivityClassesAction $action): JsonResponse
    {
        $id = $request->attributes->get('activity_groups_target_id');
        abort_unless(is_int($id) && $id > 0, 404);
        $data = $action->execute(request(), $id);

        return ApiResponse::success(data: $data, message: ApiResponse::text('activities.classes_synchronized'));
    }
}
