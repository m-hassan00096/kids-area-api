<?php

// Deliberately no Composer, Laravel, session or database access. Only the
// dedicated guarded loopback transport preflight can use this test router.
if (PHP_SAPI !== 'cli-server' || getenv('GITHUB_ACTIONS') !== 'true'
    || getenv('IDENTITY_TEST_BARE_TRANSPORT') !== '1' || getenv('APP_ENV') !== 'testing'
    || getenv('DB_CONNECTION') !== 'mysql' || getenv('DB_HOST') !== '127.0.0.1'
    || getenv('DB_PORT') !== '3306' || getenv('DB_DATABASE') !== 'kids_area_test'
    || getenv('DB_USERNAME') !== 'kids_area_ci' || getenv('DB_URL') !== ''
    || ($_SERVER['REQUEST_URI'] ?? '') !== '/__transport_probe') {
    http_response_code(503);
    exit;
}

$trace = $_SERVER['HTTP_X_IDENTITY_TEST_TRACE'] ?? '';
$delay = $_SERVER['HTTP_X_KIDS_TEST_DELAY'] ?? '';
$method = $_SERVER['REQUEST_METHOD'] ?? '';
if (! is_string($trace) || preg_match('/\A[1-9][0-9]{0,8}\z/', $trace) !== 1
    || ! in_array($delay, ['0', '20', '100', '900', '1300'], true)
    || ! in_array($method, ['GET', 'POST'], true)) {
    http_response_code(400);
    exit;
}

$phase = static function (string $name) use ($trace): void {
    error_log('KIDS_TEST_HTTP_STAGE '.$trace.' '.$name);
};
register_shutdown_function(static function () use ($phase): void {
    $lastError = error_get_last();
    if ($lastError !== null && in_array($lastError['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR, E_RECOVERABLE_ERROR], true)) {
        $phase('fatal_'.$lastError['type']);
    }
    $phase('shutdown');
});
$phase('entered');
if ($method === 'POST' && file_get_contents('php://input') !== '{"probe":true}') {
    http_response_code(400);
    exit;
}
$phase('handling');
usleep((int) $delay * 1000);
$body = json_encode(['trace' => (int) $trace, 'method' => $method], JSON_THROW_ON_ERROR);
$phase('handled');
header('Content-Type: application/json');
header('Content-Length: '.strlen($body));
header('Connection: close');
$phase('sending');
echo $body;
$phase('sent');
