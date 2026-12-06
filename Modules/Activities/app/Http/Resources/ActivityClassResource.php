<?php

namespace Modules\Activities\Http\Resources;

use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use LogicException;
use Modules\Activities\Enums\ClassStatus;

final class ActivityClassResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $row = $this->resource['class'];
        $status = ClassStatus::tryFrom((int) $row->status);
        if ($status === null || ! in_array((int) $row->is_exceptional, [0, 1], true)) {
            throw new LogicException('Invalid persisted class status or kind.');
        }

        return [
            'id' => self::positiveId($row->id),
            'activity' => ['id' => self::positiveId($row->activity_id), 'name' => $row->activity_name],
            'group' => ['id' => self::positiveId($row->group_id), 'name' => $row->group_name],
            'trainers' => $this->resource['trainers'],
            'startsAt' => self::utc($row->starts_at),
            'endsAt' => self::utc($row->ends_at),
            'status' => $status->value,
            'isExceptional' => (bool) $row->is_exceptional,
            'isMaterialized' => true,
            'slotKey' => $row->slot_key,
            'occurrenceWeek' => $row->occurrence_week,
        ];
    }

    public static function positiveId(mixed $value): int
    {
        $id = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($id === false) {
            throw new LogicException('Unrepresentable persisted class projection identity.');
        }

        return $id;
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
