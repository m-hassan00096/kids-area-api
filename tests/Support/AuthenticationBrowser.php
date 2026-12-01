<?php

namespace Tests\Support;

use Illuminate\Cookie\CookieValuePrefix;
use Illuminate\Support\Facades\Crypt;
use RuntimeException;

final class AuthenticationBrowser
{
    public array $cookies = [];

    public int $timeMs;

    public bool $historicalUsersRoutes = false;

    public function __construct(public AuthenticationHttpServer $server)
    {
        $this->timeMs = time() * 1000;
    }

    public function prepare(string $method, string $path, ?array $data = null, array $options = []): AuthenticationPendingRequest
    {
        $server = $options['server'] ?? $this->server;
        if (! $server->pump()) {
            throw new RuntimeException('Isolated HTTP server stopped before request; '.$server->diagnostic());
        }
        $trace = $server->nextTrace();
        $headers = [
            'Accept' => 'application/json',
            'Connection' => 'close',
            'X-Identity-Test-Trace' => (string) $trace,
            'Origin' => $server->origin,
            'X-Identity-Test-Time' => (string) $this->timeMs,
        ];
        if (str_starts_with($server->origin, 'https:')) {
            $headers['X-Forwarded-Proto'] = 'https';
        }
        if ($server->hostOverride !== null) {
            $headers['Host'] = $server->hostOverride;
        }
        if ($this->cookies !== []) {
            $headers['Cookie'] = implode('; ', array_map(fn ($name, $value) => $name.'='.$value, array_keys($this->cookies), $this->cookies));
        }
        if (($options['csrf'] ?? 'valid') === 'valid' && isset($this->cookies['XSRF-TOKEN'])) {
            $headers['X-XSRF-TOKEN'] = rawurldecode($this->cookies['XSRF-TOKEN']);
        } elseif (($options['csrf'] ?? null) === 'bad') {
            $headers['X-XSRF-TOKEN'] = 'invalid-synthetic-csrf';
        }
        if ($data !== null || isset($options['raw'])) {
            $headers['Content-Type'] = 'application/json';
        }
        if ($this->historicalUsersRoutes && preg_match('#\A/api/v1/users(?:[/?]|$)#', $path) === 1) {
            $headers['X-Identity-Test-Legacy-Users'] = '1';
        }
        foreach ($options['headers'] ?? [] as $name => $value) {
            if ($value === null) {
                unset($headers[$name]);
            } else {
                $headers[$name] = $value;
            }
        }

        $handle = curl_init($server->url.$path);
        if ($handle === false) {
            throw new RuntimeException('Unable to initialize synthetic HTTP request.');
        }
        $pending = new AuthenticationPendingRequest($handle, $this, $server, $method, $trace);
        // The callback owns only the header array, not the pending object or
        // its CurlHandle. Avoid retaining completed handles in a reference cycle.
        $received = [];
        $pending->headers = &$received;
        curl_setopt_array($handle, [
            // Each synthetic request owns a direct loopback HTTP/1.1
            // connection. Do not reuse a socket or inherit runner proxies.
            CURLOPT_HTTP_VERSION => CURL_HTTP_VERSION_1_1,
            CURLOPT_PROXY => '',
            CURLOPT_FRESH_CONNECT => true,
            CURLOPT_FORBID_REUSE => true,
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_NOBODY => $method === 'HEAD',
            CURLOPT_HTTPHEADER => array_map(fn ($name, $value) => $name.': '.$value, array_keys($headers), $headers),
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 3,
            CURLOPT_TIMEOUT => 25,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_HEADERFUNCTION => static function ($handle, string $line) use (&$received): int {
                if (str_contains($line, ':')) {
                    [$name, $value] = explode(':', $line, 2);
                    $received[strtolower(trim($name))][] = trim($value);
                }

                return strlen($line);
            },
        ]);
        if ($data !== null || isset($options['raw'])) {
            curl_setopt($handle, CURLOPT_POSTFIELDS, $options['raw'] ?? json_encode($data, JSON_THROW_ON_ERROR));
        }

        return $pending;
    }

    public function request(string $method, string $path, ?array $data = null, array $options = []): AuthenticationHttpResponse
    {
        $pending = $this->prepare($method, $path, $data, $options);

        // Keep draining the isolated server's process pipes while HTTP is
        // in flight, rather than blocking in curl_exec with undrained output.
        // One handle, one request; never retry an uncertain outcome.
        $multi = curl_multi_init();
        try {
            if (curl_multi_add_handle($multi, $pending->handle) !== CURLM_OK) {
                throw new RuntimeException('Unable to add synthetic HTTP request.');
            }
            do {
                do {
                    $status = curl_multi_exec($multi, $running);
                } while ($status === CURLM_CALL_MULTI_PERFORM);
                $pending->pump();
                if ($status !== CURLM_OK) {
                    throw new RuntimeException('Synthetic HTTP multi failure: '.$status.'; '.$pending->diagnostic());
                }
                while ($message = curl_multi_info_read($multi)) {
                    if ($message['msg'] === CURLMSG_DONE && $message['handle'] === $pending->handle) {
                        return $pending->finish(curl_multi_getcontent($pending->handle), $message['result']);
                    }
                }
                if ($running > 0 && curl_multi_select($multi, 0.02) === -1) {
                    usleep(1000);
                }
            } while ($running > 0);

            throw new RuntimeException('Synthetic HTTP finished without completion: '.$pending->diagnostic());
        } finally {
            curl_multi_remove_handle($multi, $pending->handle);
            curl_multi_close($multi);
        }
    }

    public function handshake(array $options = []): AuthenticationHttpResponse
    {
        return $this->request('GET', '/sanctum/csrf-cookie', options: $options);
    }

    public function login(string $username, string $password = 'test-fixture-only-password', array $options = []): AuthenticationHttpResponse
    {
        return $this->request('POST', '/api/v1/auth/login', ['username' => $username, 'password' => $password], $options);
    }

    public function me(array $options = []): AuthenticationHttpResponse
    {
        return $this->request('GET', '/api/v1/auth/me', options: $options);
    }

    public function sessionId(): string
    {
        $cookie = $this->cookies[config('session.cookie')] ?? null;
        if ($cookie === null) {
            throw new RuntimeException('Synthetic browser has no session cookie.');
        }

        return CookieValuePrefix::remove(Crypt::decryptString(rawurldecode($cookie)));
    }
}
