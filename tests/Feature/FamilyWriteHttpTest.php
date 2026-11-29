<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use Tests\Support\FamilyHttpFixtures;

class FamilyWriteHttpTest extends AuthenticationHttpTestCase
{
    use FamilyHttpFixtures;

    public function test_actual_json_validation_and_conflicts_preserve_rows_and_customer_independence(): void
    {
        $actor = $this->user('Family.Write.Manager');
        $browser = $this->browser($this->server());
        $this->assertSame(200, $browser->login($actor->username)->status);
        $path = '/api/v1/children';
        $g = $this->familyGuardian('01000000001');
        $other = $this->familyGuardian('01000000002');
        $id = $this->familyChild($g, 'Retained child', 0);
        DB::table('customers')->insert(['name' => 'Unrelated customer', 'mobile' => '01000000003']);
        $before = $this->familySnapshot();
        $base = ['name' => 'New child', 'gender' => 1, 'guardianId' => $g];
        foreach ([
            ['name' => null], ['name' => '  '], ['name' => 15], ['name' => str_repeat('ع', 256)],
            ['gender' => '1'], ['gender' => true], ['gender' => 3], ['guardianId' => '1'], ['guardianId' => 0],
            ['guardian' => ['name' => 'Unexpected', 'phone' => '01000000003']], ['relationship' => 12], ['relationship' => '1'],
            ['birthDate' => '2025-02-29'], ['birthDate' => '0999-01-01'], ['birthDate' => '9999-01-01'], ['birthDate' => ''],
            ['notes' => str_repeat('ع', 2001)], ['photo' => 'base64'], ['removePhoto' => true], ['photoPath' => 'private'], ['isActive' => 0],
        ] as $patch) {
            $response = $browser->request('POST', $path, array_replace($base, $patch));
            $this->assertSame(422, $response->status);
            $this->assertSame('0', $response->header('X-Test-Family-Writes'));
            $this->assertSame($before, $this->familySnapshot());
        }
        foreach ([1000000000, '0100000000', '٠١٠٠٠٠٠٠٠٠٣', '01000 00003', '+20100000003', '0100000000x'] as $phone) {
            $response = $browser->request('POST', $path, ['name' => 'New child', 'gender' => 1, 'guardian' => ['name' => 'Guardian', 'phone' => $phone]]);
            $this->assertSame(422, $response->status);
            $this->assertArrayHasKey('guardian.phone', $response->json()['errors']);
            $this->assertSame($before, $this->familySnapshot());
        }
        $this->familyConflict($browser->request('POST', $path, ['name' => 'Retained child', 'gender' => 2, 'guardianId' => $g]), 'CHILD_NAME_ALREADY_EXISTS');
        $this->assertSame($before, $this->familySnapshot());
        $this->familyCommitted($browser->request('POST', $path, ['name' => 'Retained child', 'gender' => 2, 'guardianId' => $other]), 201);
        $this->familyCommitted($browser->request('POST', $path, ['name' => 'Independent child', 'gender' => 1, 'guardian' => ['name' => 'Independent guardian', 'phone' => '01000000003']]), 201);
        $this->assertSame(3, DB::table('guardians')->count());
        $this->assertSame(3, DB::table('children')->count());
        $this->assertSame(1, DB::table('customers')->count());
        $this->assertSame('01000000003', DB::table('customers')->value('mobile'));
        $childPath = $path.'/'.$id;
        $this->familyCommitted($browser->request('PUT', '/api/v1/guardians/'.$g.'/status', ['isActive' => 0]));
        $this->familyCommitted($browser->request('PUT', $childPath, ['name' => 'Retained child updated', 'gender' => 2, 'relationship' => 1]));
        $this->familyConflict($browser->request('PUT', $childPath.'/guardian', ['guardianId' => $g]), 'GUARDIAN_INACTIVE');
        $before = $this->familySnapshot();
        $this->assertSame(404, $browser->request('PUT', $childPath.'/guardian', ['guardianId' => PHP_INT_MAX])->status);
        $this->assertSame($before, $this->familySnapshot());
        $this->familyCommitted($browser->request('PUT', $childPath.'/guardian', ['guardianId' => $other]));
        $row = DB::table('children')->where('id', $id)->first();
        $this->assertSame(0, $row->is_active);
        $this->assertSame($other, $row->guardian_id);
        $this->assertNull($row->relationship);
        $this->familyCommitted($browser->request('DELETE', $childPath));
        $this->assertSame(3, DB::table('guardians')->count());
        $this->assertSame(2, DB::table('children')->count());
    }
}
