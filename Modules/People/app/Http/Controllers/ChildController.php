<?php

namespace Modules\People\Http\Controllers;

use App\Services\Images\ImageFormat;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Modules\People\Actions\Children\ChangeChildGuardianAction;
use Modules\People\Actions\Children\ChangeChildStatusAction;
use Modules\People\Actions\Children\CreateChildAction;
use Modules\People\Actions\Children\DeleteChildAction;
use Modules\People\Actions\Children\UpdateChildAction;
use Modules\People\Http\Requests\Children\ChangeChildGuardianRequest;
use Modules\People\Http\Requests\Children\ChangeChildStatusRequest;
use Modules\People\Http\Requests\Children\IndexChildRequest;
use Modules\People\Http\Requests\Children\StoreChildRequest;
use Modules\People\Http\Requests\Children\UpdateChildRequest;
use Modules\People\Queries\ChildDetailQuery;
use Modules\People\Queries\ChildrenIndexQuery;
use Modules\People\Services\Photos\ReadChildPhoto;
use Symfony\Component\HttpFoundation\Response;

final class ChildController
{
    public function index(IndexChildRequest $request, ChildrenIndexQuery $query): JsonResponse
    {
        return ApiResponse::success($query->execute($request->criteria(), request()));
    }

    public function show(Request $request, ChildDetailQuery $query): JsonResponse
    {
        return ApiResponse::success($query->execute($this->id($request), $request));
    }

    public function store(StoreChildRequest $request, CreateChildAction $action): JsonResponse
    {
        $action->execute(request(), $request->fields(), $request->photo());

        return ApiResponse::success(message: ApiResponse::text('people.children.created'), status: 201);
    }

    public function update(UpdateChildRequest $request, UpdateChildAction $action): JsonResponse
    {
        $action->execute(request(), $this->id(request()), $request->fields(), $request->photo());

        return ApiResponse::success(message: ApiResponse::text('people.children.updated'));
    }

    public function destroy(Request $request, DeleteChildAction $action): JsonResponse
    {
        $action->execute($request, $this->id($request));

        return ApiResponse::success(message: ApiResponse::text('people.children.deleted'));
    }

    public function status(ChangeChildStatusRequest $request, ChangeChildStatusAction $action): JsonResponse
    {
        $action->execute(request(), $this->id(request()), $request->fields());

        return ApiResponse::success(message: ApiResponse::text('people.children.status_changed'));
    }

    public function guardian(ChangeChildGuardianRequest $request, ChangeChildGuardianAction $action): JsonResponse
    {
        $action->execute(request(), $this->id(request()), $request->fields());

        return ApiResponse::success(message: ApiResponse::text('people.children.guardian_changed'));
    }

    public function photo(Request $request, ReadChildPhoto $read): Response
    {
        $image = $read->execute($this->id($request));

        return response($image->bytes, 200, [
            'Content-Type' => ImageFormat::mime($image->extension),
            'Content-Disposition' => 'inline; filename="photo.'.$image->extension.'"',
            'Content-Length' => (string) strlen($image->bytes),
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    private function id(Request $request): int
    {
        $id = $request->attributes->get('family_target_id');
        abort_unless(is_int($id), 404);

        return $id;
    }
}
