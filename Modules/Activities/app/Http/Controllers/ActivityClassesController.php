<?php

namespace Modules\Activities\Http\Controllers;

use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Modules\Activities\Http\Requests\ActivityClassDetailRequest;
use Modules\Activities\Http\Requests\ActivityClassesIndexRequest;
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
}
