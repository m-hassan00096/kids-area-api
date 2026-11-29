<?php

namespace Tests\Support;

use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Modules\People\Actions\Children\ChangeChildGuardianAction;
use Modules\People\Actions\Children\ChangeChildStatusAction;
use Modules\People\Actions\Children\CreateChildAction;
use Modules\People\Actions\Children\DeleteChildAction;
use Modules\People\Actions\Children\UpdateChildAction;
use Modules\People\Actions\Guardians\ChangeGuardianStatusAction;
use Modules\People\Actions\Guardians\UpdateGuardianAction;
use Modules\People\Http\Requests\Children\ChangeChildGuardianRequest;
use Modules\People\Http\Requests\Children\ChangeChildStatusRequest;
use Modules\People\Http\Requests\Children\StoreChildRequest;
use Modules\People\Http\Requests\Children\UpdateChildRequest;
use Modules\People\Http\Requests\Guardians\ChangeGuardianStatusRequest;
use Modules\People\Http\Requests\Guardians\UpdateGuardianRequest;
use Modules\People\Models\Child;
use Modules\People\Services\Photos\ChildPhotoStorage;
use RuntimeException;

final class FamilyActionsProbe
{
    public function store(StoreChildRequest $form): JsonResponse
    {
        $this->prepare();
        app(CreateChildAction::class)->execute(request(), $form->fields(), $form->photo());

        return ApiResponse::success([], ApiResponse::text('people.children.created'), 201);
    }

    public function update(UpdateChildRequest $form): JsonResponse
    {
        $this->prepare();
        app(UpdateChildAction::class)->execute(request(), $this->id(), $form->fields(), $form->photo());

        return ApiResponse::success([], ApiResponse::text('people.children.updated'));
    }

    public function status(ChangeChildStatusRequest $form): JsonResponse
    {
        app(ChangeChildStatusAction::class)->execute(request(), $this->id(), $form->fields());

        return ApiResponse::success([], ApiResponse::text('people.children.status_changed'));
    }

    public function guardian(ChangeChildGuardianRequest $form): JsonResponse
    {
        $this->prepare();
        app(ChangeChildGuardianAction::class)->execute(request(), $this->id(), $form->fields());

        return ApiResponse::success([], ApiResponse::text('people.children.guardian_changed'));
    }

    public function updateGuardian(UpdateGuardianRequest $form): JsonResponse
    {
        app(UpdateGuardianAction::class)->execute(request(), $this->id(), $form->fields());

        return ApiResponse::success([], ApiResponse::text('people.guardians.updated'));
    }

    public function guardianStatus(ChangeGuardianStatusRequest $form): JsonResponse
    {
        app(ChangeGuardianStatusAction::class)->execute(request(), $this->id(), $form->fields());

        return ApiResponse::success([], ApiResponse::text('people.guardians.status_changed'));
    }

    public function destroy(): JsonResponse
    {
        $this->prepare();
        app(DeleteChildAction::class)->execute(request(), $this->id());

        return ApiResponse::success([], ApiResponse::text('people.children.deleted'));
    }

    public function read(): JsonResponse
    {
        abort(404);
    }

    private function id(): int
    {
        return request()->attributes->get('family_target_id');
    }

    private function prepare(): void
    {
        $mode = request()->headers->get('X-Identity-Test-Mode');
        if ($mode === 'family-action-stage-failure') {
            config()->set('filesystems.disks.people-child-photos.root', public_path());
        } elseif ($mode === 'family-action-rollback') {
            // Only the guarded synthetic router registers this failure hook.
            Child::saving(static fn () => throw new RuntimeException('Synthetic Child write failure.'));
        } elseif ($mode === 'family-action-ack') {
            $connection = DB::connection();
            $fault = new AuthenticationCommitFault($connection->getPdo(), $connection);
            $connection->setPdo($fault);
        } elseif ($mode === 'family-action-cleanup-failure') {
            app()->instance(ChildPhotoStorage::class, new class extends ChildPhotoStorage
            {
                public function delete(string $key): void
                {
                    throw new RuntimeException('Synthetic child photo cleanup failure.');
                }
            });
        } elseif ($mode === 'family-action-stale-source') {
            // A second actual guarded MySQL connection changes only the
            // synthetic Child association just before the authoritative lock.
            $id = $this->id();
            $external = DB::connection();
            $destination = $external->table('guardians')->where('phone', '01000000003')->value('id');
            if ($destination === null) {
                throw new RuntimeException('Synthetic destination missing.');
            }
            config()->set('database.connections.family_fixture_external', $external->getConfig());
            $other = DB::connection('family_fixture_external');
            $other->statement('SET SESSION innodb_lock_wait_timeout = 2');
            $armed = true;
            $external->beforeExecuting(static function (string $sql) use ($id, $destination, $other, &$armed): void {
                $sql = strtolower(str_replace(chr(96), '', $sql));
                if ($armed && str_contains($sql, 'from children') && str_contains($sql, 'for update')) {
                    $armed = false;
                    $other->table('children')->where('id', $id)->update(['guardian_id' => $destination]);
                    $other->disconnect();
                }
            });
        }
    }
}
