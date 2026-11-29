<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use Tests\Support\AvatarFixtures;
use Tests\Support\FamilyHttpFixtures;

class ChildPhotoHttpTest extends AuthenticationHttpTestCase
{
    use FamilyHttpFixtures;

    public function test_private_binary_contract_and_missing_corrupt_or_removed_photo(): void
    {
        $manager = $this->user('Family.Photo.Manager');
        $browser = $this->browser($this->server());
        $this->assertSame(200, $browser->login($manager->username)->status);
        $boundary = 'kids-family-real-photo';
        $body = '';
        foreach (['name' => 'Photo child', 'gender' => '1', 'guardian[name]' => 'Parent', 'guardian[phone]' => '01000000001'] as $name => $value) {
            $body .= "--{$boundary}\r\nContent-Disposition: form-data; name=\"{$name}\"\r\n\r\n{$value}\r\n";
        }
        $body .= "--{$boundary}\r\nContent-Disposition: form-data; name=\"photo\"; filename=\"fixture.png\"\r\nContent-Type: image/png\r\n\r\n".AvatarFixtures::image('png')."\r\n--{$boundary}--\r\n";
        $response = $browser->request('POST', '/api/v1/children', options: ['raw' => $body, 'headers' => ['Content-Type' => 'multipart/form-data; boundary='.$boundary]]);
        $this->assertSame(201, $response->status, $response->header('X-Test-Exception-Class') ?? '');
        $child = DB::table('children')->first();
        $path = '/api/v1/children/'.$child->id;
        $file = $this->barrierDir.'/child-photos/'.$child->photo_path;
        $this->assertFileExists($file);
        $photo = $browser->request('GET', $path.'/photo');
        $this->assertSame(200, $photo->status, $photo->header('X-Test-Exception-Class') ?? '');
        $this->assertSame(file_get_contents($file), $photo->body);
        $this->assertSame('image/png', $photo->header('Content-Type'));
        $this->assertSame('inline; filename="photo.png"', $photo->header('Content-Disposition'));
        $this->assertSame((string) strlen($photo->body), $photo->header('Content-Length'));
        $this->assertSame('nosniff', $photo->header('X-Content-Type-Options'));
        $this->assertStringContainsString('no-store', $photo->header('Cache-Control'));
        $this->assertStringContainsString('private', $photo->header('Cache-Control'));
        $this->assertSame('1', $photo->header('X-Test-Family-Reads'));
        $head = $browser->request('HEAD', $path.'/photo');
        $this->assertSame(200, $head->status);
        $this->assertSame('', $head->body);
        $this->assertSame($photo->header('Content-Length'), $head->header('Content-Length'));
        $this->assertSame(404, $browser->request('GET', $path.'999/photo')->status);
        $this->assertSame(422, $browser->request('GET', $path.'/photo?path=private')->status);
        $this->assertTrue(unlink($file));
        $missing = $browser->request('GET', $path.'/photo');
        $this->assertSame(500, $missing->status);
        $this->assertSame('2', $missing->header('X-Test-Family-Reads'));
        $this->assertStringNotContainsString($child->photo_path, $missing->body);
        $this->assertSame(200, $browser->request('PUT', $path, ['name' => 'Photo child', 'gender' => 1, 'removePhoto' => true])->status);
        $this->assertSame(404, $browser->request('GET', $path.'/photo')->status);
    }

    public function test_real_multipart_rejects_invalid_bytes_and_preserves_the_previous_reference(): void
    {
        $actor = $this->user('Family.Photo.Native');
        $browser = $this->browser($this->server());
        $this->assertSame(200, $browser->login($actor->username)->status);
        $g = $this->familyGuardian('01000000001');
        $id = $this->familyChild($g);
        $path = '/api/v1/children/'.$id;
        $fields = ['_method' => 'PUT', 'name' => 'Child', 'gender' => '1'];
        $png = AvatarFixtures::image('png');
        $this->familyCommitted($browser->request('POST', $path, options: $this->familyUpload($fields, $png)));
        $old = DB::table('children')->value('photo_path');
        $snapshot = $this->familySnapshot();
        foreach ([
            ['fixture.png', 'image/png', 'invalid'],
            ['fixture.jpg', 'image/jpeg', $png],
            ['fixture.png', 'image/png', $png.'trailing'],
            ['fixture.png', 'image/png', substr($png, 0, -4)],
            ['fixture.png', 'image/png', AvatarFixtures::pngOfSize(2097153)],
            ['fixture.png', 'image/png', AvatarFixtures::image('png', 2049, 1)],
            ['fixture.png', 'image/png', substr($png, 0, 33).AvatarFixtures::chunk('acTL', pack('NN', 2, 0)).substr($png, 33)],
        ] as [$filename, $mime, $bytes]) {
            $response = $browser->request('POST', $path, options: $this->familyUpload($fields, $bytes, filename: $filename, mime: $mime));
            $this->assertSame(422, $response->status, $response->header('X-Test-Exception-Class') ?? '');
            $this->assertArrayHasKey('photo', $response->json()['errors']);
            $this->assertSame($snapshot, $this->familySnapshot());
            $this->assertSame([$this->barrierDir.'/child-photos/'.$old], glob($this->barrierDir.'/child-photos/*'));
        }
        $this->assertSame(422, $browser->request('POST', $path, options: $this->familyUpload($fields + ['removePhoto' => true], $png))->status);
        $this->assertSame(422, $browser->request('PUT', $path, options: $this->familyUpload(array_diff_key($fields, ['_method' => true]), $png))->status);
        $this->assertSame($snapshot, $this->familySnapshot());
        $this->familyCommitted($browser->request('POST', $path, options: $this->familyUpload($fields, AvatarFixtures::image('jpg', 1024, 512), filename: 'fixture.jpeg', mime: 'image/jpeg')));
        $new = DB::table('children')->value('photo_path');
        $this->assertNotSame($old, $new);
        $this->assertFileDoesNotExist($this->barrierDir.'/child-photos/'.$old);
        $photo = $browser->request('GET', $path.'/photo');
        $this->assertSame('image/jpeg', $photo->header('Content-Type'));
        $this->assertSame([512, 256], array_slice(getimagesizefromstring($photo->body), 0, 2));
        $this->assertSame(404, $browser->request('GET', '/storage/people/children/'.$new)->status);
    }
}
