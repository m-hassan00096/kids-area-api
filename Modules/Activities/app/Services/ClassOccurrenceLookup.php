<?php

namespace Modules\Activities\Services;

use App\Exceptions\BusinessException;
use App\Support\ApiResponse;
use Illuminate\Support\Facades\DB;
use LogicException;
use Modules\Activities\Support\GroupCalendar;
use RuntimeException;

final class ClassOccurrenceLookup
{
    private const MAX_READ_KEYS = 20000;

    private const MAX_LOCKED_KEYS = 1000;

    private const CHUNK = 500;

    /** A global ordinary identity, never an actual-date or trainer identity. */
    public static function key(array $identity): string
    {
        $groupId = $identity['groupId'] ?? null;
        $slotKey = $identity['slotKey'] ?? null;
        $week = $identity['occurrenceWeek'] ?? null;
        if (! is_int($groupId) || $groupId < 1
            || ! is_string($slotKey) || preg_match('/\A[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}\z/', $slotKey) !== 1
            || ! is_string($week) || GroupCalendar::weekday($week) !== 0) {
            throw new LogicException('Invalid canonical class occurrence identity.');
        }

        return $groupId.'|'.$slotKey.'|'.$week;
    }

    /**
     * Read only identity and actual ID. The caller owns the primary snapshot
     * or, for writes, the outer Manager/owner transaction and lock order.
     * Locked calls concern one group only; never acquire new owner locks here.
     *
     * @return array<string, int>
     */
    public function find(array $identities, bool $locked = false): array
    {
        if (DB::transactionLevel() !== 1) {
            throw new LogicException('Occurrence lookup requires the caller-owned outer transaction.');
        }
        if (count($identities) > ($locked ? self::MAX_LOCKED_KEYS : self::MAX_READ_KEYS)) {
            throw $locked
                ? new BusinessException(ApiResponse::text('activities.group_generation_limit'), 409, 'GROUP_GENERATION_LIMIT')
                : new BusinessException(ApiResponse::text('activities.class_calendar_limit'), 409, 'CLASS_CALENDAR_LIMIT');
        }

        $keys = [];
        $owner = null;
        foreach ($identities as $identity) {
            $key = self::key($identity);
            if (isset($keys[$key])) {
                throw new LogicException('Duplicate requested class occurrence identity.');
            }
            if ($locked && $owner !== null && $owner !== $identity['groupId']) {
                throw new LogicException('Locked occurrence lookup must concern one group.');
            }
            $owner = $identity['groupId'];
            $keys[$key] = [
                'groupId' => $identity['groupId'],
                'slotKey' => $identity['slotKey'],
                'occurrenceWeek' => $identity['occurrenceWeek'],
            ];
        }
        ksort($keys, SORT_STRING);

        $found = [];
        foreach (array_chunk($keys, self::CHUNK, true) as $chunk) {
            $query = DB::connection()->table('activity_classes')->useWritePdo()
                ->where(function ($query) use ($chunk): void {
                    foreach ($chunk as $identity) {
                        $query->orWhere(fn ($tuple) => $tuple->where('group_id', $identity['groupId'])
                            ->where('slot_key', $identity['slotKey'])
                            ->where('occurrence_week', $identity['occurrenceWeek']));
                    }
                })
                ->orderBy('group_id')->orderBy('slot_key')->orderBy('occurrence_week')
                ->limit(count($chunk) + 1);
            if ($locked) {
                $query->lockForUpdate();
            }

            // The existing unique tuple excludes exceptional NULL identities.
            // No date/status/trainer predicates, link joins or model hydration.
            $rows = $query->get(['id', 'group_id', 'slot_key', 'occurrence_week']);
            if ($rows->count() > count($chunk)) {
                throw new RuntimeException('Occurrence lookup exceeded its unique identity bound.');
            }
            foreach ($rows as $row) {
                $group = filter_var($row->group_id, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
                $id = filter_var($row->id, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
                if ($group === false || $id === false) {
                    throw new RuntimeException('Unrepresentable class or group identity.');
                }
                $key = self::key(['groupId' => $group, 'slotKey' => $row->slot_key, 'occurrenceWeek' => $row->occurrence_week]);
                if (! isset($chunk[$key]) || isset($found[$key])) {
                    throw new RuntimeException('Unexpected or duplicate persisted class occurrence identity.');
                }
                $found[$key] = $id;
            }
        }

        return $found;
    }
}
