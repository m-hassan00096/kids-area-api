<?php

namespace Modules\Activities\Http\Controllers;

use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Modules\Activities\Actions\CreateActivityGroupAction;
use Modules\Activities\Actions\DeleteActivityGroupAction;
use Modules\Activities\Actions\UpdateActivityGroupAction;
use Modules\Activities\Http\Requests\ActivityGroupsIndexRequest;
use Modules\Activities\Http\Requests\CreateActivityGroupRequest;
use Modules\Activities\Http\Requests\UpdateActivityGroupRequest;
use Modules\Activities\Queries\ActivityGroupsQuery;

final class ActivityGroupsController
{
    public function index(ActivityGroupsIndexRequest $request, ActivityGroupsQuery $query): JsonResponse
    {
        return ApiResponse::success($query->index($request->criteria(), request()));
    }

    public function show(Request $request, ActivityGroupsQuery $query): JsonResponse
    {
        $this->assertEmptyRequest($request, 'GET');

        return ApiResponse::success($query->detail($this->target($request), $request));
    }

    public function store(CreateActivityGroupRequest $request, CreateActivityGroupAction $action): JsonResponse
    {
        $action->execute(request(), $request->fields());

        return ApiResponse::success(message: ApiResponse::text('activities.group_created'), status: 201);
    }

    public function update(UpdateActivityGroupRequest $request, UpdateActivityGroupAction $action): JsonResponse
    {
        $action->execute(request(), $this->target(request()), $request->fields());

        return ApiResponse::success(message: ApiResponse::text('activities.group_updated'));
    }

    public function destroy(Request $request, DeleteActivityGroupAction $action): JsonResponse
    {
        $this->assertEmptyRequest($request, 'DELETE');
        $action->execute($request, $this->target($request));

        return ApiResponse::success(message: ApiResponse::text('activities.group_deleted'));
    }

    private function target(Request $request): int
    {
        $id = $request->attributes->get('activity_groups_target_id');
        abort_unless(is_int($id) && $id > 0, 404);

        return $id;
    }

    private function assertEmptyRequest(Request $request, string $method): void
    {
        abort_if($request->getRealMethod() !== $method || $request->getMethod() !== $method
            || $request->query->count() !== 0 || $request->getContent() !== '' || $request->files->count() !== 0, 422);
    }
}
