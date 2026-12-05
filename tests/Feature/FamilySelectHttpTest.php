<?php

namespace Tests\Feature;

use App\Services\Select\SelectRegistry;
use Illuminate\Support\Facades\DB;
use Modules\Identity\Models\Permission;
use Modules\Identity\Models\Role;
use Modules\People\Enums\ChildGender;
use Modules\People\Enums\ChildStatus;
use Modules\People\Enums\GuardianRelationship;
use ReflectionProperty;

class FamilySelectHttpTest extends AuthenticationHttpTestCase
{
    public function test_family_providers_exact_contract_and_all_or_nothing_authorization(): void
    {
        // Inspect the actual booted registry in the test, without a public discovery API.
        $providers = (new ReflectionProperty(SelectRegistry::class, 'providers'))->getValue(app(SelectRegistry::class));
        $this->assertEqualsCanonicalizing([
            'roles', 'userFilterRoles', 'permissions', 'activities', 'activeActivities', 'customers',
            'guardians', 'childFilterGuardians', 'genders', 'guardianRelationships', 'peopleStatuses',
            'jobs', 'attendanceTypes', 'employeeStatuses', 'jobStatuses', 'compensationTypes', 'contractStatuses',
            'groups', 'activeGroups', 'trainers',
        ], array_keys($providers));
        $server = $this->server();
        $manager = $this->user('Family.Select.Manager');
        $browser = $this->browser($server);
        $this->assertSame(200, $browser->login($manager->username)->status);
        $empty = $browser->request('GET', '/api/v1/selects?selects=guardians,childFilterGuardians');
        $this->assertSame(200, $empty->status);
        $this->assertSame([
            ['label' => 'guardians', 'options' => []],
            ['label' => 'childFilterGuardians', 'options' => []],
        ], $empty->json()['data']);
        $this->assertSame('2', $empty->header('X-Test-Select-Reads'));
        $first = DB::table('guardians')->insertGetId(['name' => 'Alpha', 'phone' => '01000000001', 'address' => 'Private address']);
        $second = DB::table('guardians')->insertGetId(['name' => 'Beta', 'phone' => '01000000002', 'is_active' => 0]);
        $third = DB::table('guardians')->insertGetId(['name' => 'Alpha', 'phone' => '01000000003']);
        DB::table('children')->insert(['name' => 'Child', 'gender' => 1, 'guardian_id' => $first, 'is_active' => 0]);
        DB::table('children')->insert(['name' => 'Child 2', 'gender' => 2, 'guardian_id' => $first]);
        DB::table('children')->insert(['name' => 'Child', 'gender' => 2, 'guardian_id' => $second, 'is_active' => 0]);
        $keys = 'guardians,childFilterGuardians,genders,guardianRelationships,peopleStatuses';
        $response = $browser->request('GET', '/api/v1/selects?selects='.$keys);
        $this->assertSame(200, $response->status, $response->header('X-Test-Exception-Class') ?? '');
        $this->assertSame([
            ['label' => 'guardians', 'options' => [
                ['value' => $first, 'label' => 'Alpha - 01000000001'],
                ['value' => $third, 'label' => 'Alpha - 01000000003'],
            ]],
            ['label' => 'childFilterGuardians', 'options' => [
                ['value' => $first, 'label' => 'Alpha - 01000000001'],
                ['value' => $second, 'label' => 'Beta - 01000000002'],
            ]],
            ['label' => 'genders', 'options' => $this->enumOptions(ChildGender::cases())],
            ['label' => 'guardianRelationships', 'options' => $this->enumOptions(GuardianRelationship::cases())],
            ['label' => 'peopleStatuses', 'options' => $this->enumOptions([ChildStatus::ACTIVE, ChildStatus::INACTIVE])],
        ], $response->json()['data']);
        $this->assertSame('2', $response->header('X-Test-Select-Reads'));
        $this->assertStringContainsString('no-store', $response->header('Cache-Control'));
        $this->assertSame('2', $response->header('X-Test-Family-Reads'));
        $this->assertSame('0', $response->header('X-Test-Select-Has-Limit'));
        $this->assertSame('0', $response->header('X-Test-Family-Writes'));
        $this->assertSame(422, $browser->request('GET', '/api/v1/selects?selects='.$keys.',customers')->status);
        $this->assertSame(422, $browser->request('GET', '/api/v1/selects?selects=children')->status);

        // More than an ordinary page of active and linked/inactive Guardians.
        for ($i = 4; $i <= 210; $i++) {
            $id = DB::table('guardians')->insertGetId(['name' => 'Fixture '.str_pad((string) $i, 3, '0', STR_PAD_LEFT),
                'phone' => str_pad((string) $i, 11, '0', STR_PAD_LEFT), 'is_active' => $i % 2]);
            DB::table('children')->insert(['name' => 'Synthetic child', 'gender' => 1, 'guardian_id' => $id, 'is_active' => 0]);
        }
        $full = $browser->request('GET', '/api/v1/selects?selects=childFilterGuardians,guardians');
        $this->assertSame(200, $full->status);
        $this->assertCount(209, $full->json()['data'][0]['options']);
        $this->assertCount(105, $full->json()['data'][1]['options']);
        $this->assertSame('2', $full->header('X-Test-Family-Reads'));
        $this->assertSame('0', $full->header('X-Test-Select-Has-Limit'));

        $role = Role::create(['name' => 'family-select-show-only', 'guard_name' => 'web', 'is_active' => true]);
        $role->givePermissionTo(Permission::findByName('people.children.show', 'web'));
        $actor = $this->user('Family.Select.Show', $role->name);
        $viewer = $this->browser($server);
        $this->assertSame(200, $viewer->login($actor->username)->status);
        $enums = $viewer->request('GET', '/api/v1/selects?selects=genders,guardianRelationships,peopleStatuses');
        $this->assertSame(200, $enums->status);
        $this->assertSame('0', $enums->header('X-Test-Family-Reads'));
        foreach (['guardians', 'childFilterGuardians', 'genders,guardians', 'guardians,genders', 'genders,customers', 'customers,genders'] as $denied) {
            $response = $viewer->request('GET', '/api/v1/selects?selects='.$denied);
            $this->assertSame(403, $response->status);
            $this->assertSame('0', $response->header('X-Test-Family-Reads'));
            $this->assertSame('0', $response->header('X-Test-Select-Reads'));
            $this->assertArrayNotHasKey('data', $response->json());
        }
    }

    private function enumOptions(array $cases): array
    {
        return array_map(static fn ($case): array => ['value' => $case->value, 'label' => $case->label()], $cases);
    }
}
