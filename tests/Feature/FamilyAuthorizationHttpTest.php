<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Modules\Identity\Models\Permission;
use Modules\Identity\Models\Role;
use Modules\People\Support\FamilyPermissions;

class FamilyAuthorizationHttpTest extends AuthenticationHttpTestCase
{
    public function test_all_nine_capabilities_are_independent_on_real_routes(): void
    {
        $server = $this->server();
        $missing = '/api/v1/children/'.PHP_INT_MAX;
        $guardian = '/api/v1/guardians/'.PHP_INT_MAX;
        $routes = [
            ['people.children.index', 'GET', '/api/v1/children', null, 200],
            ['people.children.show', 'GET', $missing, null, 404],
            ['people.children.show', 'GET', $missing.'/photo', null, 404],
            ['people.children.store', 'POST', '/api/v1/children', ['name' => 'Child', 'gender' => 1, 'guardianId' => PHP_INT_MAX], 404],
            ['people.children.update', 'PUT', $missing, ['name' => 'Child', 'gender' => 1], 404],
            ['people.children.delete', 'DELETE', $missing, null, 404],
            ['people.children.change_status', 'PUT', $missing.'/status', ['isActive' => 1], 404],
            ['people.children.change_guardian', 'PUT', $missing.'/guardian', ['guardianId' => PHP_INT_MAX], 404],
            ['people.guardians.update', 'PUT', $guardian, ['name' => 'Guardian', 'phone' => '01000000001'], 404],
            ['people.guardians.change_status', 'PUT', $guardian.'/status', ['isActive' => 0], 404],
        ];
        foreach ([...FamilyPermissions::keys(), 'none', 'reception'] as $index => $capability) {
            $role = $capability === 'reception'
                ? Role::findByName('reception', 'web')
                : Role::create(['name' => 'family-capability-'.$index, 'guard_name' => 'web', 'is_active' => true]);
            if ($capability !== 'none' && $capability !== 'reception') {
                $role->givePermissionTo(Permission::findByName($capability, 'web'));
            }
            $actor = $this->user('Family.Capability.'.$index, $role->name);
            $browser = $this->browser($server);
            $this->assertSame(200, $browser->login($actor->username)->status);
            $permissions = $capability === 'reception' ? FamilyPermissions::RECEPTION : [$capability];
            foreach ($routes as [$required, $method, $path, $payload, $allowedStatus]) {
                $allowed = in_array($required, $permissions, true);
                $response = $browser->request($method, $path, $payload);
                $this->assertSame($allowed ? $allowedStatus : 403, $response->status, $capability.' '.$method.' '.$path);
                $this->assertTrue(Str::isUuid($response->header('X-Request-ID')));
                if (! $allowed) {
                    $this->assertSame('0', $response->header('X-Test-Family-Reads'));
                    $this->assertSame('0', $response->header('X-Test-Family-Writes'));
                    $this->assertArrayNotHasKey('data', $response->json());
                }
            }
            $matrix = [
                'guardians' => ['people.children.store', 'people.children.change_guardian'],
                'childFilterGuardians' => ['people.children.index'],
                'genders' => ['people.children.index', 'people.children.store', 'people.children.update', 'people.children.show'],
                'guardianRelationships' => ['people.children.store', 'people.children.update', 'people.children.change_guardian', 'people.children.show'],
                'peopleStatuses' => ['people.children.index', 'people.children.change_status', 'people.guardians.change_status', 'people.children.show'],
            ];
            foreach ($matrix as $key => $required) {
                $response = $browser->request('GET', '/api/v1/selects?selects='.$key);
                $allowed = array_intersect($required, $permissions) !== [];
                $this->assertSame($allowed ? 200 : 403, $response->status, $capability.' '.$key);
                $this->assertSame($allowed && in_array($key, ['guardians', 'childFilterGuardians'], true) ? '1' : '0', $response->header('X-Test-Family-Reads'));
            }
        }
        $this->assertSame(0, DB::table('children')->count());
        $this->assertSame(0, DB::table('guardians')->count());
    }

    public function test_live_denial_and_csrf_precede_family_lookup(): void
    {
        $server = $this->server();
        $guardian = DB::table('guardians')->insertGetId(['name' => 'Protected parent', 'phone' => '01000000001']);
        $id = DB::table('children')->insertGetId(['name' => 'Protected child', 'guardian_id' => $guardian, 'gender' => 1]);
        $path = '/api/v1/children/'.$id;
        $permission = Permission::findByName('people.children.show', 'web');
        foreach (['revoked', 'disabled-staff', 'disabled-role', 'session-missing'] as $scenario) {
            $role = Role::create(['name' => 'family-live-'.$scenario, 'guard_name' => 'web', 'is_active' => true]);
            $role->givePermissionTo($permission);
            $actor = $this->user('Family.Live.'.$scenario, $role->name);
            $browser = $this->browser($server);
            $this->assertSame(200, $browser->login($actor->username)->status);
            $this->assertSame(200, $browser->request('GET', $path)->status);
            match ($scenario) {
                'revoked' => $role->revokePermissionTo($permission),
                'disabled-staff' => $actor->update(['is_active' => false]),
                'disabled-role' => $role->update(['is_active' => false]),
                'session-missing' => DB::table('sessions')->where('id', $browser->sessionId())->delete(),
            };
            $denied = $browser->request('GET', $path.'/photo');
            $this->assertSame($scenario === 'session-missing' ? 401 : 403, $denied->status);
            $this->assertSame('0', $denied->header('X-Test-Family-Reads'));
            $this->assertSame('0', $denied->header('X-Test-Family-Writes'));
        }
        $admin = $this->browser($server);
        $actor = $this->user('Family.Live.Manager');
        $this->assertSame(200, $admin->login($actor->username)->status);
        foreach (['missing', 'bad'] as $csrf) {
            $denied = $admin->request('PUT', $path, ['name' => 'Unauthorized edit', 'gender' => 1], ['csrf' => $csrf]);
            $this->assertSame(419, $denied->status);
            $this->assertSame('0', $denied->header('X-Test-Family-Reads'));
            $this->assertSame('0', $denied->header('X-Test-Family-Writes'));
        }
        $guest = $this->browser($server);
        $this->assertSame(401, $guest->request('GET', $path)->status);
        foreach ([['Origin' => 'https://untrusted.example'], ['Authorization' => 'Bearer synthetic-not-a-token']] as $headers) {
            $denied = $admin->request('GET', $path, options: ['headers' => $headers]);
            $this->assertSame(403, $denied->status);
            $this->assertSame('0', $denied->header('X-Test-Family-Reads'));
        }
        $expiring = $this->browser($server);
        $expiring->timeMs = $admin->timeMs;
        $this->assertSame(200, $expiring->login($actor->username)->status);
        $expiring->timeMs += 43200000;
        $denied = $expiring->request('GET', $path);
        $this->assertSame(401, $denied->status);
        $this->assertSame('0', $denied->header('X-Test-Family-Reads'));
        $this->assertSame('Protected child', DB::table('children')->value('name'));
    }
}
