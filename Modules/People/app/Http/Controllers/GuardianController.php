<?php

namespace Modules\People\Http\Controllers;

use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Modules\People\Actions\Guardians\ChangeGuardianStatusAction;
use Modules\People\Actions\Guardians\UpdateGuardianAction;
use Modules\People\Http\Requests\Guardians\ChangeGuardianStatusRequest;
use Modules\People\Http\Requests\Guardians\UpdateGuardianRequest;

final class GuardianController
{
    public function update(UpdateGuardianRequest $request, UpdateGuardianAction $action): JsonResponse
    {
        $id = request()->attributes->get('family_target_id');
        abort_unless(is_int($id), 404);
        $action->execute(request(), $id, $request->fields());

        return ApiResponse::success(message: ApiResponse::text('people.guardians.updated'));
    }

    public function status(ChangeGuardianStatusRequest $request, ChangeGuardianStatusAction $action): JsonResponse
    {
        $id = request()->attributes->get('family_target_id');
        abort_unless(is_int($id), 404);
        $action->execute(request(), $id, $request->fields());

        return ApiResponse::success(message: ApiResponse::text('people.guardians.status_changed'));
    }
}
