<?php

namespace Modules\Identity\Services;

use Illuminate\Support\Facades\DB;
use Modules\Identity\Models\User;

final class EmployeeAccountProjection
{
    public function read(int $id): array
    {
        abort_if($id <= 1, 404);
        $user = User::query()->useWritePdo()->whereKey($id)->first(['id', 'username', 'email', 'is_active']);
        abort_unless($user instanceof User, 404);
        $morph = $user->getMorphClass();
        $roles = DB::table('model_has_roles as mr')->useWritePdo()
            ->leftJoin('roles as r', 'r.id', '=', 'mr.role_id')
            ->where('mr.model_id', $id)->where('mr.model_type', $morph)->whereRaw('BINARY mr.model_type = ?', [$morph])
            ->get(['r.id', 'r.name', 'r.guard_name']);
        $role = $roles->count() === 1 ? $roles->first() : null;

        return [
            'userId' => (int) $user->id,
            'username' => $user->username,
            'email' => $user->email,
            'role' => $role !== null && $role->id !== null && $role->guard_name === 'web' ? ['id' => (int) $role->id, 'name' => $role->name] : null,
            'isActive' => (bool) $user->is_active,
        ];
    }
}
