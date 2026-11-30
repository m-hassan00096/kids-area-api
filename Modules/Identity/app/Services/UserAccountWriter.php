<?php

namespace Modules\Identity\Services;

use App\Exceptions\BusinessException;
use App\Support\ApiResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use LogicException;
use Modules\Identity\Models\User;
use RuntimeException;
use SensitiveParameter;

final readonly class UserAccountWriter
{
    public function __construct(private UserRoleAssignment $roles, private CredentialRevocation $revocation) {}

    public function hash(#[SensitiveParameter] ?string $password): ?string
    {
        if ($password === null) {
            return null;
        }
        $hash = Hash::make($password);
        if (password_get_info($hash)['algoName'] !== 'argon2id') {
            throw new RuntimeException('Unexpected credential hash algorithm.');
        }

        return $hash;
    }

    // Internal only: the caller owns the authorized Identity/Employees
    // mutation, existing authority locks, and final viability postcondition.
    public function create(#[SensitiveParameter] array $fields, #[SensitiveParameter] string $hash, #[SensitiveParameter] ?string $avatarKey = null): User
    {
        $this->requireTransaction();
        if (password_get_info($hash)['algoName'] !== 'argon2id') {
            throw new RuntimeException('Unexpected credential hash algorithm.');
        }
        if (User::query()->whereKey(1)->lockForUpdate()->first(['id']) === null) {
            throw new BusinessException(ApiResponse::text('identity.founder_id'), 409, 'IDENTITY_FOUNDER_REQUIRED');
        }
        $role = $this->roles->requested($fields['roleId']);
        $user = new User([
            'name' => $fields['name'],
            'username' => $fields['username'],
            'email' => $fields['email'],
            'phone' => $fields['phone'],
            'password' => $hash,
            'is_active' => true,
        ]);
        $user->avatar_key = $avatarKey;
        if (! $user->save() || $user->id <= 1) {
            throw new RuntimeException('Unable to create a non-founder User.');
        }
        $user->syncRoles([$role]);

        return $user;
    }

    public function update(#[SensitiveParameter] User $actor, #[SensitiveParameter] User $target, #[SensitiveParameter] array $fields, #[SensitiveParameter] ?string $hash, bool $replaceAvatar = false, #[SensitiveParameter] ?string $avatarKey = null): bool
    {
        $this->requireTransaction();
        $this->protect($target, $actor->id, $fields['isActive'], $hash !== null);
        $current = $this->roles->current($target);
        $role = $this->roles->requested($fields['roleId'], $current, ! $target->is_active && $fields['isActive']);
        $disable = $target->is_active && ! $fields['isActive'];
        $target->fill([
            'name' => $fields['name'],
            'username' => $fields['username'],
            'email' => $fields['email'],
            'phone' => $fields['phone'],
            'is_active' => $fields['isActive'],
        ]);
        if ($replaceAvatar) {
            $target->avatar_key = $avatarKey;
        }
        if (! $target->save()) {
            throw new RuntimeException('Unable to update User.');
        }
        if ($current?->id !== $role->id) {
            $target->syncRoles([$role]);
        }
        if ($disable || $hash !== null) {
            $this->revocation->revoke($target, $hash);

            return $actor->id === $target->id;
        }

        return false;
    }

    public function protect(#[SensitiveParameter] User $target, int $actorId, bool $active, bool $reset): void
    {
        abort_if($target->id === 1 && ($actorId !== 1 || ! $active), 403);
        abort_if($target->id === $actorId && $reset, 403);
    }

    private function requireTransaction(): void
    {
        if (DB::transactionLevel() !== 1) {
            throw new LogicException('Account persistence requires the caller-owned Identity transaction.');
        }
    }
}
