<?php

namespace Tests\Support;

use Illuminate\Support\Facades\DB;
use RuntimeException;

final class EmployeePhotoFixture
{
    public static function configure(string $root): void
    {
        if (! app()->environment('testing') || getenv('GITHUB_ACTIONS') !== 'true'
            || DB::connection()->getDatabaseName() !== 'kids_area_test'
            || DB::connection()->getConfig('username') !== 'kids_area_ci'
            || DB::connection()->getConfig('host') !== '127.0.0.1'
            || (string) DB::connection()->getConfig('port') !== '3306'
            || DB::connection()->getConfig('unix_socket')
            || ! str_starts_with($root, sys_get_temp_dir().'/kids-') || ! is_dir(dirname($root))
            || is_link(dirname($root))) {
            throw new RuntimeException('Employee photo fixture requires isolated CI.');
        }
        foreach ([$root, $root.'/app', $root.'/app/public', $root.'/app/private', $root.'/web'] as $directory) {
            if (! is_dir($directory) && ! mkdir($directory, 0700)) {
                throw new RuntimeException('Employee photo fixture directory failed.');
            }
            if (is_link($directory) || realpath($directory) !== $directory) {
                throw new RuntimeException('Employee photo fixture directory invalid.');
            }
        }
        $link = $root.'/web/storage';
        $public = $root.'/app/public';
        if (! is_link($link) && ! symlink($public, $link)) {
            throw new RuntimeException('Employee photo fixture link failed.');
        }
        if (realpath($link) !== $public) {
            throw new RuntimeException('Employee photo fixture link invalid.');
        }
        app()->usePublicPath($root.'/web');
        config()->set('filesystems.disks.public.root', $public);
        config()->set('filesystems.disks.local.root', $root.'/app/private');
        config()->set('filesystems.links', [$link => $public]);
    }
}
