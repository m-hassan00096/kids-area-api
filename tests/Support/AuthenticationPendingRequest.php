<?php

namespace Tests\Support;

use CurlHandle;
use RuntimeException;

final class AuthenticationPendingRequest
{
    public array $headers = [];

    public function __construct(
        public readonly CurlHandle $handle,
        private readonly AuthenticationBrowser $browser,
        private readonly AuthenticationHttpServer $server,
        private readonly string $method,
        private readonly int $trace,
    ) {}

    public function finish(string|false $body): AuthenticationHttpResponse
    {
        // Drain the child process pipes without logging bodies, cookies or
        // exception messages. Capture transport evidence before any new request.
        $running = $this->server->pump();
        $errno = curl_errno($this->handle);
        if ($body === false || $errno !== 0) {
            throw new RuntimeException(sprintf(
                'Synthetic HTTP request failed: trace=%d method=%s curl_errno=%d http_status=%d elapsed_ms=%.1f server_running=%d phases=%s; %s',
                $this->trace,
                $this->method,
                $errno,
                (int) curl_getinfo($this->handle, CURLINFO_RESPONSE_CODE),
                (float) curl_getinfo($this->handle, CURLINFO_TOTAL_TIME) * 1000,
                (int) $running,
                $this->server->tracePhases($this->trace),
                $this->server->diagnostic(),
            ));
        }
        foreach ($this->headers['set-cookie'] ?? [] as $header) {
            $pair = explode(';', $header, 2)[0];
            [$name, $value] = explode('=', $pair, 2);
            if ($value === '' || str_contains(strtolower($header), 'max-age=0')) {
                unset($this->browser->cookies[$name]);
            } else {
                $this->browser->cookies[$name] = $value;
            }
        }

        return new AuthenticationHttpResponse((int) curl_getinfo($this->handle, CURLINFO_RESPONSE_CODE), $body, $this->headers);
    }
}
