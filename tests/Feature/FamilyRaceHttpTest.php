<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use Modules\Identity\Models\Role;
use Tests\Support\AuthenticationRaceHarness;
use Tests\Support\AvatarFixtures;
use Tests\Support\FamilyHttpFixtures;

class FamilyRaceHttpTest extends AuthenticationHttpTestCase
{
    use AuthenticationRaceHarness, FamilyHttpFixtures;

    public function test_native_duplicate_child_phone_rename_and_reassociation(): void
    {
        $actor = $this->user('Family.Race.Manager');
        $a = $this->browser($this->server());
        $b = $this->browser($this->server());
        $this->assertSame(200, $a->login($actor->username)->status);
        $this->assertSame(200, $b->login($actor->username)->status);
        $path = '/api/v1/children';
        $g = $this->familyGuardian('01000000001');
        $other = $this->familyGuardian('01000000002');
        $data = ['name' => 'Concurrent child', 'gender' => 1, 'guardianId' => $g];
        [$first, $second] = $this->race(
            $a->prepare('POST', $path, $data, $this->familyMode('family-real-hold-insert', 'first')),
            $b->prepare('POST', $path, $data, $this->familyMode('family-real-observe', 'second')),
            'manager',
        );
        $this->familyCommitted($first, 201);
        $this->familyConflict($second, 'CHILD_NAME_ALREADY_EXISTS', 1062);
        $winner = (int) DB::table('children')->sole()->id;
        $this->assertSame(1, DB::table('children')->count());

        $new = ['name' => 'New child', 'gender' => 2, 'guardian' => ['name' => 'New guardian', 'phone' => '01000000003']];
        [$first, $second] = $this->race(
            $a->prepare('POST', $path, $new, $this->familyMode('family-real-hold-insert', 'first')),
            $b->prepare('POST', $path, $new, $this->familyMode('family-real-observe', 'second')),
            'manager',
        );
        $this->familyCommitted($first, 201);
        $this->familyConflict($second, 'GUARDIAN_PHONE_ALREADY_EXISTS', 1062);
        $this->assertSame(3, DB::table('guardians')->count());
        $this->assertSame(2, DB::table('children')->count());

        $rename = ['name' => 'Renamed child', 'gender' => 1];
        [$first, $second] = $this->race(
            $a->prepare('PUT', $path.'/'.$winner, $rename, $this->familyMode('family-real-hold-update', 'first')),
            $b->prepare('POST', $path, $rename + ['guardianId' => $g], $this->familyMode('family-real-observe', 'second')),
            'manager',
        );
        $this->familyCommitted($first);
        $this->familyConflict($second, 'CHILD_NAME_ALREADY_EXISTS', 1062);
        $source = $this->familyChild($other, 'Renamed child');
        $before = (array) DB::table('children')->where('id', $source)->first();
        [$first, $second] = $this->race(
            $a->prepare('PUT', $path.'/'.$winner, ['name' => 'Transfer collision', 'gender' => 1], $this->familyMode('family-real-hold-update', 'first')),
            $b->prepare('PUT', $path.'/'.$source.'/guardian', ['guardianId' => $g], $this->familyMode('family-real-observe', 'second')),
            'manager',
        );
        $this->familyCommitted($first);
        $this->familyCommitted($second);
        $this->assertSame($g, DB::table('children')->where('id', $source)->value('guardian_id'));
        $this->assertSame($before['name'], DB::table('children')->where('id', $source)->value('name'));

        $another = $this->familyChild($other, 'Renamed child');
        $before = (array) DB::table('children')->where('id', $another)->first();
        [$first, $second] = $this->race(
            $a->prepare('PUT', $path.'/'.$source, ['name' => 'Final collision', 'gender' => 1], $this->familyMode('family-real-hold-update', 'first')),
            $b->prepare('POST', $path, ['name' => 'Final collision', 'gender' => 1, 'guardianId' => $g], $this->familyMode('family-real-observe', 'second')),
            'manager',
        );
        $this->familyCommitted($first);
        $this->familyConflict($second, 'CHILD_NAME_ALREADY_EXISTS', 1062);
        $this->assertSame($before, (array) DB::table('children')->where('id', $another)->first());

        // Real concurrent destination unique conflict, with the original association retained.
        [$first, $second] = $this->race(
            $a->prepare('POST', $path, ['name' => 'Renamed child', 'gender' => 2, 'guardianId' => $g], $this->familyMode('family-real-hold-insert', 'first')),
            $b->prepare('PUT', $path.'/'.$another.'/guardian', ['guardianId' => $g], $this->familyMode('family-real-observe', 'second')),
            'manager',
        );
        $this->familyCommitted($first, 201);
        $this->familyConflict($second, 'CHILD_NAME_ALREADY_EXISTS', 1062);
        $this->assertSame($before, (array) DB::table('children')->where('id', $another)->first());
    }

    public function test_deactivation_registration_and_transfer_both_orders_and_independent_writes(): void
    {
        $actor = $this->user('Family.Race.Status');
        $a = $this->browser($this->server());
        $b = $this->browser($this->server());
        $this->assertSame(200, $a->login($actor->username)->status);
        $this->assertSame(200, $b->login($actor->username)->status);
        $g = $this->familyGuardian('01000000001');
        $other = $this->familyGuardian('01000000002');
        $guardian = '/api/v1/guardians/'.$g.'/status';
        $path = '/api/v1/children';
        [$first, $second] = $this->race(
            $a->prepare('PUT', $guardian, ['isActive' => 0], $this->familyMode('family-real-hold-guardian', 'first')),
            $b->prepare('POST', $path, ['name' => 'Denied child', 'gender' => 1, 'guardianId' => $g], $this->familyMode('family-real-observe', 'second')),
            'manager',
        );
        $this->familyCommitted($first);
        $this->familyConflict($second, 'GUARDIAN_INACTIVE');
        $this->assertSame(0, DB::table('children')->count());
        $this->familyCommitted($a->request('PUT', $guardian, ['isActive' => 1]));
        [$first, $second] = $this->race(
            $a->prepare('POST', $path, ['name' => 'Accepted child', 'gender' => 1, 'guardianId' => $g], $this->familyMode('family-real-hold-insert', 'first')),
            $b->prepare('PUT', $guardian, ['isActive' => 0], $this->familyMode('family-real-observe', 'second')),
            'manager',
        );
        $this->familyCommitted($first, 201);
        $this->familyCommitted($second);
        $child = (int) DB::table('children')->sole()->id;
        $this->assertSame(1, DB::table('children')->where('id', $child)->value('is_active'));
        $this->assertSame(0, DB::table('guardians')->where('id', $g)->value('is_active'));
        $target = $path.'/'.$child;
        $otherStatus = '/api/v1/guardians/'.$other.'/status';
        [$first, $second] = $this->race(
            $a->prepare('PUT', $otherStatus, ['isActive' => 0], $this->familyMode('family-real-hold-guardian', 'first')),
            $b->prepare('PUT', $target.'/guardian', ['guardianId' => $other], $this->familyMode('family-real-observe', 'second')),
            'manager',
        );
        $this->familyCommitted($first);
        $this->familyConflict($second, 'GUARDIAN_INACTIVE');
        $this->assertSame($g, DB::table('children')->where('id', $child)->value('guardian_id'));
        $this->familyCommitted($a->request('PUT', $otherStatus, ['isActive' => 1]));
        [$first, $second] = $this->race(
            $a->prepare('PUT', $target.'/guardian', ['guardianId' => $other, 'relationship' => 2], $this->familyMode('family-real-hold-update', 'first')),
            $b->prepare('PUT', $otherStatus, ['isActive' => 0], $this->familyMode('family-real-observe', 'second')),
            'manager',
        );
        $this->familyCommitted($first);
        $this->familyCommitted($second);
        $this->assertSame($other, DB::table('children')->where('id', $child)->value('guardian_id'));
        $this->familyCommitted($a->request('PUT', $guardian, ['isActive' => 1]));
        [$first, $second] = $this->race(
            $a->prepare('PUT', $target.'/status', ['isActive' => 0], $this->familyMode('family-real-hold-update', 'first')),
            $b->prepare('PUT', $target.'/guardian', ['guardianId' => $g, 'relationship' => 3], $this->familyMode('family-real-observe', 'second')),
            'manager',
        );
        $this->familyCommitted($first);
        $this->familyCommitted($second);
        [$first, $second] = $this->race(
            $a->prepare('PUT', $target, ['name' => 'First edit', 'gender' => 2, 'notes' => 'First notes'], $this->familyMode('family-real-hold-update', 'first')),
            $b->prepare('PUT', $target, ['name' => 'Second edit', 'gender' => 1], $this->familyMode('family-real-observe', 'second')),
            'manager',
        );
        $this->familyCommitted($first);
        $this->familyCommitted($second);
        $row = DB::table('children')->where('id', $child)->first();
        $this->assertSame('Second edit', $row->name);
        $this->assertSame($g, $row->guardian_id);
        $this->assertSame(0, $row->is_active);
        $this->assertNull($row->notes);
        [$first, $second] = $this->race(
            $a->prepare('DELETE', $target, options: $this->familyMode('family-real-hold-delete', 'first')),
            $b->prepare('PUT', $target, ['name' => 'Missing', 'gender' => 1], $this->familyMode('family-real-observe', 'second')),
            'manager',
        );
        $this->familyCommitted($first);
        $this->assertSame(404, $second->status);
        $this->assertSame('rolled_back', $second->header('X-Test-Family-Outcome'));
        $this->assertSame(0, DB::table('children')->count());
        $this->assertSame(2, DB::table('guardians')->count());
    }

    public function test_revoke_and_disable_against_admitted_waiting_mutation(): void
    {
        $manager = $this->user('Family.Race.Authority');
        $role = Role::create(['name' => 'family-race-writer', 'guard_name' => 'web', 'is_active' => true]);
        $role->givePermissionTo('people.children.update');
        $staff = $this->user('Family.Race.Writer', $role->name);
        $target = $this->familyChild($this->familyGuardian('01000000001'));
        $before = $this->familySnapshot();
        $admin = $this->browser($this->server());
        $writer = $this->browser($this->server());
        $this->assertSame(200, $admin->login($manager->username)->status);
        $this->assertSame(200, $writer->login($staff->username)->status);
        $rolePath = '/api/v1/roles/'.$role->id;
        $path = '/api/v1/children/'.$target;
        foreach ([true, false] as $active) {
            [$first, $second] = $this->race(
                $admin->prepare('PUT', $rolePath, ['name' => $active ? 'family-race-revoked' : 'family-race-disabled', 'isActive' => $active, 'permissions' => $active ? [] : ['people.children.update']], $this->familyMode('hold-role-write', 'first')),
                $writer->prepare('PUT', $path, ['name' => 'Must not commit', 'gender' => 1], $this->familyMode('family-real-observe', 'second')),
                'manager',
            );
            $this->assertSame(200, $first->status);
            $this->assertSame($active ? 403 : 401, $second->status);
            $this->assertSame('rolled_back', $second->header('X-Test-Family-Outcome'));
            $this->assertSame('0', $second->header('X-Test-Family-Reads'));
            $this->assertSame('0', $second->header('X-Test-Family-Writes'));
            $this->assertSame($before, $this->familySnapshot());
            if ($active) {
                $this->assertSame(200, $admin->request('PUT', $rolePath, ['name' => $role->name, 'isActive' => true, 'permissions' => ['people.children.update']])->status);
                [$first, $second] = $this->race(
                    $writer->prepare('PUT', $path, ['name' => 'Authorized before revoke', 'gender' => 1], $this->familyMode('family-real-hold-update', 'first')),
                    $admin->prepare('PUT', $rolePath, ['name' => 'family-race-revoked-after-write', 'isActive' => true, 'permissions' => []], $this->familyMode('family-real-normal', 'second')),
                    'manager',
                );
                $this->familyCommitted($first);
                $this->assertSame(200, $second->status);
                $this->assertSame('Authorized before revoke', DB::table('children')->where('id', $target)->value('name'));
                $this->assertSame(403, $writer->request('PUT', $path, ['name' => 'Denied after revoke', 'gender' => 1])->status);
                $this->assertSame(200, $admin->request('PUT', $rolePath, ['name' => $role->name, 'isActive' => true, 'permissions' => ['people.children.update']])->status);
                $before = $this->familySnapshot();
            }
        }
    }

    public function test_snapshot_count_page_and_guardian_details_remain_consistent(): void
    {
        $actor = $this->user('Family.Race.Read');
        $a = $this->browser($this->server());
        $b = $this->browser($this->server());
        $this->assertSame(200, $a->login($actor->username)->status);
        $this->assertSame(200, $b->login($actor->username)->status);
        $g = $this->familyGuardian('01000000001', name: 'Original guardian');
        $id = $this->familyChild($g, 'Original child');
        $path = '/api/v1/children';
        [$first, $second] = $this->race(
            $a->prepare('GET', $path, options: $this->familyMode('family-real-hold-page', 'first')),
            $b->prepare('POST', $path, ['name' => 'New child', 'gender' => 1, 'guardianId' => $g], $this->familyMode('family-real-normal', 'second')),
            null,
        );
        $this->assertSame(200, $first->status);
        $this->familyCommitted($second, 201);
        $this->assertSame(1, $first->json()['data']['pagination']['total']);
        $this->assertSame([$id], array_column($first->json()['data']['items'], 'id'));
        $this->assertSame(2, $a->request('GET', $path)->json()['data']['pagination']['total']);
        [$first, $second] = $this->race(
            $a->prepare('GET', $path.'/'.$id, options: $this->familyMode('family-real-hold-detail-guardian', 'first')),
            $b->prepare('PUT', '/api/v1/guardians/'.$g, ['name' => 'Changed guardian', 'phone' => '01000000001'], $this->familyMode('family-real-normal', 'second')),
            null,
        );
        $this->assertSame(200, $first->status);
        $this->familyCommitted($second);
        $this->assertSame('Original guardian', $first->json()['data']['guardian']['name']);
        $this->assertSame('Changed guardian', $a->request('GET', $path.'/'.$id)->json()['data']['guardian']['name']);
    }

    public function test_photo_read_reloads_once_after_replacement_removal_or_delete(): void
    {
        $actor = $this->user('Family.Race.Photo');
        $a = $this->browser($this->server());
        $b = $this->browser($this->server());
        $this->assertSame(200, $a->login($actor->username)->status);
        $this->assertSame(200, $b->login($actor->username)->status);
        $g = $this->familyGuardian('01000000001');
        $id = $this->familyChild($g);
        $path = '/api/v1/children/'.$id;
        $fields = ['_method' => 'PUT', 'name' => 'Child', 'gender' => '1'];
        $this->familyCommitted($a->request('POST', $path, options: $this->familyUpload($fields, AvatarFixtures::image('png', 8, 8))));
        $old = DB::table('children')->where('id', $id)->value('photo_path');
        [$first, $second] = $this->race(
            $a->prepare('GET', $path.'/photo', options: $this->familyMode('family-real-hold-photo-read', 'first')),
            $b->prepare('POST', $path, options: $this->familyUpload($fields, AvatarFixtures::image('png', 16, 16), 'family-real-normal', 'second')),
            null,
        );
        $this->familyCommitted($second);
        $this->assertSame(200, $first->status);
        $this->assertSame('2', $first->header('X-Test-Family-Reads'));
        $current = DB::table('children')->where('id', $id)->value('photo_path');
        $this->assertNotSame($old, $current);
        $this->assertFileDoesNotExist($this->barrierDir.'/child-photos/'.$old);
        $this->assertSame(file_get_contents($this->barrierDir.'/child-photos/'.$current), $first->body);
        foreach (['remove', 'delete'] as $operation) {
            if ($operation === 'delete') {
                $this->familyCommitted($a->request('POST', $path, options: $this->familyUpload($fields, AvatarFixtures::image('png'))));
                $current = DB::table('children')->where('id', $id)->value('photo_path');
            }
            [$first, $second] = $this->race(
                $a->prepare('GET', $path.'/photo', options: $this->familyMode('family-real-hold-photo-read', 'first')),
                $b->prepare($operation === 'remove' ? 'PUT' : 'DELETE', $path, $operation === 'remove' ? ['name' => 'Child', 'gender' => 1, 'removePhoto' => true] : null, $this->familyMode('family-real-normal', 'second')),
                null,
            );
            $this->familyCommitted($second);
            $this->assertSame(404, $first->status);
            $this->assertSame('2', $first->header('X-Test-Family-Reads'));
            $this->assertFileDoesNotExist($this->barrierDir.'/child-photos/'.$current);
        }
        $this->assertSame(0, DB::table('children')->count());
        $this->assertSame(1, DB::table('guardians')->count());
    }

    public function test_reverse_conflicts_shared_guardian_same_target_and_edit_then_delete(): void
    {
        $actor = $this->user('Family.Race.Reverse');
        $a = $this->browser($this->server());
        $b = $this->browser($this->server());
        $this->assertSame(200, $a->login($actor->username)->status);
        $this->assertSame(200, $b->login($actor->username)->status);
        $firstGuardian = $this->familyGuardian('01000000001');
        $secondGuardian = $this->familyGuardian('01000000002');
        $child = $this->familyChild($firstGuardian, 'Original child');
        $path = '/api/v1/children';
        $target = $path.'/'.$child;
        $before = (array) DB::table('children')->where('id', $child)->first();
        [$first, $second] = $this->race(
            $a->prepare('POST', $path, ['name' => 'Create wins', 'gender' => 1, 'guardianId' => $firstGuardian], $this->familyMode('family-real-hold-insert', 'first')),
            $b->prepare('PUT', $target, ['name' => 'Create wins', 'gender' => 2], $this->familyMode('family-real-observe', 'second')),
            'manager',
        );
        $this->familyCommitted($first, 201);
        $this->familyConflict($second, 'CHILD_NAME_ALREADY_EXISTS', 1062);
        $this->assertSame($before, (array) DB::table('children')->where('id', $child)->first());
        $source = $this->familyChild($secondGuardian, 'Transfer wins');
        [$first, $second] = $this->race(
            $a->prepare('PUT', $path.'/'.$source.'/guardian', ['guardianId' => $firstGuardian], $this->familyMode('family-real-hold-update', 'first')),
            $b->prepare('PUT', $target, ['name' => 'Transfer wins', 'gender' => 2], $this->familyMode('family-real-observe', 'second')),
            'manager',
        );
        $this->familyCommitted($first);
        $this->familyConflict($second, 'CHILD_NAME_ALREADY_EXISTS', 1062);
        $this->assertSame($before, (array) DB::table('children')->where('id', $child)->first());
        $source = $this->familyChild($secondGuardian, 'Rename wins');
        [$first, $second] = $this->race(
            $a->prepare('PUT', $target, ['name' => 'Rename wins', 'gender' => 2], $this->familyMode('family-real-hold-update', 'first')),
            $b->prepare('PUT', $path.'/'.$source.'/guardian', ['guardianId' => $firstGuardian], $this->familyMode('family-real-observe', 'second')),
            'manager',
        );
        $this->familyCommitted($first);
        $this->familyConflict($second, 'CHILD_NAME_ALREADY_EXISTS', 1062);
        $this->assertSame($secondGuardian, DB::table('children')->where('id', $source)->value('guardian_id'));

        $guardianPath = '/api/v1/guardians/'.$firstGuardian;
        foreach ([true, false] as $guardianFirst) {
            $guardianFields = ['name' => $guardianFirst ? 'Shared contact first' : 'Shared contact second', 'phone' => '01000000001'];
            $childFields = ['name' => $guardianFirst ? 'Edited first round' : 'Edited second round', 'gender' => 2];
            [$first, $second] = $this->race(
                $a->prepare('PUT', $guardianFirst ? $guardianPath : $target, $guardianFirst ? $guardianFields : $childFields, $this->familyMode($guardianFirst ? 'family-real-hold-guardian' : 'family-real-hold-update', 'first')),
                $b->prepare('PUT', $guardianFirst ? $target : $guardianPath, $guardianFirst ? $childFields : $guardianFields, $this->familyMode('family-real-observe', 'second')),
                'manager',
            );
            $this->familyCommitted($first);
            $this->familyCommitted($second);
            $this->assertSame($childFields['name'], DB::table('children')->where('id', $child)->value('name'));
            $items = $a->request('GET', $path.'?filter[guardianId]='.$firstGuardian)->json()['data']['items'];
            $this->assertCount(3, $items);
            foreach ($items as $item) {
                $this->assertSame($guardianFields['name'], $item['guardian']['name']);
            }
        }
        [$first, $second] = $this->race(
            $a->prepare('PUT', $target.'/guardian', ['guardianId' => $firstGuardian, 'relationship' => 2], $this->familyMode('family-real-hold-update', 'first')),
            $b->prepare('PUT', $target.'/status', ['isActive' => 0], $this->familyMode('family-real-observe', 'second')),
            'manager',
        );
        $this->familyCommitted($first);
        $this->familyCommitted($second);
        $row = DB::table('children')->where('id', $child)->first();
        $this->assertSame($firstGuardian, $row->guardian_id);
        $this->assertSame(2, $row->relationship);
        $this->assertSame(0, $row->is_active);
        [$first, $second] = $this->race(
            $a->prepare('PUT', $target, ['name' => 'Edit before deletion', 'gender' => 1], $this->familyMode('family-real-hold-update', 'first')),
            $b->prepare('DELETE', $target, options: $this->familyMode('family-real-observe', 'second')),
            'manager',
        );
        $this->familyCommitted($first);
        $this->familyCommitted($second);
        $this->assertFalse(DB::table('children')->where('id', $child)->exists());
        $this->assertSame(2, DB::table('guardians')->count());
    }

    public function test_parallel_replacements_and_removals_keep_only_the_authoritative_file(): void
    {
        $actor = $this->user('Family.Race.PhotoWrites');
        $a = $this->browser($this->server());
        $b = $this->browser($this->server());
        $this->assertSame(200, $a->login($actor->username)->status);
        $this->assertSame(200, $b->login($actor->username)->status);
        $id = $this->familyChild($this->familyGuardian('01000000001'));
        $path = '/api/v1/children/'.$id;
        $root = $this->barrierDir.'/child-photos/';
        $fields = ['_method' => 'PUT', 'name' => 'Child', 'gender' => '1'];
        $this->familyCommitted($a->request('POST', $path, options: $this->familyUpload($fields, AvatarFixtures::image('png'))));
        [$first, $second] = $this->race(
            $a->prepare('POST', $path, options: $this->familyUpload($fields, AvatarFixtures::image('png', 16), 'family-real-hold-update', 'first')),
            $b->prepare('POST', $path, options: $this->familyUpload($fields, AvatarFixtures::image('png', 32), 'family-real-observe', 'second')),
            'manager',
        );
        $this->familyCommitted($first);
        $this->familyCommitted($second);
        $key = DB::table('children')->value('photo_path');
        $this->assertSame([$root.$key], glob($root.'*'));
        [$first, $second] = $this->race(
            $a->prepare('POST', $path, options: $this->familyUpload($fields, AvatarFixtures::image('png', 48), 'family-real-hold-update', 'first')),
            $b->prepare('PUT', $path, ['name' => 'Child', 'gender' => 1, 'removePhoto' => true], $this->familyMode('family-real-observe', 'second')),
            'manager',
        );
        $this->familyCommitted($first);
        $this->familyCommitted($second);
        $this->assertNull(DB::table('children')->value('photo_path'));
        $this->assertSame([], glob($root.'*') ?: []);
        $this->familyCommitted($a->request('POST', $path, options: $this->familyUpload($fields, AvatarFixtures::image('png'))));
        [$first, $second] = $this->race(
            $a->prepare('PUT', $path, ['name' => 'Child', 'gender' => 1, 'removePhoto' => true], $this->familyMode('family-real-hold-update', 'first')),
            $b->prepare('POST', $path, options: $this->familyUpload($fields, AvatarFixtures::image('png', 64), 'family-real-observe', 'second')),
            'manager',
        );
        $this->familyCommitted($first);
        $this->familyCommitted($second);
        $key = DB::table('children')->value('photo_path');
        $this->assertSame([$root.$key], glob($root.'*'));
        $this->assertSame(file_get_contents($root.$key), $a->request('GET', $path.'/photo')->body);
    }
}
