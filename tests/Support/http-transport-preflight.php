<?php

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Tests\Support\AuthenticationBrowser;
use Tests\Support\AuthenticationHttpResponse;
use Tests\Support\AuthenticationHttpServer;

// The parent uses the real test client/server helpers. The bare child does not
// load Composer/Laravel, access a database, or create any business records.
if (PHP_SAPI !== 'cli' || getenv('GITHUB_ACTIONS') !== 'true'
    || getenv('APP_ENV') !== 'testing' || getenv('DB_CONNECTION') !== 'mysql'
    || getenv('DB_HOST') !== '127.0.0.1' || getenv('DB_PORT') !== '3306'
    || getenv('DB_DATABASE') !== 'kids_area_test' || getenv('DB_USERNAME') !== 'kids_area_ci'
    || getenv('DB_URL') !== '' || ! extension_loaded('curl')) {
    fwrite(STDERR, 'Unsafe HTTP transport preflight environment.'.PHP_EOL);
    exit(1);
}

require dirname(__DIR__, 2).'/vendor/autoload.php';

$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

set_exception_handler(static function (Throwable $failure): void {
    fwrite(STDERR, 'HTTP transport preflight aborted: '.$failure::class.' at '.basename($failure->getFile()).':'.$failure->getLine().PHP_EOL);
    exit(1);
});

$connection = DB::connection();
if (! $app->environment('testing') || $connection->getDriverName() !== 'mysql'
    || $connection->getConfig('host') !== '127.0.0.1' || (string) $connection->getConfig('port') !== '3306'
    || $connection->getConfig('unix_socket') || $connection->getDatabaseName() !== 'kids_area_test'
    || $connection->getConfig('username') !== 'kids_area_ci') {
    throw new RuntimeException('Unsafe HTTP transport preflight database configuration.');
}
$actual = $connection->selectOne('SELECT DATABASE() AS db, CURRENT_USER() AS principal, VERSION() AS version, @@default_storage_engine AS engine');
if ($actual->db !== 'kids_area_test' || ! str_starts_with($actual->principal, 'kids_area_ci@')
    || ! str_starts_with($actual->version, '8.') || $actual->engine !== 'InnoDB') {
    throw new RuntimeException('Unsafe HTTP transport preflight database principal.');
}

function emitHttpTransportProbe(string $label, array $data): void
{
    echo $label.' '.json_encode($data, JSON_THROW_ON_ERROR).PHP_EOL;
}

// Independent client control: a tiny HTTP/1.1 exchange over a native socket,
// bypassing libcurl, browser callbacks and multi-handle management.
function bareTransportSocket(AuthenticationHttpServer $server, string $method, int $delay): AuthenticationHttpResponse
{
    $trace = $server->nextTrace();
    $address = substr($server->url, strlen('http://'));
    $server->pump();
    $socket = @stream_socket_client('tcp://'.$address, $errno, $error, 3);
    if ($socket === false) {
        throw new RuntimeException('Bare socket connection failed; errno='.(int) $errno);
    }
    try {
        stream_set_timeout($socket, 25);
        $body = $method === 'POST' ? '{"probe":true}' : '';
        $request = $method." /__transport_probe HTTP/1.1\r\nHost: ".$address
            ."\r\nConnection: close\r\nAccept: application/json\r\nX-Identity-Test-Trace: ".$trace
            ."\r\nX-Kids-Test-Delay: ".$delay."\r\nContent-Type: application/json\r\nContent-Length: ".strlen($body)."\r\n\r\n".$body;
        if (fwrite($socket, $request) !== strlen($request)) {
            throw new RuntimeException('Bare socket request write incomplete.');
        }
        $response = stream_get_contents($socket);
        $timedOut = (bool) stream_get_meta_data($socket)['timed_out'];
    } finally {
        fclose($socket);
    }
    $server->pump();
    if ($timedOut || $response === false || ! str_contains($response, "\r\n\r\n")) {
        throw new RuntimeException('Bare socket response incomplete; trace='.$trace.' timed_out='.(int) $timedOut
            .' phases='.$server->tracePhases($trace).'; '.$server->observeAfterEmptyReply($trace));
    }
    [$head, $body] = explode("\r\n\r\n", $response, 2);
    if (preg_match('/\AHTTP\/1\.[01] ([0-9]{3})\b/', $head, $status) !== 1) {
        throw new RuntimeException('Bare socket response status missing.');
    }

    return new AuthenticationHttpResponse((int) $status[1], $body, []);
}

emitHttpTransportProbe('HTTP_TRANSPORT_ENV', [
    'php' => PHP_VERSION,
    'curl' => curl_version()['version'],
    'os' => PHP_OS_FAMILY,
    'mysql' => $actual->version,
    'scope' => 'guarded loopback only; no domain writes or request retries',
]);

$dir = sys_get_temp_dir().DIRECTORY_SEPARATOR.'kids-auth-'.bin2hex(random_bytes(10));
if (! mkdir($dir, 0700)) {
    throw new RuntimeException('Unable to create transport preflight fixture directory.');
}

$failed = false;
$delays = [0, 20, 100, 900, 1300, 0, 100, 20];
$modes = ['bare_socket', 'bare_easy', 'bare_multi', 'laravel_easy', 'laravel_multi'];
try {
    foreach ($modes as $mode) {
        $bare = str_starts_with($mode, 'bare_');
        $server = null;
        $attempted = 0;
        $passed = 0;
        $failureDetail = null;
        $times = [];
        try {
            $server = new AuthenticationHttpServer($dir, bareTransport: $bare);
            $browser = new AuthenticationBrowser($server);
            for ($i = 0; $i < 24; $i++) {
                $method = $bare && $i % 2 === 1 ? 'POST' : 'GET';
                $delay = $bare ? $delays[$i % count($delays)] : 0;
                $path = $bare ? '/__transport_probe' : '/up';
                $data = $method === 'POST' ? ['probe' => true] : null;
                $options = $bare ? ['headers' => ['X-Kids-Test-Delay' => (string) $delay]] : [];
                $attempted++;
                $start = hrtime(true);
                if ($mode === 'bare_socket') {
                    $response = bareTransportSocket($server, $method, $delay);
                } elseif (str_ends_with($mode, '_easy')) {
                    // Same prepared curl options and response callback as the
                    // real browser, but no curl_multi event loop.
                    $pending = $browser->prepare($method, $path, $data, $options);
                    $body = curl_exec($pending->handle);
                    if ($body !== false && ! is_string($body)) {
                        throw new RuntimeException('Unexpected easy curl response type.');
                    }
                    $response = $pending->finish($body);
                } else {
                    $response = $browser->request($method, $path, $data, $options);
                }
                if ($response->status !== 200) {
                    throw new RuntimeException('Probe returned unexpected HTTP status '.$response->status);
                }
                if ($bare && $response->json() !== ['trace' => $i + 1, 'method' => $method]) {
                    throw new RuntimeException('Bare response correlation mismatch.');
                }
                if (! $bare && $response->body === '') {
                    throw new RuntimeException('Laravel health response unexpectedly empty.');
                }
                $times[] = round((hrtime(true) - $start) / 1000000, 1);
                $passed++;
            }
        } catch (Throwable $failure) {
            $failed = true;
            // Only known sanitized diagnostics may include message text.
            // Never emit raw application exceptions, URLs, headers or bodies.
            $message = $failure->getMessage();
            $safe = str_starts_with($message, 'Synthetic HTTP request failed: ')
                || str_starts_with($message, 'Synthetic HTTP multi failure: ')
                || str_starts_with($message, 'Synthetic HTTP finished without completion: ')
                || str_starts_with($message, 'Bare socket ')
                || str_starts_with($message, 'Probe returned unexpected HTTP status ');
            $failureDetail = $safe ? $message : $failure::class.' at '.basename($failure->getFile()).':'.$failure->getLine();
        } finally {
            $server?->stop();
        }
        emitHttpTransportProbe('HTTP_TRANSPORT_PROBE', [
            'mode' => $mode,
            'attempted' => $attempted,
            'passed' => $passed,
            'target' => 24,
            'delay_ms' => $bare ? $delays : [0],
            'max_wall_ms' => $times === [] ? null : max($times),
            'failure' => $failureDetail,
        ]);
        // Each comparison uses a fresh process and distinct requests. The
        // failed request is never replayed and its failure stays in the result.
    }
} finally {
    if (! rmdir($dir)) {
        $failed = true;
    }
}

emitHttpTransportProbe('HTTP_TRANSPORT_RESULT', ['passed' => ! $failed, 'modes' => count($modes)]);
exit($failed ? 1 : 0);
