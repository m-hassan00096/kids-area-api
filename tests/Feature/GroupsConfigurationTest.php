<?php

namespace Tests\Feature;

use App\Exceptions\BusinessException;
use DateTimeImmutable;
use Modules\Activities\Support\GroupCalendar;
use Modules\Activities\Support\GroupConfiguration;
use Tests\TestCase;

class GroupsConfigurationTest extends TestCase
{
    private const KEY = 'd57ea6d6-463b-4d85-a37f-4475b8d25f87';

    private const PENDING = '334ea6d6-463b-4d85-a37f-4475b8d25f87';

    public function test_replacement_retains_history_and_stable_keys_and_supersedes_pending_rows(): void
    {
        $service = new GroupConfiguration;
        $clock = $this->clock('2026-12-06T08:00:00Z');
        $slot = $this->slot(1, self::KEY, 2, '2026-12-01', '2026-12-20');
        $pending = $this->slot(2, self::KEY, 4, '2026-12-20', null);
        $newPending = $this->slot(3, self::PENDING, 6, '2026-12-20', null);
        $trainers = [['id' => 7, 'employeeId' => 1, 'effectiveFrom' => '2026-12-01', 'effectiveTo' => null]];
        $desired = [
            ['slotKey' => self::KEY, 'dayOfWeek' => 3, 'startTime' => '10:00', 'endTime' => '11:00'],
            ['slotKey' => self::PENDING, 'dayOfWeek' => 6, 'startTime' => '09:00', 'endTime' => '10:00'],
            ['dayOfWeek' => 0, 'startTime' => '09:00', 'endTime' => '10:00'],
        ];
        $result = $service->reconcile($clock, '2026-12-01', null, '2026-12-10', [$slot, $pending, $newPending], $trainers, $desired, [1, 2], '2026-12-01', null);
        $this->assertTrue($result['changed']);
        $this->assertSame([1 => '2026-12-10'], $result['schedules']['updates']);
        $this->assertSame([2, 3], $result['schedules']['discards']);
        $this->assertCount(3, $result['schedules']['inserts']);
        $this->assertSame(self::KEY, $result['schedules']['inserts'][0]['slotKey']);
        $this->assertSame(self::PENDING, $result['schedules']['inserts'][1]['slotKey']);
        $this->assertMatchesRegularExpression('/\A[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}\z/', $result['schedules']['inserts'][2]['slotKey']);
        $this->assertSame('2026-12-01', $result['schedules']['rows'][0]['effectiveFrom']);
        $this->assertSame('2026-12-10', $result['schedules']['rows'][0]['effectiveTo']);
        $this->assertSame([], $result['trainers']['updates']);
        $this->assertSame(2, $result['trainers']['inserts'][0]['employeeId']);
        $this->assertSame('2026-12-10', $result['trainers']['inserts'][0]['effectiveFrom']);
    }

    public function test_identical_write_and_same_day_history_protection(): void
    {
        $service = new GroupConfiguration;
        $clock = $this->clock('2026-12-06T08:00:00Z');
        $slots = [$this->slot(1, self::KEY, 0, '2026-12-01', null)];
        $trainers = [['id' => 1, 'employeeId' => 1, 'effectiveFrom' => '2026-12-01', 'effectiveTo' => null]];
        $same = [['slotKey' => self::KEY, 'dayOfWeek' => 0, 'startTime' => '09:00', 'endTime' => '10:00']];
        $result = $service->reconcile($clock, '2026-12-01', null, '2026-12-06', $slots, $trainers, $same, [1], '2026-12-01', null);
        $this->assertFalse($result['changed']);
        $this->assertSame($slots, $result['schedules']['rows']);
        $this->assertSame($trainers, $result['trainers']['rows']);
        $this->assertConflict(fn () => $service->reconcile($clock, '2026-12-01', null, '2026-12-06', $slots, $trainers, $same, [2], '2026-12-01', null));
        $this->assertConflict(fn () => $service->reconcile($clock, '2026-12-01', null, '2026-12-07', $slots, $trainers, [['slotKey' => self::PENDING, 'dayOfWeek' => 0, 'startTime' => '09:00', 'endTime' => '10:00']], [1], '2026-12-01', null));
        $next = $service->reconcile($clock, '2026-12-01', null, '2026-12-07', $slots, $trainers, $same, [2], '2026-12-01', null);
        $this->assertSame([1 => '2026-12-07'], $next['trainers']['updates']);
        $this->assertSame([], $next['schedules']['updates']);
    }

    public function test_same_week_moves_preserve_old_occurrence_or_never_backfill(): void
    {
        $service = new GroupConfiguration;
        $week = '2026-12-06';
        $tuesday = ['date' => '2026-12-08', 'startTime' => '09:00'];
        $saturday = ['date' => '2026-12-12', 'startTime' => '09:00'];
        $clock = $this->clock('2026-12-07T00:00:00Z');
        $this->assertSame($tuesday, $service->reconcileWeek($clock, $week, '2026-12-09', $tuesday, $saturday));
        $this->assertNull($service->reconcileWeek($clock, $week, '2026-12-09', $saturday, $tuesday));
        $this->assertSame($saturday, $service->reconcileWeek($clock, $week, '2026-12-06', $tuesday, $saturday));
        $this->assertNull($service->reconcileWeek($clock, $week, '2026-12-09', null, $tuesday));
        $later = $this->clock('2026-12-09T00:00:00Z');
        $this->assertConflict(fn () => $service->reconcileWeek($later, $week, '2026-12-09', $saturday, $tuesday));
    }

    public function test_exact_boundary_replacement_and_pending_limit(): void
    {
        $service = new GroupConfiguration;
        $clock = $this->clock('2026-12-03T08:00:00Z');
        $trainers = [['id' => 1, 'employeeId' => 1, 'effectiveFrom' => '2026-12-01', 'effectiveTo' => null]];
        $slots = [$this->slot(1, self::KEY, 0, '2026-12-01', '2026-12-04'), $this->slot(2, self::KEY, 1, '2026-12-04', null)];
        $desired = [['slotKey' => self::KEY, 'dayOfWeek' => 2, 'startTime' => '09:00', 'endTime' => '10:00']];
        $result = $service->reconcile($clock, '2026-12-01', null, '2026-12-04', $slots, $trainers, $desired, [1], '2026-12-01', null);
        $this->assertSame([], $result['schedules']['updates']);
        $this->assertSame([2], $result['schedules']['discards']);
        $this->assertSame($slots[0], $result['schedules']['rows'][0]);
        $this->assertSame('2026-12-04', $result['schedules']['inserts'][0]['effectiveFrom']);
        $reloaded = $result['schedules']['rows'];
        $reloaded[1]['id'] = 3;
        $again = $service->reconcile($clock, '2026-12-01', null, '2026-12-04', $reloaded, $trainers, $desired, [1], '2026-12-01', null);
        $this->assertFalse($again['changed']);

        $versions = [$this->slot(1, self::KEY, 0, '2026-12-01', '2026-12-04')];
        for ($i = 0; $i < 12; $i++) {
            $from = GroupCalendar::addDays('2026-12-04', $i);
            $to = $i === 11 ? null : GroupCalendar::addDays($from, 1);
            $versions[] = $this->slot($i + 2, self::KEY, $i % 7, $from, $to);
        }
        try {
            $service->reconcile($clock, '2026-12-01', null, '2026-12-16', $versions, $trainers, $desired, [1], '2026-12-01', null);
            $this->fail('Thirteenth pending boundary accepted.');
        } catch (BusinessException $exception) {
            $this->assertSame(409, $exception->httpStatus);
            $this->assertSame('GROUP_SCHEDULE_LIMIT', $exception->errorCode);
        }

        $expired = $this->slot(8, self::PENDING, 0, '2026-11-01', '2026-12-01');
        $this->assertConflict(fn () => $service->reconcile($clock, '2026-12-01', null, '2026-12-04', [...$slots, $expired], $trainers, [array_replace($desired[0], ['slotKey' => self::PENDING])], [1], '2026-12-01', null));
    }

    private function slot(int $id, string $key, int $day, string $from, ?string $to): array
    {
        return ['id' => $id, 'slotKey' => $key, 'dayOfWeek' => $day, 'startTime' => '09:00', 'endTime' => '10:00', 'effectiveFrom' => $from, 'effectiveTo' => $to];
    }

    private function clock(string $instant): GroupCalendar
    {
        return GroupCalendar::at(new DateTimeImmutable($instant), 'Africa/Cairo');
    }

    private function assertConflict(callable $operation): void
    {
        try {
            $operation();
            $this->fail('Invalid effective change accepted.');
        } catch (BusinessException $exception) {
            $this->assertSame(409, $exception->httpStatus);
            $this->assertSame('GROUP_EFFECTIVE_DATE_CONFLICT', $exception->errorCode);
        }
    }
}
