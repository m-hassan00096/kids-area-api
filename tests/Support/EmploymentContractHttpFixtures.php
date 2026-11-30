<?php

namespace Tests\Support;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

trait EmploymentContractHttpFixtures
{
    private function contractPath(int $employee, ?int $contract = null): string
    {
        return '/api/v1/employees/'.$employee.'/contracts'.($contract === null ? '' : '/'.$contract);
    }

    private function contractToday(AuthenticationBrowser $browser): CarbonImmutable
    {
        return CarbonImmutable::createFromTimestampMs($browser->timeMs, 'Africa/Cairo')->startOfDay();
    }

    private function contractTerms(int $type, CarbonImmutable $start, ?CarbonImmutable $end = null): array
    {
        return [
            'compensationType' => $type,
            'monthlySalary' => $type === 2 ? null : '87654321.23',
            'classRate' => $type === 1 ? null : '123456.78',
            'startDate' => $start->toDateString(),
            'endDate' => $end?->toDateString(),
            'notes' => 'Synthetic private contract notes',
        ];
    }

    private function contractCreate(AuthenticationBrowser $browser, int $employee, array $terms): int
    {
        $this->assertSame([], $this->contractData($browser->request('POST', $this->contractPath($employee), $terms), 201));

        return (int) DB::table('employment_contracts')->where('employee_id', $employee)->where('start_date', $terms['startDate'])->sole()->id;
    }

    private function contractData(AuthenticationHttpResponse $response, int $status = 200): array
    {
        $this->assertSame($status, $response->status, $response->header('X-Test-Exception-Class') ?? '');
        $json = $response->json();
        $this->assertSame(['success', 'message', 'data'], array_keys($json));
        $this->assertTrue($json['success']);
        $this->assertStringContainsString('no-store', $response->header('Cache-Control') ?? '');
        $this->assertStringContainsString('private', $response->header('Cache-Control') ?? '');

        return $json['data'];
    }

    private function contractConflict(AuthenticationHttpResponse $response, string $code): void
    {
        $this->assertSame(409, $response->status, $response->header('X-Test-Exception-Class') ?? '');
        $this->assertSame($code, $response->json()['errors']['code']);
        $this->assertArrayNotHasKey('data', $response->json());
        $this->assertStringContainsString('no-store', $response->header('Cache-Control') ?? '');
    }

    private function contractInspect(): array
    {
        return ['headers' => ['X-Identity-Test-Inspect' => '1']];
    }
}
