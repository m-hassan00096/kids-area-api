<?php

namespace Modules\People\Services\Photos;

use App\Services\Images\ImageFormat;
use App\Services\Images\NormalizedImage;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use SensitiveParameter;
use Throwable;

class ChildPhotoStorage
{
    public function stage(#[SensitiveParameter] NormalizedImage $image): string
    {
        if (! ImageFormat::normalized($image->bytes, $image->extension)) {
            throw new RuntimeException('Invalid staged child photo.');
        }
        $key = $this->newKey($image->extension);
        $path = $this->path($key);
        // x+b never overwrites an existing file, including on key collision.
        $handle = @fopen($path, 'x+b');
        if ($handle === false) {
            throw new RuntimeException('Child photo exclusive create failed.');
        }
        $closed = false;
        $owned = fstat($handle);
        try {
            if ($owned === false || ! $this->sameFile($path, $owned) || ! @chmod($path, 0600) || ! $this->sameFile($path, $owned)) {
                throw new RuntimeException('Child photo permissions failed.');
            }
            $length = strlen($image->bytes);
            $offset = 0;
            while ($offset < $length) {
                $written = @fwrite($handle, substr($image->bytes, $offset));
                if ($written === false || $written === 0) {
                    throw new RuntimeException('Child photo write failed.');
                }
                $offset += $written;
            }
            if (! @fflush($handle) || ! @rewind($handle)) {
                throw new RuntimeException('Child photo flush failed.');
            }
            $actual = @stream_get_contents($handle, ImageFormat::LIMIT + 1);
            if (! is_string($actual) || ! hash_equals($image->bytes, $actual)) {
                throw new RuntimeException('Child photo write verification failed.');
            }
            $writtenStat = fstat($handle);
            if ($writtenStat === false || ! $this->sameFile($path, $owned) || ($writtenStat['mode'] & 0777) !== 0600) {
                throw new RuntimeException('Child photo identity or permissions changed.');
            }
            $closed = @fclose($handle);
            if (! $closed) {
                throw new RuntimeException('Child photo close failed.');
            }

            return $key;
        } catch (Throwable $exception) {
            if (! $closed && is_resource($handle)) {
                @fclose($handle);
            }
            // Only this attempt's exclusive create is eligible for cleanup.
            if ($owned === false || ! $this->sameFile($path, $owned) || ! @unlink($path)) {
                try {
                    Log::warning('Child photo partial stage retained.');
                } catch (Throwable) {
                    // Keep the original failure.
                }
            }
            throw $exception;
        }
    }

    public function read(string $key): NormalizedImage
    {
        $path = $this->path($key);
        clearstatcache(true, $path);
        $before = @lstat($path);
        if ($before === false || ($before['mode'] & 0170000) !== 0100000 || ($before['mode'] & 0777) !== 0600 || $before['nlink'] !== 1) {
            throw new RuntimeException('Child photo unavailable.');
        }
        $handle = @fopen($path, 'rb');
        if ($handle === false) {
            throw new RuntimeException('Child photo open failed.');
        }
        try {
            $stat = fstat($handle);
            if ($stat === false || $stat['ino'] !== $before['ino'] || $stat['dev'] !== $before['dev']
                || $stat['nlink'] !== 1 || ($stat['mode'] & 0777) !== 0600 || $stat['size'] < 1 || $stat['size'] > ImageFormat::LIMIT) {
                throw new RuntimeException('Child photo file invalid.');
            }
            $bytes = @stream_get_contents($handle, ImageFormat::LIMIT + 1);
        } finally {
            @fclose($handle);
        }
        $extension = ImageFormat::extension($key);
        if (! is_string($bytes) || strlen($bytes) !== $stat['size'] || $extension === null
            || ! ImageFormat::normalized($bytes, $extension)) {
            throw new RuntimeException('Child photo stored data invalid.');
        }

        return new NormalizedImage($extension, $bytes);
    }

    public function delete(string $key): void
    {
        $path = $this->path($key);
        clearstatcache(true, $path);
        $stat = @lstat($path);
        if ($stat === false && ! file_exists($path) && ! is_link($path)) {
            return;
        }
        if ($stat === false || ($stat['mode'] & 0170000) !== 0100000 || ($stat['mode'] & 0777) !== 0600 || ! $this->sameFile($path, $stat) || ! @unlink($path)) {
            throw new RuntimeException('Child photo cleanup failed.');
        }
    }

    protected function newKey(string $extension): string
    {
        return bin2hex(random_bytes(16)).'.'.$extension;
    }

    private function sameFile(string $path, array $expected): bool
    {
        clearstatcache(true, $path);
        $actual = @lstat($path);

        return $actual !== false && ($actual['mode'] & 0170000) === 0100000
            && $actual['ino'] === $expected['ino'] && $actual['dev'] === $expected['dev']
            && $actual['nlink'] === 1;
    }

    private function path(string $key): string
    {
        $disk = config('filesystems.disks.people-child-photos');
        if (! ImageFormat::validKey($key) || ($disk['driver'] ?? null) !== 'local'
            || ($disk['serve'] ?? null) !== false || ($disk['visibility'] ?? null) !== 'private'
            || ($disk['directory_visibility'] ?? null) !== 'private') {
            throw new RuntimeException('Invalid child photo storage key or disk.');
        }
        $root = $this->absoluteRoot($disk['root'] ?? null);
        // Forbid public/Identity roots and configured public links in either
        // direction. Reject symlinked ancestors rather than trusting aliases.
        $blocked = [public_path(), config('filesystems.disks.public.root'), config('filesystems.disks.identity-avatars.root')];
        foreach (config('filesystems.links', []) as $link => $destination) {
            $blocked[] = $link;
            $blocked[] = $destination;
        }
        foreach (config('filesystems.disks', []) as $name => $other) {
            if ($name !== 'people-child-photos' && ($other['driver'] ?? null) === 'local' && ($other['serve'] ?? false)) {
                $blocked[] = $other['root'] ?? null;
            }
        }
        foreach ($blocked as $path) {
            $other = $this->absoluteRoot($path);
            $resolved = realpath($other);
            if ($this->overlaps($root, $other) || ($resolved !== false && $this->overlaps($root, $resolved))) {
                throw new RuntimeException('Child photo root overlaps another storage boundary.');
            }
        }

        // Walk each existing ancestor with lstat. Newly created directories
        // have private modes; refuse aliases, non-directories and unsafe root.
        $parent = '';
        foreach (explode('/', ltrim($root, '/')) as $part) {
            $parent .= '/'.$part;
            clearstatcache(true, $parent);
            $stat = @lstat($parent);
            if ($stat === false) {
                if (! @mkdir($parent, 0700) && ! is_dir($parent)) {
                    throw new RuntimeException('Child photo directory unavailable.');
                }
                clearstatcache(true, $parent);
                $stat = @lstat($parent);
            }
            if ($stat === false || ($stat['mode'] & 0170000) !== 0040000 || realpath($parent) !== $parent) {
                throw new RuntimeException('Child photo directory invalid.');
            }
        }
        if (($stat['mode'] & 0777) !== 0700) {
            throw new RuntimeException('Child photo root is not private.');
        }

        return $root.'/'.$key;
    }

    private function absoluteRoot(mixed $path): string
    {
        if (! is_string($path) || ! str_starts_with($path, '/') || str_contains($path, "\0")
            || str_contains($path, '\\') || preg_match('#(?:^|/)\.{1,2}(?:/|$)#', $path) === 1) {
            throw new RuntimeException('Invalid child photo root configuration.');
        }
        $path = rtrim($path, '/');
        if ($path === '' || str_contains($path, '//')) {
            throw new RuntimeException('Invalid child photo root configuration.');
        }

        return $path;
    }

    private function overlaps(string $first, string $second): bool
    {
        return $first === $second || str_starts_with($first.'/', $second.'/') || str_starts_with($second.'/', $first.'/');
    }
}
