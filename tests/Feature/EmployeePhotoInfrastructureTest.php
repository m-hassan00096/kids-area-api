<?php

namespace Tests\Feature;

use App\Services\Images\ImageFormat;
use App\Services\Images\ImageNormalizer;
use App\Services\Images\NormalizedImage;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Validation\ValidationException;
use Modules\Employees\Services\Photos\EmployeePhotoLifecycle;
use Modules\Employees\Services\Photos\EmployeePhotoStorage;
use Modules\Identity\Models\User;
use Modules\Identity\Services\Avatar\AvatarStorage;
use Modules\Identity\Services\Avatar\NormalizedAvatar;
use Modules\People\Services\Photos\ChildPhotoStorage;
use RuntimeException;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\Process\Process;
use Tests\Support\AvatarFixtures;
use Tests\Support\EmployeePhotoFixture;

class EmployeePhotoInfrastructureTest extends IdentityDatabaseTestCase
{
    private string $root;

    protected function setUp(): void
    {
        parent::setUp();
        $this->root = sys_get_temp_dir().'/kids-employee-photo-'.bin2hex(random_bytes(10));
        EmployeePhotoFixture::configure($this->root);
        config()->set('filesystems.disks.identity-avatars.root', $this->root.'/app/private/identity-avatars');
        config()->set('filesystems.disks.people-child-photos.root', $this->root.'/app/private/people/children');
    }

    protected function tearDown(): void
    {
        if (isset($this->root) && is_dir($this->root) && ! is_link($this->root)) {
            $this->assertTrue(File::deleteDirectory($this->root));
        }
        parent::tearDown();
    }

    public function test_actual_public_storage_normalizes_three_formats_and_serves_only_complete_public_bytes(): void
    {
        $storage = new EmployeePhotoStorage;
        $normalizer = new ImageNormalizer;
        $private = $this->root.'/app/private';
        $this->assertTrue(mkdir($private.'/identity-avatars', 0700));
        $this->assertTrue(mkdir($private.'/people/children', 0700, true));
        $secret = str_repeat('a', 32).'.png';
        $this->assertNotFalse(file_put_contents($private.'/identity-avatars/'.$secret, 'synthetic-private-avatar'));
        $this->assertNotFalse(file_put_contents($private.'/people/children/'.$secret, 'synthetic-private-child'));
        $socket = stream_socket_server('tcp://127.0.0.1:0');
        $this->assertIsResource($socket);
        $address = stream_socket_get_name($socket, false);
        fclose($socket);
        $this->assertIsString($address);
        $server = new Process([PHP_BINARY, '-S', $address, '-t', $this->root.'/web'], $this->root);
        $server->start();
        try {
            $ready = false;
            $deadline = microtime(true) + 5;
            do {
                $client = @stream_socket_client('tcp://'.$address, $errno, $error, 0.1);
                if (is_resource($client)) {
                    fclose($client);
                    $ready = true;
                    break;
                }
                usleep(20000);
            } while ($server->isRunning() && microtime(true) < $deadline);
            $this->assertTrue($ready);
            config()->set('app.url', 'https://configured.example.test');
            config()->set('filesystems.disks.public.url', 'https://configured.example.test/storage');
            foreach (['jpg', 'png', 'webp'] as $extension) {
                $image = $normalizer->normalize(AvatarFixtures::image($extension, 1024, 512), $extension);
                $key = $storage->stage($image);
                $this->assertTrue(ImageFormat::validKey($key));
                $this->assertSame(0644, fileperms($this->path($key)) & 0777);
                $this->assertSame(1, stat($this->path($key))['nlink']);
                $this->assertSame($image->bytes, $storage->read($key)->bytes);
                $this->assertSame([512, 256], array_slice(getimagesizefromstring($image->bytes), 0, 2));
                $this->assertSame('https://configured.example.test/storage/employees/'.$key, $storage->url($key));
                $this->assertSame([200, ImageFormat::mime($extension), $image->bytes], $this->http($address, '/storage/employees/'.$key));
            }
            $this->assertSame([], glob($private.'/employee-stage/*'));
            foreach (['/storage/employees/', '/storage/identity-avatars/'.$secret, '/storage/people/children/'.$secret,
                '/storage/../private/identity-avatars/'.$secret, '/storage/employee-stage/'] as $path) {
                $this->assertNotSame(200, $this->http($address, $path)[0]);
            }
            $this->assertNull($storage->url(null));
            $this->reject(fn () => $storage->url('../'.$secret));
            config()->set('filesystems.disks.public.url', 'https://untrusted.example.test/storage');
            $this->reject(fn () => $storage->url($key));
            $this->assertStringNotContainsString('SYNTHETIC-AVATAR-METADATA', $normalizer->normalize(AvatarFixtures::pngOfSize(ImageFormat::LIMIT), 'png')->bytes);
        } finally {
            $server->stop();
        }
    }

    public function test_exclusive_publication_rejects_collision_corruption_and_unsafe_roots(): void
    {
        $storage = new EmployeePhotoStorage;
        $image = $this->image();
        $key = $storage->stage($image);
        $collision = new class($key) extends EmployeePhotoStorage
        {
            public function __construct(private string $key) {}

            protected function newKey(string $extension): string
            {
                return $this->key;
            }
        };
        $this->reject(fn () => $collision->stage($image));
        $this->assertSame($image->bytes, $storage->read($key)->bytes);
        $this->assertSame([], glob($this->root.'/app/private/employee-stage/*'));
        $link = str_repeat('b', 32).'.png';
        $this->assertTrue(symlink($this->path($key), $this->path($link)));
        $this->reject(fn () => $storage->read($link));
        $this->reject(fn () => $storage->delete($link));
        $this->assertSame($image->bytes, $storage->read($key)->bytes);
        $this->assertTrue(unlink($this->path($link)));
        $this->assertTrue(link($this->path($key), $this->path($link)));
        $this->reject(fn () => $storage->read($key));
        $this->reject(fn () => $storage->delete($key));
        $this->assertTrue(unlink($this->path($link)));
        $this->reject(fn () => $storage->read('../'.$key));
        $this->reject(fn () => $storage->stage(new NormalizedImage('png', 'invalid')));
        $this->assertSame(7, file_put_contents($this->path($key), 'corrupt'));
        $this->reject(fn () => $storage->read($key));
        $this->assertTrue(unlink($this->path($key)));

        $public = $this->root.'/app/public';
        $webLink = $this->root.'/web/storage';
        $this->assertTrue(unlink($webLink));
        $this->assertTrue(symlink($this->root.'/app/private', $webLink));
        $this->reject(fn () => $storage->stage($image));
        $this->assertTrue(unlink($webLink));
        $this->assertTrue(symlink($public, $webLink));
        config()->set('filesystems.disks.public.root', $this->root.'/app/private');
        $this->reject(fn () => $storage->stage($image));
        config()->set('filesystems.disks.public.root', $public);
        config()->set('filesystems.disks.identity-avatars.root', $public.'/avatars');
        $this->reject(fn () => $storage->stage($image));
        config()->set('filesystems.disks.identity-avatars.root', $this->root.'/app/private/identity-avatars');
        $this->assertTrue(chmod($public.'/employees', 0777));
        $this->reject(fn () => $storage->stage($image));
        $this->assertTrue(chmod($public.'/employees', 0755));
        $this->assertSame($image->bytes, $storage->read($storage->stage($image))->bytes);
    }

    public function test_partial_write_close_and_publication_faults_leave_no_partial_public_candidate(): void
    {
        $image = $this->image();
        $failures = [
            new class extends EmployeePhotoStorage
            {
                private bool $written = false;

                protected function write($handle, string $bytes): int|false
                {
                    if ($this->written) {
                        return false;
                    }
                    $this->written = true;

                    return parent::write($handle, substr($bytes, 0, 5));
                }
            },
            new class extends EmployeePhotoStorage
            {
                protected function close($handle): bool
                {
                    parent::close($handle);

                    return false;
                }
            },
            new class extends EmployeePhotoStorage
            {
                protected function publish(string $temporary, string $destination): bool
                {
                    return false;
                }
            },
        ];
        foreach ($failures as $storage) {
            $this->reject(fn () => $storage->stage($image));
            $this->assertSame([], glob($this->root.'/app/public/employees/*'));
            $this->assertSame([], glob($this->root.'/app/private/employee-stage/*'));
        }
    }

    public function test_lifecycle_preserves_references_and_unknown_outcomes_and_rejects_invalid_upload(): void
    {
        $storage = new EmployeePhotoStorage;
        $life = app(EmployeePhotoLifecycle::class);
        $image = $this->image();
        $old = $storage->stage($image);
        $candidate = $storage->stage($image);
        $job = DB::table('jobs')->insertGetId(['name' => 'Fixture job']);
        $id = DB::table('employees')->insertGetId(['name' => 'Fixture employee', 'job_id' => $job, 'attendance_type' => 1, 'photo_path' => $old]);
        $life->finish($candidate, $old, 'unknown');
        $this->assertFileExists($this->path($old));
        $this->assertFileExists($this->path($candidate));
        $life->finish($candidate, $old, 'rolled_back');
        $this->assertFileDoesNotExist($this->path($candidate));
        $life->finish(null, $old, 'committed');
        $this->assertFileExists($this->path($old));
        $new = $storage->stage($image);
        DB::table('employees')->where('id', $id)->update(['photo_path' => $new]);
        $life->finish($new, $old, 'committed');
        $this->assertFileDoesNotExist($this->path($old));
        $this->assertSame($image->bytes, $storage->read($new)->bytes);

        // A dangling but retained database key is never reused by a candidate.
        $dangling = str_repeat('c', 32).'.png';
        DB::table('employees')->where('id', $id)->update(['photo_path' => $dangling]);
        $collision = new class($dangling) extends EmployeePhotoStorage
        {
            public function __construct(private string $key) {}

            protected function newKey(string $extension): string
            {
                return $this->key;
            }
        };
        $this->reject(fn () => $collision->stage($image));
        $this->assertFileDoesNotExist($this->path($dangling));
        DB::table('employees')->where('id', $id)->update(['photo_path' => $new]);
        $invalid = $this->root.'/invalid.png';
        file_put_contents($invalid, 'invalid fixture');
        try {
            $life->stage(new UploadedFile($invalid, 'fixture.png', 'image/png', UPLOAD_ERR_OK, true));
            $this->fail('Invalid image must fail.');
        } catch (ValidationException $failure) {
            $this->assertArrayHasKey('photo', $failure->errors());
        }
        $this->assertSame([$this->path($new)], glob($this->root.'/app/public/employees/*'));
    }

    public function test_isolated_database_and_public_private_file_snapshot_restores_exact_references_and_bytes(): void
    {
        $storage = new EmployeePhotoStorage;
        $image = $this->image();
        $public = $storage->stage($image);
        $avatarStorage = new AvatarStorage;
        $avatar = $avatarStorage->stage(new NormalizedAvatar($image->extension, $image->bytes));
        $childStorage = new ChildPhotoStorage;
        $childPhoto = $childStorage->stage($image);
        $founder = User::factory()->create();
        DB::table('users')->where('id', $founder->id)->update(['avatar_key' => $avatar]);
        $guardian = DB::table('guardians')->insertGetId(['name' => 'Restore parent', 'phone' => '01000000001']);
        DB::table('children')->insert(['guardian_id' => $guardian, 'name' => 'Restore child', 'gender' => 1, 'photo_path' => $childPhoto]);
        $job = DB::table('jobs')->insertGetId(['name' => 'Restore job']);
        DB::table('employees')->insert(['job_id' => $job, 'name' => 'Restore employee', 'attendance_type' => 1, 'photo_path' => $public]);
        $tables = ['users', 'guardians', 'children', 'jobs', 'employees'];
        $backup = $this->root.'/snapshot';
        $this->assertTrue(mkdir($backup, 0700));
        $rows = DB::transaction(static fn (): array => collect($tables)->mapWithKeys(static fn ($table) => [$table => DB::table($table)->get()->map(static fn ($row) => (array) $row)->all()])->all());
        $this->assertNotFalse(file_put_contents($backup.'/rows.json', json_encode($rows, JSON_THROW_ON_ERROR)));
        $files = [
            'public' => [$this->path($public), 0644],
            'avatar' => [$this->root.'/app/private/identity-avatars/'.$avatar, 0600],
            'child' => [$this->root.'/app/private/people/children/'.$childPhoto, 0600],
        ];
        foreach ($files as $type => [$path, $mode]) {
            $this->assertTrue(copy($path, $backup.'/'.$type));
            $this->assertTrue(unlink($path));
            $this->assertFileDoesNotExist($path);
        }
        // Isolated disposable database only. No disabled foreign keys or real
        // production restore; preserve dependency order and exact row ids.
        DB::transaction(static function () use ($tables): void {
            foreach (array_reverse($tables) as $table) {
                DB::table($table)->delete();
            }
        });
        foreach ($tables as $table) {
            $this->assertSame(0, DB::table($table)->count());
        }
        $restored = json_decode(file_get_contents($backup.'/rows.json'), true, 512, JSON_THROW_ON_ERROR);
        foreach ($files as $type => [$path, $mode]) {
            $this->assertTrue(copy($backup.'/'.$type, $path));
            $this->assertTrue(chmod($path, $mode));
        }
        DB::transaction(static function () use ($tables, $restored): void {
            foreach ($tables as $table) {
                DB::table($table)->insert($restored[$table]);
            }
        });
        foreach ($tables as $table) {
            $this->assertSame($rows[$table], DB::table($table)->get()->map(static fn ($row) => (array) $row)->all());
        }
        $this->assertSame($image->bytes, $storage->read(DB::table('employees')->value('photo_path'))->bytes);
        $this->assertSame($image->bytes, $avatarStorage->read(DB::table('users')->value('avatar_key'))->bytes);
        $this->assertSame($image->bytes, $childStorage->read(DB::table('children')->value('photo_path'))->bytes);
        $this->assertFileDoesNotExist($this->root.'/web/storage/identity-avatars/'.$avatar);
        $this->assertFileDoesNotExist($this->root.'/web/storage/people/children/'.$childPhoto);
        $this->assertSame($image->bytes, file_get_contents($this->root.'/web/storage/employees/'.$public));
        $this->assertSame(0644, fileperms($this->path($public)) & 0777);
    }

    private function image(): NormalizedImage
    {
        return (new ImageNormalizer)->normalize(AvatarFixtures::image('png'), 'png');
    }

    private function path(string $key): string
    {
        return $this->root.'/app/public/employees/'.$key;
    }

    private function reject(callable $operation): void
    {
        try {
            $operation();
            $this->fail('Unsafe photo operation must fail.');
        } catch (RuntimeException) {
            $this->addToAssertionCount(1);
        }
    }

    private function http(string $address, string $path): array
    {
        $handle = curl_init('http://'.$address.$path);
        curl_setopt_array($handle, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 5, CURLOPT_FOLLOWLOCATION => false, CURLOPT_PATH_AS_IS => true]);
        try {
            $body = curl_exec($handle);
            $this->assertIsString($body);

            return [(int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE), curl_getinfo($handle, CURLINFO_CONTENT_TYPE), $body];
        } finally {
            curl_close($handle);
        }
    }
}
