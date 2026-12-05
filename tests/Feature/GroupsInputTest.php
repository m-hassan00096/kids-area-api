<?php

namespace Tests\Feature;

use App\Support\ApiResponse;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use Illuminate\Validation\ValidationException;
use Modules\Activities\Http\Requests\ActivityGroupsIndexRequest;
use Modules\Activities\Http\Requests\CreateActivityGroupRequest;
use Modules\Activities\Http\Requests\UpdateActivityGroupRequest;
use Modules\Activities\Support\ActivityGroupInput;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class GroupsInputTest extends TestCase
{
    private const URL = '/api/v1/activity-groups';

    private const SLOT_KEY = 'd57ea6d6-463b-4d85-a37f-4475b8d25f87';

    protected function setUp(): void
    {
        parent::setUp();

        // In-process validation-only fixtures, never application routes.
        // Actual authorization/CSRF and route integration belong to T30/T32.
        Route::post(self::URL, static fn (CreateActivityGroupRequest $request) => ApiResponse::success($request->fields()));
        Route::put(self::URL, static fn (UpdateActivityGroupRequest $request) => ApiResponse::success($request->fields()));
        Route::get(self::URL, static fn (ActivityGroupsIndexRequest $request) => ApiResponse::success($request->criteria()));
    }

    public function test_exact_create_update_types_and_maximum_bounds(): void
    {
        $base = self::base();
        $base['name'] = "\u{00A0}مجموعة تجريبية\u{2003}";
        $base['activityId'] = PHP_INT_MAX;
        $base['trainerIds'] = [1, PHP_INT_MAX];
        $fields = ActivityGroupInput::validate($base, false);
        $this->assertSame([
            'name' => 'مجموعة تجريبية',
            'capacity' => null,
            'startDate' => '2028-02-29',
            'endDate' => null,
            'isActive' => true,
            'trainerIds' => [1, PHP_INT_MAX],
            'schedules' => [['dayOfWeek' => 0, 'startTime' => '09:00', 'endTime' => '10:00']],
            'activityId' => PHP_INT_MAX,
        ], $fields);
        $this->assertSame($fields, ActivityGroupInput::validate($fields, false));

        unset($base['activityId']);
        $base['isActive'] = false;
        $base['capacity'] = 4294967295;
        $base['endDate'] = '2028-02-29';
        $base['effectiveFrom'] = '2028-02-29';
        $base['name'] = str_repeat('ع', 255);
        $base['trainerIds'] = range(1, 10);
        $base['schedules'] = [];
        for ($hour = 0; $hour < 50; $hour++) {
            $start = $hour % 10;
            $slot = ['dayOfWeek' => intdiv($hour, 10), 'startTime' => sprintf('%02d:00', $start), 'endTime' => sprintf('%02d:00', $start + 1)];
            $base['schedules'][] = $hour === 0 ? $slot + ['slotKey' => self::SLOT_KEY] : $slot;
        }
        $fields = ActivityGroupInput::validate($base, true);
        $this->assertCount(10, $fields['trainerIds']);
        $this->assertCount(50, $fields['schedules']);
        $this->assertSame(self::SLOT_KEY, $fields['schedules'][0]['slotKey']);
        $this->assertSame(4294967295, $fields['capacity']);
        $this->assertFalse($fields['isActive']);
        $this->assertArrayNotHasKey('activityId', $fields);
        $this->assertSame($fields, ActivityGroupInput::validate($fields, true));
    }

    #[DataProvider('invalidInputs')]
    public function test_invalid_payloads_return_safe_exact_field_errors(array $data, bool $updating, string $field): void
    {
        try {
            ActivityGroupInput::validate($data, $updating);
            $this->fail('Invalid group payload was accepted.');
        } catch (ValidationException $exception) {
            $this->assertSame([$field => [ApiResponse::text('api.errors.validation')]], $exception->errors());
        }
    }

    public static function invalidInputs(): array
    {
        $base = self::base();
        $update = $base;
        unset($update['activityId']);
        $update['isActive'] = true;
        $cases = [];
        foreach ([
            'activityId' => [null, 0, -1, '1', true, 1.0, []],
            'name' => [null, '', " \u{00A0} ", str_repeat('ع', 256), "\xFF", 1],
            'capacity' => [0, -1, 4294967296, '1', 1.0, true, []],
            'startDate' => [null, '2027-02-29', '0999-12-31', '2028-2-29', '2028-02-29T00:00:00Z', 20280229],
            'endDate' => ['2028-02-28', '2028-02-30', '', false],
            'isActive' => [0, 1, 'true', '1', null, []],
            'trainerIds' => [[], range(1, 11), (object) ['0' => 1], [2 => 1]],
            'schedules' => [[], array_fill(0, 51, $base['schedules'][0]), (object) ['0' => $base['schedules'][0]]],
        ] as $field => $values) {
            foreach ($values as $value) {
                $cases[] = [array_replace($base, [$field => $value]), false, $field];
            }
        }
        foreach (['1', true, 1.0, 0] as $value) {
            $cases[] = [array_replace($base, ['trainerIds' => [$value]]), false, 'trainerIds.0'];
        }
        $cases[] = [array_replace($base, ['trainerIds' => [1, 1]]), false, 'trainerIds.1'];
        foreach (['name', 'startDate', 'trainerIds', 'schedules', 'activityId'] as $key) {
            $missing = $base;
            unset($missing[$key]);
            $cases[] = [$missing, false, $key];
        }
        $missing = $update;
        unset($missing['isActive']);
        $cases[] = [$missing, true, 'isActive'];
        foreach (['id', 'activity_id', 'createdAt', 'effectiveFrom', '_method'] as $unknown) {
            $cases[] = [$base + [$unknown => null], false, 'request'];
        }
        $cases[] = [$update + ['activityId' => 1], true, 'request'];
        $cases[] = [$update + ['effectiveFrom' => null], true, 'effectiveFrom'];
        $cases[] = [$update + ['effectiveFrom' => '2028-02-30'], true, 'effectiveFrom'];
        $slot = $base['schedules'][0];
        foreach ([['dayOfWeek', 7], ['dayOfWeek', -1], ['dayOfWeek', '0'], ['dayOfWeek', 0.0], ['dayOfWeek', false], ['startTime', '24:00'], ['startTime', '9:00'], ['startTime', '09:00:00'], ['startTime', 900], ['endTime', '08:59'], ['endTime', '09:00'], ['endTime', '10:60']] as [$field, $value]) {
            $cases[] = [array_replace($base, ['schedules' => [array_replace($slot, [$field => $value])]]), false, 'schedules.0.'.$field];
        }
        foreach (['slotKey', 'id', 'day_of_week', 'effectiveTo'] as $unknown) {
            $cases[] = [array_replace($base, ['schedules' => [$slot + [$unknown => self::SLOT_KEY]]]), false, 'schedules.0'];
        }
        foreach ([null, '', 'D57EA6D6-463B-4D85-A37F-4475B8D25F87', 'd57ea6d6-463b-5d85-a37f-4475b8d25f87'] as $key) {
            $cases[] = [array_replace($update, ['schedules' => [$slot + ['slotKey' => $key]]]), true, 'schedules.0.slotKey'];
        }
        $cases[] = [array_replace($update, ['schedules' => [$slot + ['slotKey' => self::SLOT_KEY], array_replace($slot, ['dayOfWeek' => 1]) + ['slotKey' => self::SLOT_KEY]]]), true, 'schedules.1.slotKey'];
        $cases[] = [array_replace($base, ['schedules' => [$slot, ['dayOfWeek' => 0, 'startTime' => '09:30', 'endTime' => '09:45']]]), false, 'schedules.1.startTime'];
        $cases[] = [array_replace($base, ['schedules' => [null]]), false, 'schedules.0'];
        $cases[] = [array_replace($base, ['schedules' => [[]]]), false, 'schedules.0.dayOfWeek'];

        return $cases;
    }

    public function test_raw_json_form_requests_and_transport_errors(): void
    {
        $base = self::base();
        $this->postJson(self::URL, $base)->assertOk()->assertJsonPath('data.isActive', true)->assertJsonPath('data.capacity', null);
        unset($base['activityId']);
        $base['isActive'] = false;
        $base['schedules'][0]['slotKey'] = self::SLOT_KEY;
        $this->putJson(self::URL, $base)->assertOk()->assertJsonPath('data.schedules.0.slotKey', self::SLOT_KEY);
        $this->putJson(self::URL, $base + ['activityId' => 1])->assertUnprocessable()->assertJsonValidationErrors('request');
        $this->postJson(self::URL.'?unexpected=1', self::base())->assertUnprocessable()->assertJsonValidationErrors('request');
        $this->post(self::URL, self::base(), ['Accept' => 'application/json'])->assertUnprocessable()->assertJsonValidationErrors('request');
        $this->postJson(self::URL, $base, ['X-HTTP-Method-Override' => 'PUT'])->assertUnprocessable()->assertJsonValidationErrors('request');

        $raw = json_encode(self::base(), JSON_THROW_ON_ERROR);
        $this->call('POST', self::URL, [], [], ['unexpected' => UploadedFile::fake()->create('fixture.txt')], ['CONTENT_TYPE' => 'application/json'], $raw)
            ->assertUnprocessable()->assertJsonValidationErrors('request');
        foreach (['{"name":', "{\xFF}"] as $bad) {
            $this->call('POST', self::URL, [], [], [], ['CONTENT_TYPE' => 'application/json'], $bad)
                ->assertBadRequest()->assertExactJson(['success' => false, 'message' => ApiResponse::text('api.errors.bad_request'), 'errors' => []]);
        }
        $wrongTrainers = json_encode(array_replace(self::base(), ['trainerIds' => (object) ['0' => 1]]), JSON_THROW_ON_ERROR);
        $wrongSlots = json_encode(array_replace(self::base(), ['schedules' => (object) ['0' => self::base()['schedules'][0]]]), JSON_THROW_ON_ERROR);
        foreach (['[]', 'null', '123', '"name"', $wrongTrainers, $wrongSlots] as $bad) {
            $this->call('POST', self::URL, [], [], [], ['CONTENT_TYPE' => 'application/json'], $bad)->assertUnprocessable();
        }
        $float = json_encode(array_replace(self::base(), ['activityId' => 1.0]), JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION);
        $this->call('POST', self::URL, [], [], [], ['CONTENT_TYPE' => 'application/json'], $float)->assertUnprocessable()->assertJsonValidationErrors('activityId');
        $this->postJson(self::URL, array_replace(self::base(), ['schedules' => [['dayOfWeek' => 0, 'startTime' => '9:00', 'endTime' => '10:00']]]))
            ->assertUnprocessable()->assertExactJson([
                'success' => false,
                'message' => ApiResponse::text('api.errors.validation'),
                'errors' => ['schedules.0.startTime' => [ApiResponse::text('api.errors.validation')]],
            ]);
    }

    public function test_index_raw_literals_allowlist_and_pagination(): void
    {
        $search = '  أ,_%!  ';
        $filter = ['search' => $search, 'activityId' => (string) PHP_INT_MAX, 'trainerId' => '5', 'isActive' => '0'];
        $criteria = [
            'requested' => $filter, 'search' => $search, 'activityId' => PHP_INT_MAX, 'trainerId' => 5,
            'isActive' => false, 'sort' => '-name', 'page' => 2, 'perPage' => 100,
        ];
        $this->assertSame($criteria, ActivityGroupInput::index(['filter' => $filter, 'sort' => '-name', 'page' => '002', 'perPage' => '500']));
        $this->bodylessGet(self::URL.'?'.http_build_query(['filter' => $filter, 'sort' => '-name', 'page' => '002', 'perPage' => '500']))
            ->assertOk()->assertExactJson(['success' => true, 'message' => '', 'data' => $criteria]);
        $this->bodylessGet(self::URL)->assertOk()->assertJsonPath('data.page', 1)->assertJsonPath('data.perPage', 15)->assertJsonPath('data.sort', '-id');
        $this->bodylessGet(self::URL.'?filter[search]=')->assertOk()->assertJsonPath('data.search', '');
        foreach ([
            ['include=activity', 'request'], ['filter=bad', 'filter'], ['filter[unknown]=1', 'filter'],
            ['filter[activityId]=01', 'filter.activityId'], ['filter[trainerId]=1,2', 'filter.trainerId'],
            ['filter[trainerId][]=1', 'filter.trainerId'], ['filter[activityId]=0', 'filter.activityId'],
            ['filter[activityId]='.PHP_INT_MAX.'0', 'filter.activityId'], ['filter[isActive]=true', 'filter.isActive'],
            ['filter[isActive]=', 'filter.isActive'], ['filter[search][]=text', 'filter.search'],
            ['filter[search]='.str_repeat('a', 256), 'filter.search'], ['sort=name,id', 'sort'], ['sort[]=name', 'sort'],
            ['perPage=0', 'perPage'], ['perPage=-1', 'perPage'], ['perPage=1.0', 'perPage'],
            ['perPage='.PHP_INT_MAX.'0', 'perPage'], ['page=0', 'page'], ['page[]=2', 'page'],
        ] as [$query, $field]) {
            $this->bodylessGet(self::URL.'?'.$query)->assertUnprocessable()->assertJsonValidationErrors($field);
        }
        $this->call('GET', self::URL, [], [], [], ['CONTENT_TYPE' => 'application/json'], '{}')->assertUnprocessable()->assertJsonValidationErrors('request');
    }

    private function bodylessGet(string $url): TestResponse
    {
        return $this->get($url, ['Accept' => 'application/json']);
    }

    private static function base(): array
    {
        return [
            'activityId' => 1, 'name' => 'Synthetic group', 'startDate' => '2028-02-29',
            'trainerIds' => [1], 'schedules' => [['dayOfWeek' => 0, 'startTime' => '09:00', 'endTime' => '10:00']],
        ];
    }
}
