<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use Modules\Identity\Models\Permission;
use Modules\Identity\Models\Role;

class FamilyApiHttpTest extends AuthenticationHttpTestCase
{
    public function test_real_registered_mutations_and_independent_authority(): void
    {
        $server = $this->server();
        $manager = $this->user('Family.Api.Manager');
        $browser = $this->browser($server);
        $this->assertSame(200, $browser->login($manager->username)->status);
        $create = $browser->request('POST', '/api/v1/children', ['name' => 'Child', 'gender' => 1, 'guardian' => ['name' => 'Parent', 'phone' => '01000000001']]);
        $this->assertSame(201, $create->status, $create->header('X-Test-Exception-Class') ?? '');
        $this->assertSame([], $create->json()['data']);
        $child = DB::table('children')->first();
        $guardian = DB::table('guardians')->first();
        $path = '/api/v1/children/'.$child->id;
        $parent = '/api/v1/guardians/'.$guardian->id;
        $next = DB::table('guardians')->insertGetId(['name' => 'Second', 'phone' => '01000000002']);
        foreach ([
            [$path, ['name' => 'Updated', 'gender' => 2]],
            [$path.'/status', ['isActive' => 0]],
            [$path.'/guardian', ['guardianId' => $next, 'relationship' => 1]],
            [$parent, ['name' => 'Updated parent', 'phone' => '01000000001']],
            [$parent.'/status', ['isActive' => 0]],
        ] as [$url, $body]) {
            $response = $browser->request('PUT', $url, $body);
            $this->assertSame(200, $response->status, $response->header('X-Test-Exception-Class') ?? '');
            $this->assertSame([], $response->json()['data']);
            $this->assertSame('committed', $response->header('X-Test-Family-Outcome'));
        }
        $this->assertSame('Updated', DB::table('children')->value('name'));
        $this->assertSame($next, DB::table('children')->value('guardian_id'));
        $this->assertSame(0, DB::table('children')->value('is_active'));
        $this->assertSame('Updated parent', DB::table('guardians')->where('id', $guardian->id)->value('name'));
        $this->assertSame(0, DB::table('guardians')->where('id', $guardian->id)->value('is_active'));

        $role = Role::create(['name' => 'family-api-index-only', 'guard_name' => 'web', 'is_active' => true]);
        $role->givePermissionTo(Permission::findByName('people.children.index', 'web'));
        $actor = $this->user('Family.Api.Index', $role->name);
        $viewer = $this->browser($server);
        $this->assertSame(200, $viewer->login($actor->username)->status);
        $this->assertSame(200, $viewer->request('GET', '/api/v1/children')->status);
        foreach ([['GET', $path, null], ['GET', $path.'/photo', null], ['PUT', $path, ['name' => 'Denied', 'gender' => 1]], ['DELETE', $path, null], ['PUT', $parent.'/status', ['isActive' => 1]]] as [$method, $url, $body]) {
            $denied = $viewer->request($method, $url, $body);
            $this->assertSame(403, $denied->status);
            $this->assertSame('0', $denied->header('X-Test-Family-Reads'));
            $this->assertSame('0', $denied->header('X-Test-Family-Writes'));
            $this->assertArrayNotHasKey('data', $denied->json());
        }
        foreach ([['POST', $path.'/photo'], ['PUT', $path.'/photo'], ['DELETE', $parent], ['GET', $parent]] as [$method, $url]) {
            $this->assertSame(405, $browser->request($method, $url)->status);
        }
        $deleted = $browser->request('DELETE', $path);
        $this->assertSame(200, $deleted->status);
        $this->assertSame([], $deleted->json()['data']);
        $this->assertSame(0, DB::table('children')->count());
        $this->assertSame(2, DB::table('guardians')->count());
    }
}
