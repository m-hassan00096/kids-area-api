<?php

namespace Tests\Feature;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Modules\Identity\Services\EmploymentContractsActivation;
use Tests\Support\EmployeeHttpFixtures;
use Tests\Support\EmploymentContractHttpFixtures;

class EmploymentContractApiHttpTest extends AuthenticationHttpTestCase
{
    use EmployeeHttpFixtures, EmploymentContractHttpFixtures;

    public function test_registered_queries_exact_projection_filters_pagination_and_hire_date(): void
    {
        $manager = $this->user('Contract.Api.Manager');
        $browser = $this->browser($this->server());
        $this->assertSame(200, $browser->login($manager->username)->status);
        $today = $this->contractToday($browser);
        $job = $this->employeeJob();
        $employee = $this->employeeRow($job);
        $other = $this->employeeRow($job, 'Other contract employee');
        $path = $this->contractPath($employee);
        $employeePath = '/api/v1/employees/'.$employee;
        $this->assertSame(['items' => [], 'pagination' => ['total' => 0, 'currentPage' => 1, 'perPage' => 15, 'lastPage' => 1]], $this->contractData($browser->request('GET', $path)));
        $this->assertNull($this->contractData($browser->request('GET', $employeePath))['hireDate']);

        // Insert out of chronological order to prove sorting is not by insert ID.
        $futureTerms = $this->contractTerms(2, $today->addDay(), $today->addDays(10));
        $future = $this->contractCreate($browser, $employee, $futureTerms);
        $this->assertSame($futureTerms['startDate'], $this->contractData($browser->request('GET', $employeePath))['hireDate']);
        $expiredTerms = $this->contractTerms(1, $today->subDays(40), $today->subDays(30));
        $expired = $this->contractCreate($browser, $employee, $expiredTerms);
        $activeTerms = $this->contractTerms(3, $today, $today);
        $active = $this->contractCreate($browser, $employee, $activeTerms);
        $otherId = $this->contractCreate($browser, $other, $activeTerms);

        $response = $browser->request('GET', $path, options: $this->contractInspect());
        $data = $this->contractData($response);
        $this->assertSame('', $response->json()['message']);
        $this->assertSame('2', $response->header('X-Test-Contracts-Reads'));
        $this->assertSame('0', $response->header('X-Test-Employees-Sensitive-Query-Visible'));
        $this->assertSame('1', $response->header('X-Test-Redacted'));
        $this->assertSame([$future, $active, $expired], array_column($data['items'], 'id'));
        $this->assertSame([1, 2, 3], array_column($data['items'], 'status'));
        $this->assertSame(['total' => 3, 'currentPage' => 1, 'perPage' => 15, 'lastPage' => 1], $data['pagination']);
        $expected = [
            'id' => $active, 'compensationType' => 3, 'monthlySalary' => '87654321.23', 'classRate' => '123456.78',
            'startDate' => $today->toDateString(), 'endDate' => $today->toDateString(), 'status' => 2, 'version' => 1,
        ];
        $this->assertSame($expected, $data['items'][1]);
        $detail = $browser->request('GET', $path.'/'.$active, options: $this->contractInspect());
        $this->assertSame($expected + ['notes' => $activeTerms['notes'], 'terminationReason' => null], $this->contractData($detail));
        $this->assertSame('1', $detail->header('X-Test-Contracts-Reads'));
        $this->assertSame('0', $detail->header('X-Test-Employees-Sensitive-Query-Visible'));
        foreach ([
            ['sort' => 'id', 'ids' => [$future, $expired, $active]],
            ['sort' => '-id', 'ids' => [$active, $expired, $future]],
            ['sort' => 'startDate', 'ids' => [$expired, $active, $future]],
            ['sort' => '-startDate', 'ids' => [$future, $active, $expired]],
        ] as $case) {
            $this->assertSame($case['ids'], array_column($this->contractData($browser->request('GET', $path.'?sort='.$case['sort']))['items'], 'id'));
        }
        foreach ([1 => $future, 2 => $active, 3 => $expired] as $status => $id) {
            $this->assertSame([$id], array_column($this->contractData($browser->request('GET', $path.'?'.http_build_query(['filter' => ['status' => $status]])))['items'], 'id'));
        }
        foreach ([1 => $expired, 2 => $future, 3 => $active] as $type => $id) {
            $this->assertSame([$id], array_column($this->contractData($browser->request('GET', $path.'?'.http_build_query(['filter' => ['compensationType' => $type]])))['items'], 'id'));
        }
        $params = ['filter' => ['startDateFrom' => $today->toDateString(), 'startDateTo' => $today->toDateString(), 'status' => 2, 'compensationType' => 3]];
        $this->assertSame([$active], array_column($this->contractData($browser->request('GET', $path.'?'.http_build_query($params)))['items'], 'id'));
        $page = $this->contractData($browser->request('GET', $path.'?perPage=2&page=2'));
        $this->assertSame([$expired], array_column($page['items'], 'id'));
        $this->assertSame(['total' => 3, 'currentPage' => 2, 'perPage' => 2, 'lastPage' => 2], $page['pagination']);
        $this->assertSame(100, $this->contractData($browser->request('GET', $path.'?perPage=1000'))['pagination']['perPage']);
        $this->assertSame([], $this->contractData($browser->request('GET', $path.'?page='.PHP_INT_MAX))['items']);
        $this->assertSame(404, $browser->request('GET', $path.'/'.$otherId)->status);
        $this->assertSame(404, $browser->request('GET', $this->contractPath(999999))->status);

        $employeeDetail = $browser->request('GET', $employeePath, options: $this->contractInspect());
        $this->assertSame($expiredTerms['startDate'], $this->contractData($employeeDetail)['hireDate']);
        $this->assertSame('1', $employeeDetail->header('X-Test-Contracts-Reads'));
        $employees = $browser->request('GET', '/api/v1/employees', options: $this->contractInspect());
        $this->assertSame('0', $employees->header('X-Test-Contracts-Reads'));
        foreach ($this->contractData($employees)['items'] as $item) {
            $this->assertSame(['id', 'name', 'phone', 'job', 'attendanceType', 'photo', 'isActive'], array_keys($item));
        }
        foreach ([$employeeDetail, $employees, $browser->me()] as $outside) {
            foreach (['87654321.23', '123456.78', 'Synthetic private contract notes', 'monthlySalary', 'classRate', 'terminationReason'] as $secret) {
                $this->assertStringNotContainsString($secret, $outside->body);
            }
        }
    }

    public function test_registered_mutations_replacement_inactive_notes_and_no_reopen(): void
    {
        $manager = $this->user('Contract.Api.Mutations');
        $browser = $this->browser($this->server());
        $this->assertSame(200, $browser->login($manager->username)->status);
        $today = $this->contractToday($browser);
        $job = $this->employeeJob();
        $employee = $this->employeeRow($job);
        $path = $this->contractPath($employee);
        $old = $this->contractCreate($browser, $employee, $this->contractTerms(1, $today->subDays(10)));
        $next = $this->contractTerms(3, $today->addDays(5));
        $this->contractConflict($browser->request('POST', $path, $next), 'CONTRACT_CONFIRMATION_REQUIRED');
        $future = $this->contractCreate($browser, $employee, $next + ['closePreviousContract' => [
            'id' => $old, 'version' => 1, 'reason' => 'Synthetic confirmed renewal',
        ]]);
        $closed = $this->contractData($browser->request('GET', $path.'/'.$old));
        $this->assertSame($today->addDays(4)->toDateString(), $closed['endDate']);
        $this->assertSame('Synthetic confirmed renewal', $closed['terminationReason']);
        $this->assertSame(2, $closed['version']);
        $edit = array_replace($next, ['monthlySalary' => '12345678.90', 'version' => 1]);
        $this->assertSame([], $this->contractData($browser->request('PUT', $path.'/'.$future, $edit)));
        $this->assertSame(2, $this->contractData($browser->request('GET', $path.'/'.$future))['version']);
        $this->contractConflict($browser->request('PUT', $path.'/'.$old, $this->contractTerms(1, $today->subDays(10)) + ['version' => 2]), 'CONTRACT_STATE_CHANGED');
        $this->assertSame([], $this->contractData($browser->request('PUT', '/api/v1/employees/'.$employee, $this->employeeFields($job) + ['isActive' => 0])));
        $this->contractConflict($browser->request('PUT', $path.'/'.$future, array_replace($edit, ['version' => 2])), 'CONTRACT_STATE_CHANGED');
        $this->assertSame([], $this->contractData($browser->request('PUT', $path.'/'.$future, ['notes' => '  ملاحظات فقط  ', 'version' => 2])));
        $futureDetail = $this->contractData($browser->request('GET', $path.'/'.$future));
        $this->assertSame('ملاحظات فقط', $futureDetail['notes']);
        $this->assertSame(3, $futureDetail['version']);
        $this->assertSame([], $this->contractData($browser->request('POST', $path.'/'.$old.'/terminate', ['endDate' => $today->toDateString(), 'reason' => 'Synthetic final termination', 'version' => 2])));
        $this->assertSame([], $this->contractData($browser->request('DELETE', $path.'/'.$future.'?version=3')));
        $this->assertSame(1, DB::table('employment_contracts')->count());
        $this->assertSame($today->toDateString(), DB::table('employment_contracts')->sole()->end_date);
        $this->contractConflict($browser->request('DELETE', $path.'/'.$old.'?version=3'), 'CONTRACT_STATE_CHANGED');
        $this->contractConflict($browser->request('DELETE', '/api/v1/employees/'.$employee), 'EMPLOYEE_REFERENCED');
    }

    public function test_registered_activation_transition_and_cairo_calendar_boundary(): void
    {
        $manager = $this->user('Contract.Api.Calendar');
        $browser = $this->browser($this->server(), false);
        $browser->timeMs = CarbonImmutable::parse('2027-01-01T21:59:59Z')->getTimestamp() * 1000;
        $this->assertSame(204, $browser->handshake()->status);
        $this->assertSame(200, $browser->login($manager->username)->status);
        $job = $this->employeeJob();
        $employee = $this->employeeRow($job);
        $path = $this->contractPath($employee);
        $today = CarbonImmutable::parse('2027-01-01', 'Africa/Cairo');
        $id = $this->contractCreate($browser, $employee, $this->contractTerms(1, $today->addDay(), $today->addDay()));
        $this->assertSame(1, $this->contractData($browser->request('GET', $path.'/'.$id))['status']);
        $this->assertSame([$id], array_column($this->contractData($browser->request('GET', $path.'?filter[status]=1'))['items'], 'id'));
        $browser->timeMs += 2000;
        $this->assertSame(2, $this->contractData($browser->request('GET', $path.'/'.$id))['status']);
        $this->assertSame([$id], array_column($this->contractData($browser->request('GET', $path.'?filter[status]=2'))['items'], 'id'));

        $marker = DB::table('identity_feature_provisions')->where('feature_key', EmploymentContractsActivation::FEATURE_KEY)->sole();
        DB::table('identity_feature_provisions')->where('feature_key', EmploymentContractsActivation::FEATURE_KEY)->delete();
        $detail = $browser->request('GET', '/api/v1/employees/'.$employee);
        $this->assertArrayNotHasKey('hireDate', $this->contractData($detail));
        $this->assertSame('0', $detail->header('X-Test-Contracts-Reads'));
        $this->contractConflict($browser->request('GET', $path), 'IDENTITY_SEED_REQUIRED');
        $this->contractConflict($browser->request('GET', '/api/v1/selects?selects=contractStatuses'), 'IDENTITY_SEED_REQUIRED');
        DB::table('identity_feature_provisions')->insert((array) $marker);
        DB::table('migrations')->where('migration', EmploymentContractsActivation::MIGRATION)->delete();
        $this->contractConflict($browser->request('GET', '/api/v1/employees/'.$employee), 'IDENTITY_SEED_REQUIRED');
        $this->contractConflict($browser->request('GET', $path), 'IDENTITY_SEED_REQUIRED');
        // Guarded disposable test only: emulate exact F01 database before F02.
        DB::table('identity_feature_provisions')->where('feature_key', EmploymentContractsActivation::FEATURE_KEY)->delete();
        Schema::drop('employment_contracts');
        $oldDetail = $browser->request('GET', '/api/v1/employees/'.$employee);
        $this->assertArrayNotHasKey('hireDate', $this->contractData($oldDetail));
        $this->assertSame('0', $oldDetail->header('X-Test-Contracts-Reads'));
        $this->contractConflict($browser->request('GET', $path), 'IDENTITY_SEED_REQUIRED');
    }
}
