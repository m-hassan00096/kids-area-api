<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use Tests\Support\AuthenticationBrowser;
use Tests\Support\AuthenticationHttpResponse;
use Tests\Support\AvatarFixtures;

class FamilyActionsTest extends AuthenticationHttpTestCase
{
    public function test_actual_actions_preserve_independent_status_membership_and_shared_contact(): void
    {
        $actor = $this->user('Family.Actions.Manager');
        $browser = $this->browser($this->server());
        $this->assertSame(200, $browser->login($actor->username)->status);
        $base = ['name' => 'Child', 'gender' => 1, 'birthDate' => '2020-02-29', 'relationship' => 1, 'notes' => 'notes'];
        $this->success($this->familyRequest($browser, 'POST', '/children', $base + ['guardian' => ['name' => 'Guardian', 'phone' => '01000000001', 'address' => 'Address']]), 201);
        $child = DB::table('children')->sole();
        $guardian = DB::table('guardians')->sole();
        $path = '/children/'.$child->id;
        $gpath = '/guardians/'.$guardian->id;
        $this->assertSame(1, (int) $child->is_active);
        $this->assertSame(1, (int) $guardian->is_active);
        $this->assertSame('2020-02-29', $child->birth_date);
        $this->success($this->familyRequest($browser, 'POST', '/children', array_replace($base, ['name' => 'Sibling']) + ['guardianId' => (int) $guardian->id]), 201);
        $duplicate = $this->familyRequest($browser, 'POST', '/children', $base + ['guardianId' => (int) $guardian->id]);
        $this->assertSame(409, $duplicate->status);
        $this->assertSame('CHILD_NAME_ALREADY_EXISTS', $duplicate->json()['errors']['code']);
        $this->success($this->familyRequest($browser, 'PUT', $gpath.'/status', ['isActive' => 0]));
        $this->assertSame(2, DB::table('children')->where('is_active', 1)->count());
        $inactive = $this->familyRequest($browser, 'POST', '/children', array_replace($base, ['name' => 'Other']) + ['guardianId' => (int) $guardian->id]);
        $this->assertSame(409, $inactive->status);
        $this->assertSame('GUARDIAN_INACTIVE', $inactive->json()['errors']['code']);
        $this->success($this->familyRequest($browser, 'PUT', $path.'/status', ['isActive' => 0]));
        $before = (array) DB::table('children')->where('id', $child->id)->first();
        $this->success($this->familyRequest($browser, 'PUT', $path.'/status', ['isActive' => 0]));
        $this->assertSame($before, (array) DB::table('children')->where('id', $child->id)->first());
        $this->success($this->familyRequest($browser, 'PUT', $path, ['name' => 'Renamed', 'gender' => 2]));
        $updated = DB::table('children')->where('id', $child->id)->first();
        $this->assertSame('Renamed', $updated->name);
        $this->assertSame((int) $guardian->id, (int) $updated->guardian_id);
        $this->assertSame(0, (int) $updated->is_active);
        $this->assertNull($updated->relationship);
        $this->assertNull($updated->birth_date);
        $this->assertNull($updated->notes);
        $this->assertSame(422, $this->familyRequest($browser, 'PUT', $path, ['name' => 'Child', 'gender' => 1, 'guardianId' => 1])->status);
        $this->assertSame(409, $this->familyRequest($browser, 'PUT', $path.'/guardian', ['guardianId' => (int) $guardian->id])->status);
        $this->success($this->familyRequest($browser, 'PUT', $gpath, ['name' => 'Shared contact', 'phone' => '01000000001']));
        $this->assertSame(2, DB::table('children')->join('guardians', 'guardians.id', '=', 'children.guardian_id')->where('guardians.name', 'Shared contact')->count());
        $this->assertNull(DB::table('guardians')->where('id', $guardian->id)->value('address'));
        $this->success($this->familyRequest($browser, 'PUT', $gpath.'/status', ['isActive' => 1]));
        $this->success($this->familyRequest($browser, 'PUT', $path.'/guardian', ['guardianId' => (int) $guardian->id, 'relationship' => 2]));
        $this->assertSame(2, (int) DB::table('children')->where('id', $child->id)->value('relationship'));
        $this->success($this->familyRequest($browser, 'PUT', $path.'/guardian', ['guardian' => ['name' => 'New Guardian', 'phone' => '01000000002'], 'relationship' => 3]));
        $newGuardian = DB::table('guardians')->where('phone', '01000000002')->first();
        $changed = DB::table('children')->where('id', $child->id)->first();
        $this->assertSame((int) $newGuardian->id, (int) $changed->guardian_id);
        $this->assertSame('Renamed', $changed->name);
        $this->assertSame(0, (int) $changed->is_active);
        $this->assertSame(3, (int) $changed->relationship);
        $this->assertSame(2, DB::table('guardians')->count());
        $this->success($this->familyRequest($browser, 'POST', '/children', ['name' => 'Renamed', 'gender' => 1, 'guardianId' => (int) $guardian->id]), 201);
        $conflict = $this->familyRequest($browser, 'PUT', $path.'/guardian', ['guardianId' => (int) $guardian->id]);
        $this->assertSame(409, $conflict->status);
        $this->assertSame('CHILD_NAME_ALREADY_EXISTS', $conflict->json()['errors']['code']);
        $this->assertSame((array) $changed, (array) DB::table('children')->where('id', $child->id)->first());
        $conflict = $this->familyRequest($browser, 'PUT', '/guardians/'.$newGuardian->id, ['name' => 'Duplicate', 'phone' => '01000000001']);
        $this->assertSame(409, $conflict->status);
        $this->assertSame('GUARDIAN_PHONE_ALREADY_EXISTS', $conflict->json()['errors']['code']);
        $this->success($this->familyRequest($browser, 'DELETE', $path));
        $this->assertSame(2, DB::table('children')->count());
        $this->assertSame(2, DB::table('guardians')->count());
        $this->assertSame(404, $this->familyRequest($browser, 'DELETE', $path)->status);
    }

    public function test_actual_photo_actions_preserve_files_on_rollback_uncertainty_and_cleanup_failure(): void
    {
        $actor = $this->user('Family.Actions.Photo');
        $browser = $this->browser($this->server());
        $this->assertSame(200, $browser->login($actor->username)->status);
        $fields = ['name' => 'Child', 'gender' => '1', 'guardian[name]' => 'Guardian', 'guardian[phone]' => '01000000001'];
        $root = $this->barrierDir.'/child-photos';
        $this->assertSame(422, $this->multipart($browser, '/children', $fields, 'invalid', 'family-action-normal')->status);
        $this->assertSame(500, $this->multipart($browser, '/children', $fields, AvatarFixtures::image('png'), 'family-action-stage-failure')->status);
        foreach (['family-action-photo-write-failure', 'family-action-photo-close-failure', 'family-action-rollback'] as $mode) {
            $this->assertSame(500, $this->multipart($browser, '/children', $fields, AvatarFixtures::image('png'), $mode)->status, $mode);
            $this->assertSame([], glob($root.'/*') ?: []);
            $this->assertSame(0, DB::table('guardians')->count());
            $this->assertSame(0, DB::table('children')->count());
        }
        $this->assertSame(0, DB::table('guardians')->count());
        $this->assertSame(0, DB::table('children')->count());
        $this->assertSame([], glob($root.'/*') ?: []);
        $this->success($this->multipart($browser, '/children', $fields, AvatarFixtures::image('png')), 201);
        $child = DB::table('children')->sole();
        $path = '/children/'.$child->id;
        $old = $child->photo_path;
        $this->assertFileExists($root.'/'.$old);
        $this->assertSame(0600, fileperms($root.'/'.$old) & 0777);
        $this->assertSame(0700, fileperms($root) & 0777);
        $duplicate = $this->multipart($browser, '/children', $fields, AvatarFixtures::image('png'));
        $this->assertSame(409, $duplicate->status);
        $this->assertSame('GUARDIAN_PHONE_ALREADY_EXISTS', $duplicate->json()['errors']['code']);
        $duplicate = $this->multipart($browser, '/children', ['name' => 'Child', 'gender' => '1', 'guardianId' => (string) $child->guardian_id], AvatarFixtures::image('png'));
        $this->assertSame(409, $duplicate->status);
        $this->assertSame('CHILD_NAME_ALREADY_EXISTS', $duplicate->json()['errors']['code']);
        $this->assertSame([$root.'/'.$old], glob($root.'/*'));
        $this->assertSame(1, DB::table('guardians')->count());
        $this->assertSame(1, DB::table('children')->count());
        $this->success($this->familyRequest($browser, 'PUT', $path, ['name' => 'Child', 'gender' => 1, 'photo' => null]));
        $this->assertSame($old, DB::table('children')->value('photo_path'));
        $update = ['name' => 'Child', 'gender' => '2', '_method' => 'PUT'];
        $this->assertSame(500, $this->multipart($browser, $path, $update, AvatarFixtures::image('png', 16), 'family-action-rollback')->status);
        $this->assertSame([$root.'/'.$old], glob($root.'/*'));
        $this->assertSame($old, DB::table('children')->value('photo_path'));
        $this->success($this->multipart($browser, $path, $update, AvatarFixtures::image('png', 16)));
        $replacement = DB::table('children')->value('photo_path');
        $this->assertNotSame($old, $replacement);
        $this->assertFileDoesNotExist($root.'/'.$old);
        $this->assertFileExists($root.'/'.$replacement);
        $ack = $this->multipart($browser, $path, $update, AvatarFixtures::image('png', 32), 'family-action-ack');
        $this->assertSame(503, $ack->status);
        $this->assertSame('unknown', $ack->header('X-Test-Family-Outcome'));
        $current = DB::table('children')->value('photo_path');
        $this->assertNotSame($replacement, $current);
        $this->assertFileExists($root.'/'.$replacement);
        $this->assertFileExists($root.'/'.$current);
        $this->success($this->familyRequest($browser, 'PUT', $path, ['name' => 'Child', 'gender' => 2, 'removePhoto' => true], 'family-action-cleanup-failure'));
        $this->assertNull(DB::table('children')->value('photo_path'));
        $this->assertFileExists($root.'/'.$current);
        $this->success($this->multipart($browser, $path, $update, AvatarFixtures::image('png')));
        $last = DB::table('children')->value('photo_path');
        $this->success($this->familyRequest($browser, 'DELETE', $path));
        $this->assertFileDoesNotExist($root.'/'.$last);
        $this->assertSame(1, DB::table('guardians')->count());
        $this->assertSame(0, DB::table('children')->count());
    }

    public function test_external_source_change_is_detected_without_overwriting_association(): void
    {
        $actor = $this->user('Family.Actions.External');
        $browser = $this->browser($this->server());
        $this->assertSame(200, $browser->login($actor->username)->status);
        $ids = [];
        foreach (['01000000001', '01000000002', '01000000003'] as $phone) {
            $ids[] = DB::table('guardians')->insertGetId(['name' => 'Guardian', 'phone' => $phone]);
        }
        $id = DB::table('children')->insertGetId(['name' => 'Child', 'gender' => 1, 'guardian_id' => $ids[0]]);
        $response = $this->familyRequest($browser, 'PUT', '/children/'.$id.'/guardian', ['guardianId' => $ids[1], 'relationship' => 1], 'family-action-stale-source');
        $this->assertSame(503, $response->status, $response->header('X-Test-Exception-Class') ?? '');
        $this->assertSame('rolled_back', $response->header('X-Test-Family-Outcome'));
        $this->assertSame($ids[2], (int) DB::table('children')->where('id', $id)->value('guardian_id'));
        $this->assertNull(DB::table('children')->where('id', $id)->value('relationship'));
        $this->assertSame(3, DB::table('guardians')->count());
    }

    private function familyRequest(AuthenticationBrowser $browser, string $method, string $path, ?array $fields = null, string $mode = 'family-action-normal'): AuthenticationHttpResponse
    {
        return $browser->request($method, '/api/v1'.$path, $fields, ['headers' => ['X-Identity-Test-Mode' => $mode]]);
    }

    private function multipart(AuthenticationBrowser $browser, string $path, array $fields, string $bytes, string $mode = 'family-action-normal'): AuthenticationHttpResponse
    {
        $boundary = 'kids-family-action-photo';
        $body = '';
        foreach ($fields as $key => $value) {
            $body .= "--{$boundary}\r\nContent-Disposition: form-data; name=\"{$key}\"\r\n\r\n{$value}\r\n";
        }
        $body .= "--{$boundary}\r\nContent-Disposition: form-data; name=\"photo\"; filename=\"fixture.png\"\r\nContent-Type: image/png\r\n\r\n{$bytes}\r\n--{$boundary}--\r\n";

        return $browser->request('POST', '/api/v1'.$path, options: ['raw' => $body, 'headers' => [
            'Content-Type' => 'multipart/form-data; boundary='.$boundary, 'X-Identity-Test-Mode' => $mode,
        ]]);
    }

    private function success(AuthenticationHttpResponse $response, int $status = 200): void
    {
        $this->assertSame($status, $response->status, $response->header('X-Test-Exception-Class') ?? '');
        $this->assertTrue($response->json()['success']);
        $this->assertSame([], $response->json()['data']);
        $this->assertSame('committed', $response->header('X-Test-Family-Outcome'));
    }
}
