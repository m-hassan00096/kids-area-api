<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;

class FamilyTransportHttpTest extends AuthenticationHttpTestCase
{
    public function test_guarded_native_json_and_capability_admission(): void
    {
        $actor = $this->user('Family.Transport.Manager');
        $staff = $this->user('Family.Transport.Reception', 'reception');
        $server = $this->server();
        $admin = $this->browser($server);
        $reception = $this->browser($server);
        $guest = $this->browser($server);
        $options = ['headers' => ['X-Identity-Test-Mode' => 'family-input']];
        $this->assertSame(200, $admin->login($actor->username)->status);
        $this->assertSame(200, $reception->login($staff->username)->status);
        $data = ['name' => ' Child ', 'gender' => 1, 'guardian' => ['name' => ' Guardian ', 'phone' => ' 01000000001 ']];
        $path = '/api/v1/children';
        $this->assertSame(401, $guest->request('POST', $path, $data, $options)->status);
        $this->assertSame(419, $admin->request('POST', $path, $data, $options + ['csrf' => 'missing'])->status);
        $this->assertSame(403, $admin->request('POST', $path, $data, ['headers' => $options['headers'] + ['Authorization' => 'Bearer synthetic']])->status);
        $result = $reception->request('POST', $path, $data, $options);
        $this->assertSame(200, $result->status, $result->header('X-Test-Exception-Class') ?? '');
        $this->assertSame([
            'name' => 'Child', 'gender' => 1, 'birthDate' => null, 'relationship' => null, 'notes' => null,
            'guardian' => ['name' => 'Guardian', 'phone' => '01000000001', 'address' => null],
        ], $result->json()['fields']);
        $this->assertSame(400, $admin->request('POST', $path, options: $options + ['raw' => '{"name":'])->status);
        foreach (['[]', 'null', '1', '{"name":"Child","gender":1,"guardian":[]}', '{"name":"Child","gender":1.0,"guardianId":1}', '{"name":"Child","gender":true,"guardianId":1}', '{"name":"Child","gender":1,"guardianId":9223372036854775808}', '{"name":"Child","gender":1,"guardianId":1,"guardian":null}', '{"name":"Child","gender":1,"guardianId":1,"relationship":""}', '{"name":"Child","gender":1,"guardianId":1,"birthDate":""}'] as $raw) {
            $this->assertSame(422, $admin->request('POST', $path, options: $options + ['raw' => $raw])->status, $raw);
        }
        $this->assertSame(422, $admin->request('POST', $path.'?guardianId=1', $data, $options)->status);
        $this->assertSame(403, $reception->request('PUT', $path.'/1/status', ['isActive' => 1], $options)->status);
        $this->assertSame(403, $reception->request('PUT', $path.'/'.PHP_INT_MAX.'0/guardian', ['guardianId' => 1], $options)->status);
        $this->assertSame(404, $admin->request('GET', $path.'/'.PHP_INT_MAX.'0', options: $options)->status);
        $this->assertSame(PHP_INT_MAX, $admin->request('GET', $path.'/'.PHP_INT_MAX, options: $options)->json()['id']);
        $this->assertSame(422, $admin->request('GET', $path.'/1?extra=1', options: $options)->status);
        $this->assertSame(422, $admin->request('DELETE', $path.'/1', ['name' => 'Child'], $options)->status);
        $this->assertSame(200, $admin->request('PUT', '/api/v1/guardians/1', ['name' => 'Guardian', 'phone' => '01000000001'], $options)->status);
        $this->assertSame(200, $admin->request('PUT', '/api/v1/guardians/1/status', ['isActive' => 0], $options)->status);
        $this->assertSame(422, $admin->request('PUT', '/api/v1/guardians/1/status', ['isActive' => false], $options)->status);
        $this->assertSame(0, DB::table('children')->count());
        $this->assertSame(0, DB::table('guardians')->count());
    }

    public function test_native_multipart_only_for_create_and_ordinary_update(): void
    {
        $actor = $this->user('Family.Transport.Multipart');
        $browser = $this->browser($this->server());
        $this->assertSame(200, $browser->login($actor->username)->status);
        $path = '/api/v1/children';
        $common = ['name' => 'Child', 'gender' => '1', 'birthDate' => '', 'relationship' => '', 'notes' => ' '];
        $create = $common + ['guardian[name]' => 'Guardian', 'guardian[phone]' => '01000000001'];
        $result = $browser->request('POST', $path, options: $this->multipart($create, ['photo' => ['fixture.png', 'synthetic-file']]));
        $this->assertSame(200, $result->status, $result->header('X-Test-Exception-Class') ?? '');
        $this->assertSame('01000000001', $result->json()['fields']['guardian']['phone']);
        $this->assertNull($result->json()['fields']['birthDate']);
        $this->assertNull($result->json()['fields']['relationship']);
        $this->assertSame(14, $result->json()['photoBytes']);
        $update = $common + ['_method' => 'PUT', 'removePhoto' => 'false'];
        $result = $browser->request('POST', $path.'/7', options: $this->multipart($update));
        $this->assertSame(200, $result->status);
        $this->assertSame(7, $result->json()['id']);
        $this->assertFalse($result->json()['fields']['removePhoto']);
        foreach ([
            [$path.'/7/status', $update, []],
            [$path.'/7/guardian', $update, []],
            ['/api/v1/guardians/7', $update, []],
            [$path.'/07', $update, []],
            [$path.'/'.PHP_INT_MAX.'0', $update, []],
            [$path.'/7', array_replace($update, ['_method' => 'DELETE']), []],
            [$path.'/7', array_replace($update, ['removePhoto' => 'true']), ['photo' => ['fixture.png', 'synthetic-file']]],
            [$path, array_replace($create, ['gender' => '01']), []],
            [$path, array_replace($create, ['guardian[extra]' => 'x']), []],
            [$path, $create + ['photo' => 'text'], []],
            [$path, $create, ['other' => ['fixture.png', 'synthetic-file']]],
            [$path, $create, ['photo[]' => ['fixture.png', 'synthetic-file']]],
            [$path, $create, ['photo' => ['', '']]],
        ] as [$target, $fields, $files]) {
            $this->assertSame(422, $browser->request('POST', $target, options: $this->multipart($fields, $files))->status, $target);
        }
        $this->assertSame(422, $browser->request('PUT', $path.'/7', options: $this->multipart($common))->status);
        $this->assertSame(422, $browser->request('POST', $path.'/7?_method=PUT', options: $this->multipart($common))->status);
        $this->assertSame(422, $browser->request('POST', $path.'/7', ['_method' => 'PUT'], ['headers' => ['X-Identity-Test-Mode' => 'family-input']])->status);
        $this->assertSame(0, DB::table('guardians')->count());
        $this->assertSame(0, DB::table('children')->count());
    }

    private function multipart(array $fields, array $files = []): array
    {
        $boundary = 'kids-family-transport';
        $body = '';
        foreach ($fields as $key => $value) {
            $body .= "--{$boundary}\r\nContent-Disposition: form-data; name=\"{$key}\"\r\n\r\n{$value}\r\n";
        }
        foreach ($files as $key => [$name, $bytes]) {
            $body .= "--{$boundary}\r\nContent-Disposition: form-data; name=\"{$key}\"; filename=\"{$name}\"\r\nContent-Type: image/png\r\n\r\n{$bytes}\r\n";
        }

        return ['raw' => $body."--{$boundary}--\r\n", 'headers' => [
            'Content-Type' => 'multipart/form-data; boundary='.$boundary, 'X-Identity-Test-Mode' => 'family-input',
        ]];
    }
}
