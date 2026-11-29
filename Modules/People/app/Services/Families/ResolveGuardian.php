<?php

namespace Modules\People\Services\Families;

use App\Exceptions\BusinessException;
use App\Support\ApiResponse;
use Illuminate\Support\Facades\DB;
use LogicException;
use Modules\People\Enums\GuardianStatus;
use Modules\People\Models\Guardian;
use Modules\People\Support\ChildInput;
use Modules\People\Support\FamilyInput;
use RuntimeException;
use SensitiveParameter;

final class ResolveGuardian
{
    /**
     * Caller holds the Identity mutex and has rechecked the initiating staff.
     * For reassociation pass the current guardian ID to lock existing rows in
     * ascending order before the caller takes the Child row lock.
     */
    public function execute(#[SensitiveParameter] array $selector, ?int $currentGuardianId = null): Guardian
    {
        if (DB::transactionLevel() !== 1) {
            throw new LogicException('ResolveGuardian requires the caller-owned Family transaction.');
        }

        FamilyInput::only($selector, ['guardianId', 'guardian']);
        $selector = ChildInput::guardianSelector($selector);
        $targetId = $selector['guardianId'] ?? null;
        $ids = array_values(array_unique(array_filter([$currentGuardianId, $targetId], static fn ($id) => $id !== null)));
        sort($ids, SORT_NUMERIC);

        $locked = [];
        foreach ($ids as $id) {
            $guardian = Guardian::query()->whereKey($id)->lockForUpdate()->first();
            abort_unless($guardian instanceof Guardian, 404);
            $locked[$id] = $guardian;
        }

        if ($targetId !== null) {
            $guardian = $locked[$targetId];
            if ($guardian->is_active !== GuardianStatus::ACTIVE) {
                throw new BusinessException(ApiResponse::text('people.guardians.inactive'), 409, 'GUARDIAN_INACTIVE');
            }

            return $guardian;
        }

        $guardian = new Guardian($selector['guardian']);
        $guardian->is_active = GuardianStatus::ACTIVE;
        if (! $guardian->save() || ! $guardian->exists) {
            throw new RuntimeException('Unable to create Guardian.');
        }

        return $guardian;
    }
}
