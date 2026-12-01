<?php

namespace Tests\Support;

use Illuminate\Support\Facades\DB;
use RuntimeException;
use Symfony\Component\Process\Process;

final class AuthenticationHttpServer
{
    public const TEST_DUMMY = '$argon2id$v=19$m=8192,t=2,p=1$VXZMTGdGRzRXUEZHdG5zRg$Tq/XeZvIeRa3oYWgvheX5uEv6srKIg++9oUCo2B4diY';

    public readonly string $url;

    public readonly string $origin;

    public readonly ?string $hostOverride;

    private Process $process;

    private int $trace = 0;

    private ?int $pid = null;

    public function __construct(string $barrierDir, bool $proxy = false, bool $secure = false, bool $fullCost = false, bool $splitOrigins = false, bool $bareTransport = false)
    {
        if (! app()->environment('testing') || DB::connection()->getDatabaseName() !== 'kids_area_test'
            || DB::connection()->getConfig('username') !== 'kids_area_ci'
            || ! in_array(DB::connection()->getConfig('host'), ['127.0.0.1', 'localhost'], true)) {
            throw new RuntimeException('Unsafe authentication HTTP test environment.');
        }

        $runtimeMode = getenv('KIDS_TEST_HTTP_OPCACHE_MODE') ?: 'default';
        if (! in_array($runtimeMode, ['default', 'disabled'], true)) {
            throw new RuntimeException('Invalid synthetic PHP runtime profile.');
        }

        if (($bareTransport || $runtimeMode === 'disabled') && (getenv('GITHUB_ACTIONS') !== 'true' || DB::connection()->getConfig('host') !== '127.0.0.1'
            || (string) DB::connection()->getConfig('port') !== '3306' || DB::connection()->getConfig('unix_socket') || getenv('DB_URL') !== '')) {
            throw new RuntimeException('Unsafe HTTP diagnostic environment.');
        }

        $socket = stream_socket_server('tcp://127.0.0.1:0');
        if ($socket === false) {
            throw new RuntimeException('Unable to allocate test HTTP port.');
        }
        $address = stream_socket_get_name($socket, false);
        fclose($socket);

        $this->url = 'http://'.$address;
        $secure = $secure || $splitOrigins;
        $apiOrigin = $splitOrigins ? 'https://api.kids.example.test' : ($secure ? 'https://' : 'http://').$address;
        $this->origin = $splitOrigins ? 'https://staff.kids.example.test' : $apiOrigin;
        $this->hostOverride = $splitOrigins ? 'api.kids.example.test' : null;
        $connection = DB::connection();
        // CI explicitly selects the guarded, unoptimized HTTP server profile.
        // Original runner defaults remain available for a separate experiment.
        $runtimeOptions = $runtimeMode === 'disabled'
            ? ['-d', 'opcache.enable=0', '-d', 'opcache.enable_cli=0', '-d', 'opcache.jit=disable', '-d', 'opcache.jit_buffer_size=0']
            : [];
        $this->process = new Process(
            [PHP_BINARY, ...$runtimeOptions, '-d', 'post_max_size=4M', '-d', 'upload_max_filesize=2M', '-S', $address, base_path($bareTransport ? 'tests/Support/http-transport-probe-router.php' : 'tests/Support/authentication-router.php')],
            base_path(),
            [
                'APP_ENV' => 'testing',
                'APP_DEBUG' => 'true',
                'APP_KEY' => (string) config('app.key'),
                'APP_URL' => $apiOrigin,
                'APP_LOCALE' => 'ar',
                'APP_FALLBACK_LOCALE' => 'ar',
                'DB_CONNECTION' => 'mysql',
                'DB_HOST' => (string) $connection->getConfig('host'),
                'DB_PORT' => (string) $connection->getConfig('port'),
                'DB_DATABASE' => 'kids_area_test',
                'DB_USERNAME' => 'kids_area_ci',
                'DB_PASSWORD' => (string) $connection->getConfig('password'),
                'DB_URL' => '',
                'SESSION_DRIVER' => 'database',
                'SESSION_SECURE_COOKIE' => $secure ? 'true' : 'false',
                'SESSION_DOMAIN' => $splitOrigins ? '.kids.example.test' : '',
                'CACHE_STORE' => 'array',
                'QUEUE_CONNECTION' => 'sync',
                'IDENTITY_API_ORIGIN' => $splitOrigins ? $apiOrigin.':443' : $apiOrigin,
                'IDENTITY_FRONTEND_ORIGINS' => $splitOrigins ? $this->origin.':443' : $this->origin,
                'IDENTITY_TRUSTED_PROXIES' => $proxy || $secure ? '127.0.0.1' : '',
                'IDENTITY_DUMMY_HASH' => $fullCost ? '' : self::TEST_DUMMY,
                'ARGON_MEMORY' => $fullCost ? '65536' : '8192',
                'ARGON_TIME' => $fullCost ? '4' : '2',
                'ARGON_THREADS' => '1',
                'LOG_CHANNEL' => 'errorlog',
                'LOG_LEVEL' => 'debug',
                'IDENTITY_TEST_BARRIER_DIR' => $barrierDir,
                'PHP_CLI_SERVER_WORKERS' => false,
                'IDENTITY_TEST_HTTP_OPCACHE_MODE' => $runtimeMode,
                'IDENTITY_TEST_BARE_TRANSPORT' => $bareTransport ? '1' : false,
            ],
            null,
            180,
        );
        $this->process->start();
        $this->pid = $this->process->getPid();
        $deadline = microtime(true) + 5;
        do {
            $connection = @stream_socket_client('tcp://'.$address, $errno, $error, 0.1);
            if ($connection !== false) {
                fclose($connection);

                return;
            }
            if (! $this->process->isRunning()) {
                break;
            }
            usleep(20000);
        } while (microtime(true) < $deadline);

        $this->stop();
        throw new RuntimeException('Isolated authentication HTTP server did not start.');
    }

    public function pump(): bool
    {
        // Symfony refreshes process status and drains available child output
        // nonblocking. Keep the existing safe diagnostic extraction intact.
        return $this->process->isRunning();
    }

    public function nextTrace(): int
    {
        return ++$this->trace;
    }

    public function tracePhases(int $trace): string
    {
        $output = $this->process->getErrorOutput();
        preg_match_all('/KIDS_TEST_HTTP_STAGE '.(string) $trace.' (entered|request_captured|application_loaded|bootstrapping|bootstrapped|checking_db|db_config_verified|db_verified|fixture_verified|handling|handled|sending|sent|terminated|fatal_[0-9]+|shutdown)\\b/', $output, $matches);

        return $matches[1] === [] ? 'none' : implode(',', $matches[1]);
    }

    public function observeAfterEmptyReply(int $trace): string
    {
        // Observe only the already-failed transfer; never send another request
        // or change its result. A late phase/exit can distinguish an early
        // disconnect from missing process output at the instant of failure.
        $deadline = hrtime(true) + 500000000;
        do {
            $running = $this->pump();
            $phases = $this->tracePhases($trace);
            if (! $running || str_contains($phases, 'shutdown') || hrtime(true) >= $deadline) {
                break;
            }
            usleep(20000);
        } while (true);

        return sprintf('later_server_running=%d later_phases=%s %s', (int) $running, $phases, $this->processOutcome());
    }

    public function processOutcome(): string
    {
        if ($this->process->isRunning()) {
            return 'exit_code=none term_signal=none';
        }

        return sprintf(
            'exit_code=%s term_signal=%s',
            $this->process->getExitCode() ?? 'none',
            $this->process->hasBeenSignaled() ? $this->process->getTermSignal() : 'none',
        );
    }

    public function diagnostic(): string
    {
        // Test server has synthetic data only. Emit only a safe error category,
        // method/class identifiers and source location, not raw exception text.
        $output = $this->process->getErrorOutput();
        preg_match_all('/(?:Uncaught\s+[A-Za-z0-9_\\\\]+|Call to undefined method [A-Za-z0-9_\\\\:]+|Target class \[[A-Za-z0-9_\\\\.-]+\] does not exist|Class "[A-Za-z0-9_\\\\]+" not found|Cannot redeclare [A-Za-z0-9_\\\\:]+|[A-Za-z0-9_.-]+\.php(?::| on line )\d+)/', $output, $matches);

        return implode('; ', array_slice(array_unique($matches[0]), -12)).'; server_pid='.($this->pid ?? 'unknown').'; '.$this->runtimeProfile();
    }

    private function runtimeProfile(): string
    {
        $output = $this->process->getErrorOutput();
        preg_match('/KIDS_TEST_PHP_RUNTIME mode=(?:default|disabled) opcache_loaded=[01] enable=[01] enable_cli=[01] jit_buffer_bytes=[0-9]+ jit_mode=[a-z0-9]+ cache_active=[01] jit_enabled=[01] jit_on=[01]/', $output, $match);

        return $match[0] ?? 'KIDS_TEST_PHP_RUNTIME not_observed';
    }

    public function stop(): void
    {
        if (getenv('KIDS_TEST_HTTP_OPCACHE_MODE') === 'disabled' || getenv('KIDS_TEST_HTTP_REPORT_PROFILE') === '1') {
            // Emit only the verified child configuration, never request data.
            fwrite(STDOUT, $this->runtimeProfile().' server_pid='.($this->pid ?? 'unknown').PHP_EOL);
        }
        if ($this->process->isRunning()) {
            $this->process->stop(2);
        }
    }
}
