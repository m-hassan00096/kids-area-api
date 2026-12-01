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

    public function pump(): bool
    {
        return $this->server->pump();
    }

    public function diagnostic(?int $result = null): string
    {
        $running = $this->pump();
        $errno = $result ?? curl_errno($this->handle);
        $phases = $this->server->tracePhases($this->trace);
        $outcome = $this->server->processOutcome();
        $later = $errno === CURLE_GOT_NOTHING ? $this->server->observeAfterEmptyReply($this->trace) : 'not_observed';

        return sprintf(
            'trace=%d method=%s curl_errno=%d http_status=%d elapsed_ms=%.1f connect_ms=%.1f starttransfer_ms=%.1f server_running=%d phases=%s; %s; %s; %s',
            $this->trace,
            $this->method,
            $errno,
            (int) curl_getinfo($this->handle, CURLINFO_RESPONSE_CODE),
            (float) curl_getinfo($this->handle, CURLINFO_TOTAL_TIME) * 1000,
            (float) curl_getinfo($this->handle, CURLINFO_CONNECT_TIME) * 1000,
            (float) curl_getinfo($this->handle, CURLINFO_STARTTRANSFER_TIME) * 1000,
            (int) $running,
            $phases,
            $outcome,
            $later,
            $this->server->diagnostic(),
        );
    }

    public function finish(string|false $body, ?int $result = null): AuthenticationHttpResponse
    {
        $this->pump();
        if ($body === false || ($result ?? curl_errno($this->handle)) !== CURLE_OK) {
            throw new RuntimeException('Synthetic HTTP request failed: '.$this->diagnostic($result));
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
