<?php

namespace Tests\Feature;

use App\Support\ApiResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Route;
use Illuminate\Validation\ValidationException;
use Modules\Activities\Http\Requests\ActivityClassDetailRequest;
use Modules\Activities\Http\Requests\ActivityClassesIndexRequest;
use Modules\Activities\Http\Requests\MaterializeActivityClassRequest;
use Modules\Activities\Http\Requests\SynchronizeActivityClassesRequest;
use Modules\Activities\Support\ActivityClassInput;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

final class ClassesInputTest extends TestCase
{
    private const URL = '/api/v1/activity-classes';

    private const SYNC = '/api/v1/activity-groups/1/synchronize';

    private const SLOT = 'd57ea6d6-463b-4d85-a37f-4475b8d25f87';

    private const RANGE = 'filter[dateFrom]=2026-12-06&filter[dateTo]=2026-12-12';

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.business_timezone' => 'Africa/Cairo']);
        // Validation-only routes local to this test application, never
        // registered application routes or substitutes for native admission.
        Route::get(self::URL, static fn (ActivityClassesIndexRequest $request) => ApiResponse::success($request->criteria()));
        Route::get(self::URL.'/{class}', static fn (ActivityClassDetailRequest $request) => ApiResponse::success());
        Route::post(self::URL, static fn (MaterializeActivityClassRequest $request) => ApiResponse::success($request->fields()));
        // Replace the exact parameterized route in this validation-only app;
        // a literal /1 route must not compete with the real route matcher.
        Route::post('/api/v1/activity-groups/{group}/synchronize', static fn (SynchronizeActivityClassesRequest $request) => ApiResponse::success());
    }

    public function test_encoded_query_filters_types_utc_ranges_and_overflow_safe_pagination(): void
    {
        $raw = 'filter%5BdateFrom%5D=2026-12-06&filter%5BdateTo%5D=2026-12-12'
            .'&filter[activityId]='.PHP_INT_MAX.'&filter[groupId]=12&filter[trainerId]=7&filter[status]=0&filter[isMaterialized]=0'
            .'&page='.PHP_INT_MAX.'&perPage='.PHP_INT_MAX;
        $expected = [
            'dateFrom' => '2026-12-06',
            'dateTo' => '2026-12-12',
            'utcRanges' => [['from' => '2026-12-05 22:00:00', 'until' => '2026-12-12 22:00:00']],
            'activityId' => PHP_INT_MAX,
            'groupId' => 12,
            'trainerId' => 7,
            'status' => 0,
            'isMaterialized' => false,
            'page' => PHP_INT_MAX,
            'perPage' => 100,
        ];
        $this->assertSame($expected, ActivityClassInput::index($this->rawGet($raw)));
        $this->get(self::URL.'?'.$raw, ['Accept' => 'application/json'])->assertOk()->assertExactJson([
            'success' => true, 'message' => '', 'data' => $expected,
        ]);
        $this->get(self::URL.'?'.self::RANGE, ['Accept' => 'application/json'])
            ->assertOk()->assertJsonPath('data.page', 1)->assertJsonPath('data.perPage', 15)
            ->assertJsonPath('data.status', null)->assertJsonPath('data.isMaterialized', null);
        $padded = ActivityClassInput::index($this->rawGet(self::RANGE.'&page=002&perPage=0100'));
        $this->assertSame(2, $padded['page']);
        $this->assertSame(100, $padded['perPage']);
        $dst = ActivityClassInput::index($this->rawGet('filter[dateFrom]=2026-04-24&filter[dateTo]=2026-04-24'));
        $this->assertSame([['from' => '2026-04-23 22:00:00', 'until' => '2026-04-24 21:00:00']], $dst['utcRanges']);
        config(['app.business_timezone' => 'Pacific/Apia']);
        $skipped = ActivityClassInput::index($this->rawGet('filter[dateFrom]=2011-12-30&filter[dateTo]=2011-12-30'));
        $this->assertSame([], $skipped['utcRanges']);
    }

    #[DataProvider('invalidQueries')]
    public function test_raw_query_grammar_rejects_ambiguous_keys_and_invalid_values(string $raw, string $field): void
    {
        $this->reject($field, fn () => ActivityClassInput::index($this->rawGet($raw)));
    }

    public static function invalidQueries(): array
    {
        $base = self::RANGE;
        $cases = [
            ['', 'filter.dateFrom'],
            ['filter[dateFrom]=2026-12-06', 'filter.dateTo'],
            ['filter[dateFrom]=2026-12-32&filter[dateTo]=2026-12-12', 'filter.dateFrom'],
            ['filter[dateFrom]=2026-12-12&filter[dateTo]=2026-12-06', 'filter.dateTo'],
            ['filter[dateFrom]=2026-12-01&filter[dateTo]=2027-01-01', 'filter.dateTo'],
            ['filter[dateFrom]=9999-12-31&filter[dateTo]=9999-12-31', 'filter.dateTo'],
            ['filter[dateFrom]=1000-01-01&filter[dateTo]=1000-01-01', 'filter.dateTo'],
        ];
        foreach ([
            'page=1&page=2', 'page=1&%70age=2', 'filter%5BdateFrom%5D=2026-12-06',
            'filter=bad', 'filter[]=1', 'filter[groupId][]=1', 'filter[groupId]=1&filter[groupId][]=2',
            'filter[groupId]x=1', 'filter[status]=1&filter%5Bstatus%5D=1', 'filter%255Bstatus%255D=1',
            'per.Page=10', 'per+Page=10', 'sort=id', 'include=group', 'filter[unknown]=1',
            'page', 'page=%Q1', 'page=%', 'page=1&', '', 'page='.str_repeat('1', 8192),
        ] as $suffix) {
            $cases[] = [$base.'&'.$suffix, 'filter'];
        }
        foreach (['0', '-1', '01', '1.0', '1,2', '%2B1', '1%20', PHP_INT_MAX.'0'] as $value) {
            $cases[] = [$base.'&filter[activityId]='.$value, 'filter.activityId'];
            if ($value !== '01') {
                $cases[] = [$base.'&page='.$value, 'page'];
            }
        }
        foreach (['', '3', '01', 'true', '1,2'] as $value) {
            $cases[] = [$base.'&filter[status]='.$value, 'filter.status'];
        }
        foreach (['', '2', 'true', '01'] as $value) {
            $cases[] = [$base.'&filter[isMaterialized]='.$value, 'filter.isMaterialized'];
        }
        $cases[] = [$base.'&perPage=0', 'perPage'];
        $cases[] = [$base.'&perPage='.PHP_INT_MAX.'0', 'perPage'];

        return $cases;
    }

    public function test_projection_requires_representable_original_week_context_only_for_mixed_reads(): void
    {
        config(['app.business_timezone' => 'UTC']);
        $base = 'filter[dateFrom]=1000-01-01&filter[dateTo]=1000-01-01';
        $this->reject('filter.dateTo', fn () => ActivityClassInput::index($this->rawGet($base)));
        $this->reject('filter.dateTo', fn () => ActivityClassInput::index($this->rawGet($base.'&filter[isMaterialized]=0')));
        $actual = ActivityClassInput::index($this->rawGet($base.'&filter[isMaterialized]=1'));
        $this->assertSame([['from' => '1000-01-01 00:00:00', 'until' => '1000-01-02 00:00:00']], $actual['utcRanges']);
        $status = ActivityClassInput::index($this->rawGet($base.'&filter[status]=0'));
        $this->assertSame(0, $status['status']);
    }

    public function test_raw_and_normalized_query_bags_must_agree(): void
    {
        $request = $this->rawGet(self::RANGE);
        $request->query->set('page', '2');
        $this->reject('filter', fn () => ActivityClassInput::index($request));
        $request = $this->rawGet(self::RANGE.'&filter[groupId]=1');
        $request->query->set('filter', ['dateFrom' => '2026-12-06', 'dateTo' => '2026-12-12', 'groupId' => 1]);
        $this->reject('filter', fn () => ActivityClassInput::index($request));
    }

    public function test_store_uses_native_json_types_and_detects_duplicate_decoded_names(): void
    {
        $fields = ['groupId' => PHP_INT_MAX, 'slotKey' => self::SLOT, 'occurrenceWeek' => '2026-12-06'];
        $this->postJson(self::URL, $fields)->assertOk()->assertExactJson(['success' => true, 'message' => '', 'data' => $fields]);
        $raw = '{"group\u0049d":1,"slotKey":"'.self::SLOT.'","occurrenceWeek":"2026-12-06"}';
        $this->call('POST', self::URL, [], [], [], ['CONTENT_TYPE' => 'application/json'], $raw)->assertOk()->assertJsonPath('data.groupId', 1);
        foreach ([
            '{"groupId":2,"groupId":1,"slotKey":"'.self::SLOT.'","occurrenceWeek":"2026-12-06"}',
            '{"groupId":{"ignored":[1,{"nested":"quoted \"value\""}]},"group\u0049d":1,"slotKey":"'.self::SLOT.'","occurrenceWeek":"2026-12-06"}',
            '{"groupId":1,"slotKey":"'.self::SLOT.'","slot\u004bey":"'.self::SLOT.'","occurrenceWeek":"2026-12-06"}',
            '[]', 'null', '"string"', '1',
            json_encode($fields + ['status' => 0], JSON_THROW_ON_ERROR),
            str_repeat(' ', 2049).json_encode($fields, JSON_THROW_ON_ERROR),
        ] as $body) {
            $this->call('POST', self::URL, [], [], [], ['CONTENT_TYPE' => 'application/json'], $body)
                ->assertUnprocessable()->assertJsonValidationErrors('body');
        }

        foreach (['{"groupId":', "{\xFF}"] as $bad) {
            $this->call('POST', self::URL, [], [], [], ['CONTENT_TYPE' => 'application/json'], $bad)
                ->assertBadRequest()->assertExactJson(['success' => false, 'message' => ApiResponse::text('api.errors.bad_request'), 'errors' => []]);
        }
        foreach ([
            'groupId' => [null, 0, -1, '1', true, 1.0, [], (object) ['id' => 1]],
            'slotKey' => [null, strtoupper(self::SLOT), 'd57ea6d6-463b-1d85-a37f-4475b8d25f87', self::SLOT.' ', 1],
            'occurrenceWeek' => [null, '2026-12-07', '2026-02-29', '2026-12-6', '2026-12-06T00:00:00Z', 20261206],
        ] as $field => $invalid) {
            foreach ($invalid as $value) {
                $body = json_encode(array_replace($fields, [$field => $value]), JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION);
                $this->call('POST', self::URL, [], [], [], ['CONTENT_TYPE' => 'application/json'], $body)
                    ->assertUnprocessable()->assertJsonValidationErrors($field);
            }
            $missing = $fields;
            unset($missing[$field]);
            $this->postJson(self::URL, $missing)->assertUnprocessable()->assertJsonValidationErrors($field);
        }
        $overflow = '{"groupId":'.PHP_INT_MAX.'0,"slotKey":"'.self::SLOT.'","occurrenceWeek":"2026-12-06"}';
        $this->call('POST', self::URL, [], [], [], ['CONTENT_TYPE' => 'application/json'], $overflow)
            ->assertUnprocessable()->assertJsonValidationErrors('groupId');
    }

    public function test_all_four_requests_enforce_bodyless_query_and_method_boundaries(): void
    {
        $body = json_encode(['groupId' => 1, 'slotKey' => self::SLOT, 'occurrenceWeek' => '2026-12-06'], JSON_THROW_ON_ERROR);
        $this->get(self::URL.'/1', ['Accept' => 'application/json'])->assertOk();
        $this->post(self::SYNC, [], ['Accept' => 'application/json'])->assertOk();
        $this->get(self::URL.'/1?page=1')->assertUnprocessable()->assertJsonValidationErrors('filter');
        $this->post(self::SYNC.'?dateFrom=2026-12-06')->assertUnprocessable()->assertJsonValidationErrors('filter');
        foreach ([['GET', self::URL.'?'.self::RANGE], ['GET', self::URL.'/1'], ['POST', self::SYNC]] as [$method, $url]) {
            foreach (['{}', ' ', 'null'] as $content) {
                $this->call($method, $url, [], [], [], ['CONTENT_TYPE' => 'application/json'], $content)
                    ->assertUnprocessable()->assertJsonValidationErrors('body');
            }
        }
        $this->call('POST', self::URL.'?unexpected=1', [], [], [], ['CONTENT_TYPE' => 'application/json'], $body)
            ->assertUnprocessable()->assertJsonValidationErrors('filter');
        $this->post(self::URL, ['groupId' => 1])->assertUnprocessable()->assertJsonValidationErrors('body');
        $this->call('POST', self::URL, [], [], ['unexpected' => UploadedFile::fake()->create('fixture.txt')], ['CONTENT_TYPE' => 'application/json'], $body)
            ->assertUnprocessable()->assertJsonValidationErrors('body');
        $this->call('POST', self::URL, [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_X_HTTP_METHOD_OVERRIDE' => 'POST'], $body)
            ->assertUnprocessable()->assertJsonValidationErrors('method');
        $override = Request::create(self::SYNC, 'POST', server: ['HTTP_X_HTTP_METHOD_OVERRIDE' => 'PUT']);
        $this->reject('method', fn () => ActivityClassInput::bodyless($override, 'POST'));
    }

    private function rawGet(string $raw): Request
    {
        $request = Request::create(self::URL.($raw === '' ? '' : '?'.$raw), 'GET');
        // Symfony's synthetic request creator may normalize the original
        // query string. Native HTTP supplies the untouched server value.
        $request->server->set('QUERY_STRING', $raw);

        return $request;
    }

    private function reject(string $field, callable $operation): void
    {
        try {
            $operation();
            $this->fail('Invalid calendar transport accepted.');
        } catch (ValidationException $failure) {
            $this->assertSame([$field => [ApiResponse::text('api.errors.validation')]], $failure->errors());
        }
    }
}
