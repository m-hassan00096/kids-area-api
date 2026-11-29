<?php

namespace Tests\Feature;

use App\Services\Images\ImageFormat;
use App\Services\Images\ImageNormalizer;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Validation\ValidationException;
use Modules\People\Services\Photos\ChildPhotoLifecycle;
use Modules\People\Services\Photos\ChildPhotoStorage;
use RuntimeException;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Tests\Support\AvatarFixtures;

class ChildPhotoInfrastructureTest extends IdentityDatabaseTestCase
{
    private string $root;

    protected function setUp(): void
    {
        parent::setUp();
        $this->root = sys_get_temp_dir().'/kids-photo-'.bin2hex(random_bytes(10));
        $this->assertTrue(mkdir($this->root, 0700));
        config()->set('filesystems.disks.people-child-photos.root', $this->root.'/photos');
        config()->set('filesystems.disks.identity-avatars.root', $this->root.'/avatars');
    }

    protected function tearDown(): void
    {
        if (isset($this->root) && is_dir($this->root) && ! is_link($this->root)) {
            File::deleteDirectory($this->root);
        }
        parent::tearDown();
    }

    public function test_neutral_image_formats_and_metadata_removal_with_private_storage(): void
    {
        $normalizer = new ImageNormalizer;
        $storage = new ChildPhotoStorage;
        foreach (['jpg', 'png', 'webp'] as $extension) {
            $image = $normalizer->normalize(AvatarFixtures::image($extension, 1024, 512), $extension);
            $this->assertTrue(ImageFormat::normalized($image->bytes, $extension));
            $this->assertSame([512, 256], array_slice(getimagesizefromstring($image->bytes), 0, 2));
            $key = $storage->stage($image);
            $this->assertTrue(ImageFormat::validKey($key));
            $this->assertSame(0600, fileperms($this->root.'/photos/'.$key) & 0777);
            $this->assertSame($image->bytes, $storage->read($key)->bytes);
        }
        $bytes = $normalizer->normalize(AvatarFixtures::pngOfSize(ImageFormat::LIMIT), 'png')->bytes;
        $this->assertStringNotContainsString('SYNTHETIC-AVATAR-METADATA', $bytes);
        $this->assertSame(0700, fileperms($this->root.'/photos') & 0777);
        $this->assertFalse(config('filesystems.disks.people-child-photos.serve'));
        $this->assertSame(storage_path('app/public'), config('filesystems.links')[public_path('storage')]);
    }

    public function test_storage_never_overwrites_or_follows_unsafe_paths(): void
    {
        $storage = new ChildPhotoStorage;
        $image = (new ImageNormalizer)->normalize(AvatarFixtures::image('png'), 'png');
        $key = $storage->stage($image);
        $collision = new class($key) extends ChildPhotoStorage
        {
            public function __construct(private string $key) {}

            protected function newKey(string $extension): string
            {
                return $this->key;
            }
        };
        $this->reject(fn () => $collision->stage($image));
        $this->assertSame($image->bytes, $storage->read($key)->bytes);
        $link = str_repeat('a', 32).'.png';
        $this->assertTrue(symlink($this->root.'/photos/'.$key, $this->root.'/photos/'.$link));
        $this->reject(fn () => $storage->read($link));
        $this->reject(fn () => $storage->delete($link));
        $this->reject(fn () => $storage->read('../'.$key));
        $this->assertTrue(mkdir($this->root.'/avatars', 0700));
        $this->assertTrue(symlink($this->root.'/avatars', $this->root.'/alias'));
        foreach ([$this->root.'/avatars', $this->root.'/alias/photos', public_path(), $this->root, $this->root.'/../bad'] as $root) {
            config()->set('filesystems.disks.people-child-photos.root', $root);
            $this->reject(fn () => $storage->stage($image));
        }
        config()->set('filesystems.disks.people-child-photos.root', $this->root.'/photos');
        $this->assertSame($image->bytes, $storage->read($key)->bytes);
    }

    public function test_lifecycle_uses_primary_reference_and_retains_unknown_files(): void
    {
        $storage = new ChildPhotoStorage;
        $image = (new ImageNormalizer)->normalize(AvatarFixtures::image('png'), 'png');
        $life = new ChildPhotoLifecycle($storage);
        $old = $storage->stage($image);
        $candidate = $storage->stage($image);
        $guardian = DB::table('guardians')->insertGetId(['name' => 'Guardian', 'phone' => '01000000001']);
        $child = DB::table('children')->insertGetId(['name' => 'Child', 'gender' => 1, 'guardian_id' => $guardian, 'photo_path' => $old]);
        $life->finish($candidate, $old, 'unknown');
        $this->assertSame($image->bytes, $storage->read($old)->bytes);
        $this->assertSame($image->bytes, $storage->read($candidate)->bytes);
        $life->finish($candidate, $old, 'rolled_back');
        $this->assertFileDoesNotExist($this->root.'/photos/'.$candidate);
        $life->finish(null, $old, 'committed');
        $this->assertFileExists($this->root.'/photos/'.$old);
        $new = $storage->stage($image);
        DB::table('children')->where('id', $child)->update(['photo_path' => $new]);
        $life->finish($new, $old, 'committed');
        $this->assertFileDoesNotExist($this->root.'/photos/'.$old);
        $this->assertSame($image->bytes, $storage->read($new)->bytes);
        // A synthetic consistent backup/restore round trip of the current
        // reference and immutable bytes, with no live infrastructure access.
        $reference = DB::table('children')->where('id', $child)->value('photo_path');
        $backup = $storage->read($reference);
        $rows = DB::table('children')->where('id', $child)->first();
        // Restore into an entirely separate synthetic root using the exact
        // original immutable key, not an arbitrary new application key.
        $restoreRoot = $this->root.'/restore';
        $this->assertTrue(mkdir($restoreRoot, 0700));
        $this->assertSame(strlen($backup->bytes), file_put_contents($restoreRoot.'/'.$reference, $backup->bytes));
        $this->assertTrue(chmod($restoreRoot.'/'.$reference, 0600));
        config()->set('filesystems.disks.people-child-photos.root', $restoreRoot);
        $this->assertSame($backup->bytes, $storage->read($rows->photo_path)->bytes);
        config()->set('filesystems.disks.people-child-photos.root', $this->root.'/photos');
        $this->assertSame($new, DB::table('children')->where('id', $child)->value('photo_path'));
    }

    public function test_photo_validation_error_uses_photo_not_avatar_field(): void
    {
        $path = $this->root.'/invalid.png';
        file_put_contents($path, 'synthetic invalid image');
        try {
            app(ChildPhotoLifecycle::class)->stage(new UploadedFile($path, 'fixture.png', 'image/png', UPLOAD_ERR_OK, true));
            $this->fail('Invalid image must fail.');
        } catch (ValidationException $failure) {
            $this->assertArrayHasKey('photo', $failure->errors());
            $this->assertArrayNotHasKey('avatar', $failure->errors());
        }
        $this->assertDirectoryDoesNotExist($this->root.'/photos');
    }

    private function reject(callable $operation): void
    {
        try {
            $operation();
            $this->fail('Unsafe storage operation must be rejected.');
        } catch (RuntimeException) {
            $this->addToAssertionCount(1);
        }
    }
}
