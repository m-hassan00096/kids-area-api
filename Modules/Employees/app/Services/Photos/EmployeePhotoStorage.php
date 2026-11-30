<?php

namespace Modules\Employees\Services\Photos;

use App\Services\Images\ImageFormat;
use App\Services\Images\NormalizedImage;
use App\Support\SensitiveQueryScope;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use LogicException;
use Modules\Employees\Models\Employee;
use RuntimeException;
use SensitiveParameter;
use Throwable;

class EmployeePhotoStorage
{
    public function stage(#[SensitiveParameter] NormalizedImage $image): string
    {
        if (DB::transactionLevel() !== 0) {
            throw new LogicException('Publish Employee photo before the outer transaction.');
        }
        if (! ImageFormat::normalized($image->bytes, $image->extension)) {
            throw new RuntimeException('Invalid normalized Employee photo.');
        }
        [$root, $stage] = $this->directories();
        $key = $this->newKey($image->extension);
        if (! ImageFormat::validKey($key) || ImageFormat::extension($key) !== $image->extension
            || SensitiveQueryScope::run(DB::connection(), fn () => Employee::query()->useWritePdo()->where('photo_path', $key)->exists())) {
            throw new RuntimeException('Employee photo key unavailable.');
        }
        $temporary = $stage.'/'.bin2hex(random_bytes(16)).'.tmp';
        $destination = $root.'/'.$key;
        $handle = @fopen($temporary, 'x+b');
        if ($handle === false) {
            throw new RuntimeException('Employee photo exclusive stage failed.');
        }
        $owned = fstat($handle);
        $published = false;
        try {
            if ($owned === false || ! $this->sameFile($temporary, $owned, 1)
                || ! @chmod($temporary, 0600) || ! $this->sameFile($temporary, $owned, 1)) {
                throw new RuntimeException('Employee photo stage permissions failed.');
            }
            $offset = 0;
            $length = strlen($image->bytes);
            while ($offset < $length) {
                $written = $this->write($handle, substr($image->bytes, $offset));
                if (! is_int($written) || $written <= 0 || $written > $length - $offset) {
                    throw new RuntimeException('Employee photo stage write failed.');
                }
                $offset += $written;
            }
            if (! @fflush($handle) || ! @rewind($handle)
                || @stream_get_contents($handle, ImageFormat::LIMIT + 1) !== $image->bytes) {
                throw new RuntimeException('Employee photo stage verification failed.');
            }
            if (! $this->close($handle)) {
                throw new RuntimeException('Employee photo stage close failed.');
            }
            if (! $this->sameFile($temporary, $owned, 1) || ! @chmod($temporary, 0644)
                || ! $this->sameFile($temporary, $owned, 1)) {
                throw new RuntimeException('Employee photo publication permissions failed.');
            }
            // Publish complete bytes with an exclusive hard link on the same
            // filesystem. Never rename over an existing public file.
            if (! $this->publish($temporary, $destination)) {
                throw new RuntimeException('Employee photo exclusive publication failed.');
            }
            $published = true;
            if (! $this->sameFile($destination, $owned, 2) || ! $this->sameFile($temporary, $owned, 2)
                || ! @unlink($temporary) || ! $this->sameFile($destination, $owned, 1)
                || $this->read($key)->bytes !== $image->bytes) {
                throw new RuntimeException('Employee photo publication verification failed.');
            }

            return $key;
        } catch (Throwable $failure) {
            if (is_resource($handle)) {
                @fclose($handle);
            }
            // Never remove a collision or a replaced inode. A complete but
            // uncertain candidate is retained rather than deleting other data.
            if ($owned !== false) {
                if ($published && $this->sameFile($destination, $owned, null)) {
                    @unlink($destination);
                }
                if ($this->sameFile($temporary, $owned, null)) {
                    @unlink($temporary);
                }
            }
            if (($published && (file_exists($destination) || is_link($destination)))
                || file_exists($temporary) || is_link($temporary)) {
                try {
                    Log::warning('Employee photo stage retained a file.');
                } catch (Throwable) {
                    // Preserve the original failure.
                }
            }

            throw $failure;
        }
    }

    public function read(#[SensitiveParameter] string $key): NormalizedImage
    {
        $path = $this->path($key);
        clearstatcache(true, $path);
        $before = @lstat($path);
        if ($before === false || ! $this->sameFile($path, $before, 1) || ($before['mode'] & 0777) !== 0644
            || $before['size'] < 1 || $before['size'] > ImageFormat::LIMIT) {
            throw new RuntimeException('Employee photo unavailable.');
        }
        $handle = @fopen($path, 'rb');
        if ($handle === false) {
            throw new RuntimeException('Employee photo open failed.');
        }
        try {
            $stat = fstat($handle);
            if ($stat === false || $stat['ino'] !== $before['ino'] || $stat['dev'] !== $before['dev']
                || $stat['nlink'] !== 1 || ($stat['mode'] & 0777) !== 0644
                || ! $this->sameFile($path, $stat, 1)) {
                throw new RuntimeException('Employee photo identity changed.');
            }
            $bytes = @stream_get_contents($handle, ImageFormat::LIMIT + 1);
        } finally {
            @fclose($handle);
        }
        $extension = ImageFormat::extension($key);
        if (! is_string($bytes) || strlen($bytes) !== $before['size'] || $extension === null
            || ! ImageFormat::normalized($bytes, $extension)) {
            throw new RuntimeException('Employee photo stored data invalid.');
        }

        return new NormalizedImage($extension, $bytes);
    }

    public function delete(#[SensitiveParameter] string $key): void
    {
        $path = $this->path($key);
        clearstatcache(true, $path);
        $stat = @lstat($path);
        if ($stat === false && ! file_exists($path) && ! is_link($path)) {
            return;
        }
        if ($stat === false || ($stat['mode'] & 0777) !== 0644 || ! $this->sameFile($path, $stat, 1) || ! @unlink($path)) {
            throw new RuntimeException('Employee photo cleanup failed.');
        }
    }

    public function url(#[SensitiveParameter] ?string $key): ?string
    {
        if ($key === null) {
            return null;
        }
        if (! ImageFormat::validKey($key)) {
            throw new RuntimeException('Invalid stored Employee photo key.');
        }
        $base = config('filesystems.disks.public.url');
        $appUrl = config('app.url');
        $parts = is_string($base) ? parse_url($base) : false;
        if (! is_string($appUrl) || $base !== rtrim($appUrl, '/').'/storage'
            || ! is_array($parts) || ! in_array($parts['scheme'] ?? null, ['http', 'https'], true)
            || ! is_string($parts['host'] ?? null) || $parts['host'] === ''
            || isset($parts['user'], $parts['pass']) || isset($parts['user']) || isset($parts['pass'])
            || isset($parts['query']) || isset($parts['fragment'])) {
            throw new RuntimeException('Employee photo URL configuration invalid.');
        }

        return $base.'/employees/'.$key;
    }

    protected function newKey(string $extension): string
    {
        return bin2hex(random_bytes(16)).'.'.$extension;
    }

    protected function write($handle, #[SensitiveParameter] string $bytes): int|false
    {
        return @fwrite($handle, $bytes);
    }

    protected function close($handle): bool
    {
        return @fclose($handle);
    }

    protected function publish(#[SensitiveParameter] string $temporary, #[SensitiveParameter] string $destination): bool
    {
        return @link($temporary, $destination);
    }

    private function path(#[SensitiveParameter] string $key): string
    {
        if (! ImageFormat::validKey($key)) {
            throw new RuntimeException('Invalid Employee photo key.');
        }
        [$root] = $this->directories();

        return $root.'/'.$key;
    }

    private function directories(): array
    {
        $disk = config('filesystems.disks.public');
        if (($disk['driver'] ?? null) !== 'local' || ($disk['visibility'] ?? null) !== 'public') {
            throw new RuntimeException('Invalid public Employee photo disk.');
        }
        $public = $this->absolute($disk['root'] ?? null);
        $private = $this->absolute(config('filesystems.disks.local.root'));
        $link = $this->absolute(public_path('storage'));
        if (basename($public) !== 'public' || basename($private) !== 'private' || dirname($public) !== dirname($private)
            || config('filesystems.links') !== [$link => $public]
            || ! is_link($link) || realpath($link) !== $public
            || $this->overlaps($public, $this->absolute(public_path()))
            || $this->overlaps($private, $this->absolute(public_path()))) {
            throw new RuntimeException('Employee photo public/private mapping invalid.');
        }
        foreach ([config('filesystems.disks.identity-avatars.root'), config('filesystems.disks.people-child-photos.root')] as $root) {
            $root = $this->absolute($root);
            $resolved = realpath($root);
            if ($this->overlaps($public, $root) || ($resolved !== false && $this->overlaps($public, $resolved))
                || $this->overlaps($private.'/employee-stage', $root)) {
                throw new RuntimeException('Employee photo overlaps a private storage boundary.');
            }
        }
        $this->directory($public, null);
        $this->directory($private, null);
        $root = $public.'/employees';
        $stage = $private.'/employee-stage';
        $this->directory($root, 0755);
        $this->directory($stage, 0700);

        return [$root, $stage];
    }

    private function directory(#[SensitiveParameter] string $path, ?int $createMode): void
    {
        $parent = '';
        foreach (explode('/', ltrim($path, '/')) as $part) {
            $parent .= '/'.$part;
            clearstatcache(true, $parent);
            $stat = @lstat($parent);
            if ($stat === false && $parent === $path && $createMode !== null) {
                if (! @mkdir($parent, $createMode) && ! is_dir($parent)) {
                    throw new RuntimeException('Employee photo directory unavailable.');
                }
                clearstatcache(true, $parent);
                $stat = @lstat($parent);
            }
            if ($stat === false || ($stat['mode'] & 0170000) !== 0040000 || realpath($parent) !== $parent) {
                throw new RuntimeException('Employee photo directory invalid.');
            }
        }
        if (($stat['mode'] & 0022) !== 0 || ($createMode !== null && ($stat['mode'] & 0777) !== $createMode)) {
            throw new RuntimeException('Employee photo directory permissions invalid.');
        }
    }

    private function sameFile(#[SensitiveParameter] string $path, array $expected, ?int $links): bool
    {
        clearstatcache(true, $path);
        $actual = @lstat($path);

        return $actual !== false && ($actual['mode'] & 0170000) === 0100000
            && $actual['ino'] === $expected['ino'] && $actual['dev'] === $expected['dev']
            && ($links === null || $actual['nlink'] === $links);
    }

    private function absolute(#[SensitiveParameter] mixed $path): string
    {
        if (! is_string($path) || ! str_starts_with($path, '/') || str_contains($path, "\0")
            || str_contains($path, '\\') || preg_match('#(?:^|/)\.{1,2}(?:/|$)#', $path) === 1) {
            throw new RuntimeException('Invalid Employee photo root.');
        }
        $path = rtrim($path, '/');
        if ($path === '' || str_contains($path, '//')) {
            throw new RuntimeException('Invalid Employee photo root.');
        }

        return $path;
    }

    private function overlaps(#[SensitiveParameter] string $first, #[SensitiveParameter] string $second): bool
    {
        return $first === $second || str_starts_with($first.'/', $second.'/') || str_starts_with($second.'/', $first.'/');
    }
}
