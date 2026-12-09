<?php

namespace Modules\Activities\Http\Resources;

use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use LogicException;
use Modules\Activities\Enums\ClassStatus;
use Modules\Activities\Support\ClassCalendarIdentity;

final class ActivityClassResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $row = $this->resource['class'];
        $materialized = $row->id !== null;
        $status = $materialized ? ClassStatus::tryFrom((int) $row->status) : null;
        if (($materialized && $status === null) || ! in_array((int) $row->is_exceptional, [0, 1], true)
            || (! $materialized && ($row->status !== null || $row->is_exceptional !== false || $row->slot_key === null || $row->occurrence_week === null))) {
            throw new LogicException('Invalid persisted class status or kind.');
        }

        return [
            'id' => $materialized ? ClassCalendarIdentity::positiveId($row->id) : null,
            'activity' => ['id' => ClassCalendarIdentity::positiveId($row->activity_id), 'name' => $row->activity_name],
            'group' => ['id' => ClassCalendarIdentity::positiveId($row->group_id), 'name' => $row->group_name],
            'trainers' => $this->resource['trainers'],
            'startsAt' => self::utc($row->starts_at),
            'endsAt' => self::utc($row->ends_at),
            'status' => $status?->value,
            'isExceptional' => (bool) $row->is_exceptional,
            'isMaterialized' => $materialized,
            'slotKey' => $row->slot_key,
            'occurrenceWeek' => $row->occurrence_week,
        ];
    }

    private static function utc(string $value): string
    {
        $instant = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $value, new DateTimeZone('UTC'));
        if ($instant === false || $instant->format('Y-m-d H:i:s') !== $value) {
            throw new LogicException('Invalid persisted UTC class instant.');
        }

        return $instant->format('Y-m-d\TH:i:s\Z');
    }
}
