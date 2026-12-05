<?php

namespace Modules\Activities\Support;

use App\Exceptions\BusinessException;
use App\Support\ApiResponse;
use Illuminate\Support\Str;
use LogicException;

final class GroupConfiguration
{
    /**
     * Calculate a full-replacement version diff from canonical locked rows.
     * Rows carry id, effectiveFrom/effectiveTo, and slotKey or employeeId.
     * The caller must reconcile class references before persisting discarded
     * schedules; this helper performs no SQL or history deletion.
     */
    public function reconcile(
        GroupCalendar $clock,
        string $start,
        ?string $end,
        string $cutoff,
        array $oldSchedules,
        array $oldTrainers,
        array $schedules,
        array $trainerIds,
        string $oldStart,
        ?string $oldEnd,
    ): array {
        if ($cutoff < max($clock->today(), $start) || $cutoff > $clock->planningLimit() || ($end !== null && $cutoff > $end)) {
            self::conflict();
        }
        $this->validatePeriods($oldSchedules, 'slotKey');
        $this->validatePeriods($oldTrainers, 'employeeId');

        $known = [];
        foreach ($oldSchedules as $row) {
            if ($row['effectiveTo'] === null || $row['effectiveTo'] > $cutoff) {
                $known[$row['slotKey']] = true;
            }
        }
        $desiredSlots = [];
        foreach ($schedules as $slot) {
            $key = $slot['slotKey'] ?? null;
            if ($key === null) {
                $key = (string) Str::uuid();
            } elseif (! isset($known[$key])) {
                self::conflict();
            }
            if (isset($desiredSlots[$key])) {
                throw new LogicException('Duplicate canonical slot identity.');
            }
            $desiredSlots[$key] = ['slotKey' => $key, 'dayOfWeek' => $slot['dayOfWeek'], 'startTime' => $slot['startTime'], 'endTime' => $slot['endTime']];
        }
        $desiredTrainers = [];
        foreach ($trainerIds as $employeeId) {
            $desiredTrainers[$employeeId] = ['employeeId' => $employeeId];
        }

        $slotDiff = $this->replace($oldSchedules, $desiredSlots, 'slotKey', ['slotKey', 'dayOfWeek', 'startTime', 'endTime'], $cutoff);
        $trainerDiff = $this->replace($oldTrainers, $desiredTrainers, 'employeeId', ['employeeId'], $cutoff);
        $changed = $this->changed($slotDiff) || $this->changed($trainerDiff);
        if ($changed && $cutoff === $clock->today() && GroupCalendar::operatingOn($cutoff, $oldStart, $oldEnd)) {
            foreach ($oldSchedules as $slot) {
                if (GroupCalendar::effectiveOn($cutoff, $slot['effectiveFrom'], $slot['effectiveTo'])
                    && $slot['dayOfWeek'] === GroupCalendar::weekday($cutoff)
                    && ! $clock->isFuture($clock->resolve($cutoff, $slot['startTime']))) {
                    self::conflict();
                }
            }
        }

        $this->validatePeriods($slotDiff['rows'], 'slotKey');
        $this->validatePeriods($trainerDiff['rows'], 'employeeId');
        $this->assertBoundaries($clock, $start, $end, $slotDiff['rows'], $trainerDiff['rows']);

        return ['changed' => $changed, 'schedules' => $slotDiff, 'trainers' => $trainerDiff];
    }

    /**
     * Both nominal dates belong to the same original local Sunday week.
     * The proposed nominal date may precede its new effective boundary.
     * Preserve the old pre-cutoff occurrence, otherwise never backfill.
     * Actual class protection and time/version/assignment persistence follow
     * in the generation Action.
     */
    public function reconcileWeek(GroupCalendar $clock, string $week, string $cutoff, ?array $previous, ?array $proposed): ?array
    {
        if (GroupCalendar::weekday($week) !== 0) {
            throw new LogicException('Expected original Sunday occurrence week.');
        }
        foreach ([$previous, $proposed] as $nominal) {
            if ($nominal !== null && GroupCalendar::occurrenceWeek($nominal['date']) !== $week) {
                throw new LogicException('Occurrence does not belong to original week.');
            }
        }
        if ($previous !== null && $previous['date'] < $cutoff) {
            return $previous;
        }
        if ($proposed === null) {
            return null;
        }
        if ($previous !== null && $clock->isFuture($clock->resolve($previous['date'], $previous['startTime']))) {
            $clock->requireFutureMove($clock->resolve($proposed['date'], $proposed['startTime']));
        }

        return $proposed['date'] < $cutoff ? null : $proposed;
    }

    private function replace(array $rows, array $desired, string $identity, array $fields, string $cutoff): array
    {
        $result = ['updates' => [], 'discards' => [], 'inserts' => [], 'rows' => []];
        foreach ($rows as $row) {
            if ($row['effectiveTo'] !== null && $row['effectiveTo'] <= $cutoff) {
                $result['rows'][] = $row;

                continue;
            }
            $key = $row[$identity];
            $same = isset($desired[$key]) && $row['effectiveFrom'] <= $cutoff;
            if ($same) {
                foreach ($fields as $field) {
                    if ($row[$field] !== $desired[$key][$field]) {
                        $same = false;

                        break;
                    }
                }
            }
            if ($same) {
                unset($desired[$key]);
                if ($row['effectiveTo'] !== null) {
                    $result['updates'][$row['id']] = null;
                    $row['effectiveTo'] = null;
                }
                $result['rows'][] = $row;
            } elseif ($row['effectiveFrom'] < $cutoff) {
                $result['updates'][$row['id']] = $cutoff;
                $row['effectiveTo'] = $cutoff;
                $result['rows'][] = $row;
            } else {
                $result['discards'][] = $row['id'];
            }
        }
        foreach ($desired as $fields) {
            $new = $fields + ['id' => null, 'effectiveFrom' => $cutoff, 'effectiveTo' => null];
            $result['inserts'][] = $new;
            $result['rows'][] = $new;
        }

        return $result;
    }

    private function validatePeriods(array $rows, string $identity): void
    {
        $byKey = [];
        foreach ($rows as $row) {
            GroupCalendar::effectiveOn($row['effectiveFrom'], $row['effectiveFrom'], $row['effectiveTo']);
            $byKey[$row[$identity]][] = $row;
        }
        foreach ($byKey as $versions) {
            usort($versions, static fn (array $a, array $b): int => $a['effectiveFrom'] <=> $b['effectiveFrom']);
            $previous = null;
            foreach ($versions as $version) {
                if ($previous !== null && ($previous['effectiveTo'] === null || $previous['effectiveTo'] > $version['effectiveFrom'])) {
                    throw new LogicException('Overlapping persisted configuration versions.');
                }
                $previous = $version;
            }
        }
    }

    private function assertBoundaries(GroupCalendar $clock, string $start, ?string $end, array $slots, array $trainers): void
    {
        $lower = max($clock->today(), $start);
        if ($end !== null && $lower > $end) {
            return;
        }
        $boundaries = [$lower => true];
        $future = [];
        foreach ([$slots, $trainers] as $rows) {
            foreach ($rows as $row) {
                foreach ([$row['effectiveFrom'], $row['effectiveTo']] as $date) {
                    if ($date !== null && $date > $lower && ($end === null || $date <= $end)) {
                        $boundaries[$date] = true;
                    }
                    if ($date !== null && $date > $clock->today() && $date > $start) {
                        $future[$date] = true;
                    }
                }
            }
        }
        if (count($future) > 12) {
            self::limit();
        }
        foreach (array_keys($boundaries) as $date) {
            $count = static fn (array $rows): int => count(array_filter($rows, static fn (array $row): bool => GroupCalendar::effectiveOn($date, $row['effectiveFrom'], $row['effectiveTo'])));
            $slotCount = $count($slots);
            $trainerCount = $count($trainers);
            if ($slotCount < 1 || $trainerCount < 1) {
                self::conflict();
            }
            if ($slotCount > 50 || $trainerCount > 10) {
                self::limit();
            }
        }
    }

    private function changed(array $diff): bool
    {
        return $diff['updates'] !== [] || $diff['discards'] !== [] || $diff['inserts'] !== [];
    }

    private static function conflict(): never
    {
        throw new BusinessException(ApiResponse::text('activities.group_effective_date_conflict'), 409, 'GROUP_EFFECTIVE_DATE_CONFLICT');
    }

    private static function limit(): never
    {
        throw new BusinessException(ApiResponse::text('activities.group_schedule_limit'), 409, 'GROUP_SCHEDULE_LIMIT');
    }
}
