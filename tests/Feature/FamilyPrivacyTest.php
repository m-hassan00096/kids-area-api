<?php

namespace Tests\Feature;

use App\Support\SensitiveQueryScope;
use Illuminate\Support\Facades\DB;
use Modules\People\Models\Child;
use RuntimeException;

class FamilyPrivacyTest extends AuthenticationHttpTestCase
{
    public function test_real_sensitive_routes_and_selects_suppress_bindings_restore_scope_and_report_safely(): void
    {
        $manager = $this->user('Family.Privacy.Manager');
        $browser = $this->browser($this->server());
        $this->assertSame(200, $browser->login($manager->username)->status);
        $guardian = DB::table('guardians')->insertGetId(['name' => 'Sensitive guardian', 'phone' => '01000000001', 'address' => 'Sensitive address']);
        $child = DB::table('children')->insertGetId(['name' => 'Sensitive child', 'gender' => 1, 'guardian_id' => $guardian, 'notes' => 'Sensitive notes', 'photo_path' => str_repeat('b', 32).'.png']);
        $this->assertArrayNotHasKey('photo_path', Child::query()->findOrFail($child)->toArray());
        $options = ['headers' => ['X-Identity-Test-Inspect' => '1']];
        foreach ([
            '/api/v1/children?filter[search]=Sensitive',
            '/api/v1/children/'.$child,
            '/api/v1/selects?selects=guardians,childFilterGuardians',
        ] as $path) {
            $response = $browser->request('GET', $path, options: $options);
            $this->assertSame(200, $response->status, $response->header('X-Test-Exception-Class') ?? '');
            $this->assertSame('0', $response->header('X-Test-Family-Sensitive-Query-Visible'));
            $this->assertSame('1', $response->header('X-Test-Redacted'));
            $this->assertSame('0', $response->header('X-Test-Error-Report-Count'));
            $this->assertStringContainsString('no-store', $response->header('Cache-Control'));
        }
        $bad = $browser->request('PUT', '/api/v1/children/'.$child, [
            'name' => 'Synthetic private submitted name', 'gender' => 1, 'guardian' => ['phone' => '01000000099'],
            'unknownSyntheticPrivateField' => 'Never echo this value',
        ], $options);
        $this->assertSame(422, $bad->status);
        $this->assertArrayHasKey('request', $bad->json()['errors']);
        foreach (['Synthetic private submitted name', '01000000099', 'unknownSyntheticPrivateField', 'Never echo this value'] as $secret) {
            $this->assertStringNotContainsString($secret, $bad->body);
            $payload = DB::table('sessions')->where('id', $browser->sessionId())->value('payload');
            $this->assertStringNotContainsString($secret, (string) base64_decode($payload, true));
        }
        $this->assertSame('0', $bad->header('X-Test-Error-Report-Count'));
        $this->assertSame('1', $bad->header('X-Test-Redacted'));
        $fault = $browser->request('GET', '/api/v1/children/'.$child.'/photo', options: $options);
        $this->assertSame(500, $fault->status);
        $this->assertSame('0', $fault->header('X-Test-Family-Sensitive-Query-Visible'));
        $this->assertSame('1', $fault->header('X-Test-Redacted'));
        $this->assertSame('1', $fault->header('X-Test-Correlated-Report'));
        $this->assertSame('1', $fault->header('X-Test-Error-Report-Count'));
        $this->assertStringNotContainsString(str_repeat('b', 32), $fault->body);
    }

    public function test_nested_scope_restores_prior_dispatcher_and_query_logging_on_failure(): void
    {
        $connection = DB::connection();
        $dispatcher = $connection->getEventDispatcher();
        $logging = $connection->logging();
        $connection->enableQueryLog();
        try {
            $count = count($connection->getQueryLog());
            SensitiveQueryScope::run($connection, function () use ($connection, $count): void {
                $this->assertFalse($connection->logging());
                $this->assertNull($connection->getEventDispatcher());
                try {
                    SensitiveQueryScope::run($connection, static function () use ($connection): void {
                        $connection->table('guardians')->get(['id', 'phone']);
                        throw new RuntimeException('Synthetic nested scope failure.');
                    });
                    $this->fail('Expected nested scope failure.');
                } catch (RuntimeException $failure) {
                    $this->assertSame('Synthetic nested scope failure.', $failure->getMessage());
                }
                $this->assertFalse($connection->logging());
                $this->assertNull($connection->getEventDispatcher());
                $this->assertCount($count, $connection->getQueryLog());
            });
            $this->assertTrue($connection->logging());
            $this->assertSame($dispatcher, $connection->getEventDispatcher());
        } finally {
            if (! $logging) {
                $connection->disableQueryLog();
            }
        }
    }
}
