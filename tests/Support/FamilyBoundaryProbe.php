<?php

namespace Tests\Support;

use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Modules\People\Http\Requests\Children\ChangeChildGuardianRequest;
use Modules\People\Http\Requests\Children\ChangeChildStatusRequest;
use Modules\People\Http\Requests\Children\StoreChildRequest;
use Modules\People\Http\Requests\Children\UpdateChildRequest;
use Modules\People\Http\Requests\FamilyMutationRequest;
use Modules\People\Http\Requests\Guardians\ChangeGuardianStatusRequest;
use Modules\People\Http\Requests\Guardians\UpdateGuardianRequest;
use Modules\People\Services\Families\FamilyMutation;
use Modules\People\Services\Families\ResolveGuardian;
use RuntimeException;

final class FamilyBoundaryProbe
{
    public function store(StoreChildRequest $form): JsonResponse
    {
        $request = request();
        $mode = $request->headers->get('X-Identity-Test-Mode');
        if ($mode === 'family-input') {
            return $this->fields($form);
        }
        $fields = $form->fields();
        $connection = DB::connection();
        $connection->statement('SET SESSION innodb_lock_wait_timeout = 9');
        $calls = 0;
        $fault = null;
        if ($mode === 'family-ack') {
            $fault = new AuthenticationCommitFault($connection->getPdo(), $connection);
            $connection->setPdo($fault);
        }
        if ($mode === 'family-revoke') {
            $actor = $request->attributes->get('staff_binding')->auth_user_id;
            $roleId = DB::table('model_has_roles')->where('model_id', $actor)->value('role_id');
            $permissionId = DB::table('permissions')->where('name', 'people.children.store')->value('id');
            DB::table('role_has_permissions')->where('role_id', $roleId)->where('permission_id', $permissionId)->delete();
        }
        if ($mode === 'family-session') {
            DB::table('sessions')->where('id', $request->session()->getId())->delete();
        }

        try {
            $id = app(FamilyMutation::class)->execute($request, 'people.children.store', function () use ($mode, $fields, &$calls): int {
                $calls++;
                if (DB::transactionLevel() !== 1 || (int) DB::selectOne('SELECT @@SESSION.innodb_lock_wait_timeout AS value')->value !== 5) {
                    throw new RuntimeException('Synthetic Family transaction boundary failed.');
                }
                $guardian = app(ResolveGuardian::class)->execute(array_intersect_key($fields, array_flip(['guardianId', 'guardian'])));
                // Only this guarded fixture uses raw synthetic Child DML. The
                // actual seven domain Actions remain deferred to their tasks.
                $id = DB::table('children')->insertGetId([
                    'guardian_id' => $guardian->id, 'name' => $fields['name'], 'gender' => $fields['gender'],
                    'birth_date' => $fields['birthDate'], 'relationship' => $fields['relationship'], 'notes' => $fields['notes'],
                ]);
                if ($mode === 'family-rollback') {
                    throw new RuntimeException('Synthetic Family rollback.');
                }
                if ($mode === 'family-deadlock-code') {
                    // Native server exception for error mapping only; actual
                    // inter-connection deadlock is verified in later race tasks.
                    DB::statement("SIGNAL SQLSTATE '40001' SET MYSQL_ERRNO = 1213, MESSAGE_TEXT = 'Synthetic deadlock mapping'");
                }

                return (int) $id;
            });
        } finally {
            $request->attributes->set('_test_family_calls', $calls);
            $request->attributes->set('_test_family_wait', (int) DB::selectOne('SELECT @@SESSION.innodb_lock_wait_timeout AS value')->value);
            $request->attributes->set('_test_family_commits', $fault?->commits ?? 0);
        }

        return response()->json(['id' => $id]);
    }

    public function update(UpdateChildRequest $form): JsonResponse
    {
        return $this->fields($form);
    }

    public function status(ChangeChildStatusRequest $form): JsonResponse
    {
        return $this->fields($form);
    }

    public function guardian(ChangeChildGuardianRequest $form): JsonResponse
    {
        return $this->fields($form);
    }

    public function updateGuardian(UpdateGuardianRequest $form): JsonResponse
    {
        return $this->fields($form);
    }

    public function guardianStatus(ChangeGuardianStatusRequest $form): JsonResponse
    {
        return $this->fields($form);
    }

    public function read(): JsonResponse
    {
        return response()->json(['id' => request()->attributes->get('family_target_id')]);
    }

    private function fields(FamilyMutationRequest $form): JsonResponse
    {
        return response()->json([
            'fields' => $form->fields(),
            'id' => request()->attributes->get('family_target_id'),
            'photoBytes' => $form->photo()?->getSize(),
        ]);
    }
}
