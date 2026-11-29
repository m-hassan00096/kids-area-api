<?php

namespace Tests\Feature;

use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Modules\People\Support\ChildAge;

class FamilyReadHttpTest extends AuthenticationHttpTestCase
{
    public function test_exact_index_and_detail_projections_filters_paging_and_read_counts(): void
    {
        $manager = $this->user('Family.Read.Manager');
        $browser = $this->browser($this->server());
        $this->assertSame(200, $browser->login($manager->username)->status);
        $path = '/api/v1/children';
        $empty = $browser->request('GET', $path);
        $this->assertSame(200, $empty->status);
        $this->assertSame(['items' => [], 'pagination' => ['total' => 0, 'currentPage' => 1, 'perPage' => 15, 'lastPage' => 1]], $empty->json()['data']);
        $this->assertSame('1', $empty->header('X-Test-Family-Reads'));

        $first = DB::table('guardians')->insertGetId(['name' => 'Guardian %_!,', 'phone' => '01000000001', 'address' => 'Private Address']);
        $second = DB::table('guardians')->insertGetId(['name' => 'Other Guardian', 'phone' => '01000000002', 'is_active' => 0]);
        $a = DB::table('children')->insertGetId(['name' => 'Same', 'gender' => 1, 'guardian_id' => $first, 'birth_date' => '2020-02-29', 'relationship' => 1, 'notes' => 'Private Notes', 'photo_path' => str_repeat('a', 32).'.png']);
        $b = DB::table('children')->insertGetId(['name' => 'Same', 'gender' => 2, 'guardian_id' => $second, 'is_active' => 0]);
        $c = DB::table('children')->insertGetId(['name' => 'Child %_!,', 'gender' => 2, 'guardian_id' => $first]);
        $response = $browser->request('GET', $path);
        $this->assertSame(200, $response->status, $response->header('X-Test-Exception-Class') ?? '');
        $this->assertSame('3', $response->header('X-Test-Family-Reads'));
        $this->assertSame('0', $response->header('X-Test-Family-Writes'));
        $this->assertSame('', $response->json()['message']);
        $this->assertSame([$c, $b, $a], array_column($response->json()['data']['items'], 'id'));
        $item = $response->json()['data']['items'][2];
        $age = ChildAge::completedYears(new DateTimeImmutable('2020-02-29'), now('Africa/Cairo')->toDateString());
        $this->assertSame(['id' => $a, 'name' => 'Same', 'gender' => 1, 'age' => $age, 'isActive' => 1, 'guardian' => [
            'id' => $first, 'name' => 'Guardian %_!,', 'phone' => '01000000001', 'isActive' => 1,
        ]], $item);
        $this->assertStringContainsString('no-store', $response->header('Cache-Control'));
        $this->assertTrue(Str::isUuid($response->header('X-Request-ID')));
        foreach ([
            ['sort' => 'name', 'ids' => [$c, $a, $b]],
            ['sort' => '-name', 'ids' => [$a, $b, $c]],
            ['sort' => 'id', 'ids' => [$a, $b, $c]],
            ['filter' => ['search' => '%_!,'], 'ids' => [$c, $a]],
            ['filter' => ['search' => '01000000002'], 'ids' => [$b]],
            ['filter' => ['search' => 'Same', 'isActive' => '0', 'gender' => '2', 'guardianId' => (string) $second], 'ids' => [$b]],
            ['filter' => ['search' => '    '], 'ids' => [$c, $b, $a]],
            ['filter' => ['search' => 'not-found'], 'ids' => []],
            ['filter' => ['search' => '%_!,', 'guardianId' => (string) $second], 'ids' => []],
        ] as $case) {
            $ids = $case['ids'];
            unset($case['ids']);
            $response = $browser->request('GET', $path.'?'.http_build_query($case));
            $this->assertSame(200, $response->status, $response->header('X-Test-Exception-Class') ?? '');
            $this->assertSame($ids, array_column($response->json()['data']['items'], 'id'));
            $this->assertSame($ids === [] ? '1' : '3', $response->header('X-Test-Family-Reads'));
        }
        $response = $browser->request('GET', $path.'?page='.PHP_INT_MAX.'&perPage=101');
        $this->assertSame(200, $response->status);
        $this->assertSame(['items' => [], 'pagination' => ['total' => 3, 'currentPage' => PHP_INT_MAX, 'perPage' => 100, 'lastPage' => 1]], $response->json()['data']);
        $this->assertSame('1', $response->header('X-Test-Family-Reads'));
        $response = $browser->request('GET', $path.'?page=2&perPage=1');
        $this->assertSame([$b], array_column($response->json()['data']['items'], 'id'));
        $this->assertSame('3', $response->header('X-Test-Family-Reads'));

        $detail = $browser->request('GET', $path.'/'.$a);
        $this->assertSame(200, $detail->status);
        $this->assertSame('2', $detail->header('X-Test-Family-Reads'));
        $this->assertSame(['id' => $a, 'name' => 'Same', 'gender' => 1, 'birthDate' => '2020-02-29', 'age' => $age,
            'relationship' => 1, 'notes' => 'Private Notes', 'isActive' => 1, 'hasPhoto' => true,
            'guardian' => ['id' => $first, 'name' => 'Guardian %_!,', 'phone' => '01000000001', 'address' => 'Private Address', 'isActive' => 1],
        ], $detail->json()['data']);
        $inactive = $browser->request('GET', $path.'/'.$b);
        $this->assertSame(0, $inactive->json()['data']['isActive']);
        $this->assertSame(0, $inactive->json()['data']['guardian']['isActive']);
        $this->assertNull($inactive->json()['data']['age']);
        $this->assertFalse($inactive->json()['data']['hasPhoto']);
        $this->assertSame(404, $browser->request('GET', $path.'/'.PHP_INT_MAX)->status);
        foreach (['?include=guardian', '?fields[children]=name', '?filter[unknown]=x', '?filter[gender]=3', '?filter[isActive]=true', '?filter[guardianId]=0', '?filter[search][]=x', '?sort=name,id', '?page=0', '?perPage=1.5', '?page='.PHP_INT_MAX.'0', '?filter[search]='.str_repeat('x', 101)] as $query) {
            $invalid = $browser->request('GET', $path.$query);
            $this->assertSame(422, $invalid->status, $query);
            $this->assertSame('0', $invalid->header('X-Test-Family-Reads'));
        }
    }

    public function test_completed_calendar_years_leap_day_and_null(): void
    {
        $birth = new DateTimeImmutable('2020-02-29');
        $this->assertSame(4, ChildAge::completedYears($birth, '2025-02-28'));
        $this->assertSame(5, ChildAge::completedYears($birth, '2025-03-01'));
        $this->assertSame(4, ChildAge::completedYears($birth, '2024-02-29'));
        $this->assertNull(ChildAge::completedYears(null, '2025-03-01'));
        $zone = new DateTimeZone('Africa/Cairo');
        $before = new DateTimeImmutable('2025-02-28T21:59:59Z');
        $after = new DateTimeImmutable('2025-02-28T22:00:00Z');
        $this->assertSame(4, ChildAge::completedYears($birth, $before->setTimezone($zone)->format('Y-m-d')));
        $this->assertSame(5, ChildAge::completedYears($birth, $after->setTimezone($zone)->format('Y-m-d')));
    }
}
