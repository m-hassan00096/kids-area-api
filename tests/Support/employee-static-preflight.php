<?php

use App\Services\Images\ImageFormat;
use App\Services\Images\ImageNormalizer;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\File;
use Symfony\Component\Process\Process;

require dirname(__DIR__, 2).'/vendor/autoload.php';
$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

set_exception_handler(static function (Throwable $failure): void {
    fwrite(STDERR, 'Employee static feasibility aborted: '.$failure::class.' at '.basename($failure->getFile()).':'.$failure->getLine().PHP_EOL);
    exit(1);
});

function requireEmployeeStatic(bool $condition, string $reason): void
{
    if (! $condition) {
        fwrite(STDERR, $reason.PHP_EOL);
        throw new RuntimeException($reason);
    }
}

requireEmployeeStatic($app->environment('testing') && getenv('GITHUB_ACTIONS') === 'true'
    && getenv('EMPLOYEE_PREFLIGHT_ISOLATED_JOB') === '1' && getenv('DB_URL') === '',
    'Static feasibility must run in the dedicated disposable CI job.');
requireEmployeeStatic(config('filesystems.disks.public.driver') === 'local'
    && config('filesystems.disks.public.root') === storage_path('app/public')
    && config('filesystems.links') === [public_path('storage') => storage_path('app/public')]
    && config('filesystems.disks.identity-avatars.root') === storage_path('app/private/identity-avatars')
    && config('filesystems.disks.people-child-photos.root') === storage_path('app/private/people/children'),
    'Public/private disk mapping differs from the reviewed plan.');
requireEmployeeStatic(config('filesystems.disks.public.url') === rtrim(config('app.url'), '/').'/storage',
    'Public URL does not derive from trusted application configuration.');

$root = sys_get_temp_dir().'/employee-static-'.bin2hex(random_bytes(16));
requireEmployeeStatic(mkdir($root, 0700), 'Could not create owned synthetic root.');
$server = null;
$observations = [];
try {
    foreach (['web', 'app/public/employees', 'app/private/identity-avatars', 'app/private/people/children', 'app/private/employee-stage'] as $directory) {
        requireEmployeeStatic(mkdir($root.'/'.$directory, 0700, true), 'Could not create fixture directory.');
    }
    requireEmployeeStatic(symlink($root.'/app/public', $root.'/web/storage')
        && realpath($root.'/web/storage') === $root.'/app/public', 'Exclusive public-root mapping unavailable.');
    $privateKey = str_repeat('b', 32).'.png';
    $privateBytes = 'synthetic-private-fixture-'.bin2hex(random_bytes(16));
    foreach (['identity-avatars', 'people/children'] as $directory) {
        requireEmployeeStatic(file_put_contents($root.'/app/private/'.$directory.'/'.$privateKey, $privateBytes) === strlen($privateBytes), 'Private fixture write failed.');
    }
    $socket = stream_socket_server('tcp://127.0.0.1:0');
    requireEmployeeStatic(is_resource($socket), 'Cannot allocate isolated HTTP port.');
    $address = stream_socket_get_name($socket, false);
    fclose($socket);
    requireEmployeeStatic(is_string($address) && str_starts_with($address, '127.0.0.1:'), 'Invalid local test address.');
    // Use PHP's native static server, without Laravel, a router script or API
    // image handler. Host-specific no-execution/nosniff hardening is a later
    // release gate; this synthetic root contains no PHP or executable files.
    $server = new Process([PHP_BINARY, '-S', $address, '-t', $root.'/web'], $root);
    $server->start();
    $ready = false;
    $deadline = microtime(true) + 5;
    do {
        $connection = @stream_socket_client('tcp://'.$address, $errno, $error, 0.1);
        if (is_resource($connection)) {
            fclose($connection);
            $ready = true;
            break;
        }
        usleep(20000);
    } while ($server->isRunning() && microtime(true) < $deadline);
    requireEmployeeStatic($ready, 'Native static test server failed to start.');

    $request = static function (string $path) use ($address): array {
        $handle = curl_init('http://'.$address.$path);
        curl_setopt_array($handle, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 5, CURLOPT_FOLLOWLOCATION => false, CURLOPT_PATH_AS_IS => true]);
        try {
            $body = curl_exec($handle);
            requireEmployeeStatic(is_string($body), 'Static HTTP request failed.');

            return [(int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE), curl_getinfo($handle, CURLINFO_CONTENT_TYPE), $body];
        } finally {
            curl_close($handle);
        }
    };
    $normalizer = app(ImageNormalizer::class);
    foreach (['jpg', 'png', 'webp'] as $extension) {
        $source = imagecreatetruecolor(700, 350);
        requireEmployeeStatic($source instanceof GdImage && imagefill($source, 0, 0, imagecolorallocate($source, 100, 180, 210)), 'Could not generate synthetic image.');
        ob_start();
        try {
            $encoded = match ($extension) {
                'jpg' => imagejpeg($source),
                'png' => imagepng($source),
                'webp' => imagewebp($source),
            };
            $raw = ob_get_contents();
        } finally {
            ob_end_clean();
        }
        requireEmployeeStatic($encoded && is_string($raw), 'Synthetic image encoding failed.');
        $image = $normalizer->normalize($raw, $extension);
        $dimensions = getimagesizefromstring($image->bytes);
        requireEmployeeStatic(ImageFormat::normalized($image->bytes, $extension)
            && $dimensions[0] === 512 && $dimensions[1] === 256, 'Shared normalizer returned invalid dimensions.');
        $key = bin2hex(random_bytes(16)).'.'.$extension;
        $stage = $root.'/app/private/employee-stage/'.$key;
        $destination = $root.'/app/public/employees/'.$key;
        $url = '/storage/employees/'.$key;
        requireEmployeeStatic(ImageFormat::validKey($key), 'Generated key is invalid.');
        $file = fopen($stage, 'xb');
        requireEmployeeStatic(is_resource($file), 'Exclusive private stage unavailable.');
        try {
            requireEmployeeStatic(fwrite($file, $image->bytes) === strlen($image->bytes) && fflush($file), 'Incomplete candidate write.');
        } finally {
            requireEmployeeStatic(fclose($file), 'Candidate close failed.');
        }
        requireEmployeeStatic(chmod($stage, 0644) && file_get_contents($stage) === $image->bytes, 'Staged candidate verification failed.');
        requireEmployeeStatic($request($url)[0] === 404, 'Candidate appeared in public tree before publication.');
        requireEmployeeStatic(link($stage, $destination) && ! is_link($destination)
            && is_file($destination) && ! @link($stage, $destination), 'Exclusive publication/no-overwrite unavailable.');
        requireEmployeeStatic(unlink($stage), 'Private stage cleanup failed.');
        [$status, $type, $body] = $request($url);
        requireEmployeeStatic($status === 200 && $type === ImageFormat::mime($extension)
            && $body === $image->bytes, 'Native static response did not preserve normalized image/type.');
        $observations[] = ['format' => $extension, 'status' => $status, 'mime' => $type, 'bytes' => strlen($body), 'exclusivePublication' => true];
    }

    foreach ([
        '/storage/employees/', '/storage/identity-avatars/'.$privateKey,
        '/storage/people/children/'.$privateKey, '/storage/../private/identity-avatars/'.$privateKey,
        '/storage/%2e%2e/private/people/children/'.$privateKey, '/storage/employees/unapproved.php',
    ] as $path) {
        [$status, , $body] = $request($path);
        requireEmployeeStatic(in_array($status, [400, 403, 404], true) && ! str_contains($body, $privateBytes),
            'Synthetic private path, listing or unapproved file was served.');
    }
} finally {
    if ($server !== null) {
        $server->stop(2);
    }
    // Laravel Filesystem does not recurse through symlinks. Remove only this
    // randomly named fixture root; no real application storage is changed.
    requireEmployeeStatic(File::deleteDirectory($root) && ! file_exists($root), 'Owned synthetic static fixture cleanup failed.');
}

echo 'EMPLOYEE_PREFLIGHT_STATIC '.json_encode([
    'formats' => $observations,
    'privatePathsDenied' => true,
    'directoryListingDenied' => true,
    'fixtureRemoved' => true,
    'scope' => 'native isolated static feasibility; production server configuration, nosniff, script-execution policy and backup restore remain separate gates',
], JSON_THROW_ON_ERROR).PHP_EOL;
