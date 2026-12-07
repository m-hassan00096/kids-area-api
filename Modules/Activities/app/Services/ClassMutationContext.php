<?php

namespace Modules\Activities\Services;

use App\Exceptions\BusinessException;
use App\Support\ApiResponse;
use Illuminate\Support\Facades\DB;
use LogicException;
use Modules\Activities\Support\ClassCalendarIdentity;

final readonly class ClassMutationContext
{
    public function __construct(private ClassOccurrenceLookup $occurrences) {}

    /**
     * First owner locks only. The caller must already own the outer
     * ActivityMutation transaction, Manager, live staff and readiness locks.
     * Never reuse the F02 all-history edit/delete context for F03 insertion.
     */
    public function lockOwner(int $groupId): object
    {
        $this->requireTransaction();
        if ($groupId < 1) {
            throw new LogicException('Invalid class mutation group identity.');
        }
        $db = DB::connection();
        $target = $db->table('activity_groups')->useWritePdo()->where('id', $groupId)->first(['activity_id']);
        abort_if($target === null, 404);

        $parent = $db->table('activities')->useWritePdo()->where('id', $target->activity_id)
            ->lockForUpdate()->first(['id']);
        $group = $db->table('activity_groups')->useWritePdo()->where('id', $groupId)
            ->lockForUpdate()->first(['id', 'activity_id', 'start_date', 'end_date']);
        if ($parent === null || $group === null || (int) $group->activity_id !== (int) $parent->id
            || (int) $group->id !== $groupId) {
            $this->unavailable();
        }

        return $group;
    }

    /**
     * Single replay path, after lockOwner and before any Employee locks.
     * Never lock a missing identity here: a missing-key gap lock would
     * precede the Employee locks needed by the insertion path.
     *
     * A null result is discovery only, not authority to insert. The
     * missing path must recheck identity after later ordered owner locks.
     */
    public function replayLocked(object $group, array $identity): ?int
    {
        $this->requireTransaction();
        $key = ClassOccurrenceLookup::key($identity);
        if ($identity['groupId'] !== ClassCalendarIdentity::positiveId($group->id)) {
            throw new LogicException('Class replay identity belongs to a different owner.');
        }

        $discovered = $this->occurrences->find([$identity]);
        if ($discovered === []) {
            return null;
        }

        // Confirm the already-present record with a current locking read.
        // No nominal dates, eligibility, trainer links or actual details.
        $current = $this->occurrences->find([$identity], locked: true);
        if ($current !== $discovered || ! isset($current[$key])) {
            $this->unavailable();
        }

        return $current[$key];
    }

    private function requireTransaction(): void
    {
        if (DB::transactionLevel() !== 1) {
            throw new LogicException('Class context requires the owning outer transaction.');
        }
    }

    private function unavailable(): never
    {
        throw new BusinessException(ApiResponse::text('api.errors.unavailable'), 503);
    }
}
