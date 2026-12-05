<?php

namespace Tests\Support;

use CurlMultiHandle;
use Illuminate\Support\Facades\DB;

// Shared existing deterministic HTTP barrier helper. The full Users race
// matrix and extra fault hooks remain separate later tasks.
trait AuthenticationRaceHarness
{
    /**
     * Separate PHP HTTP servers/real MySQL connections. First holds a precise
     * native SQL boundary; second is observed waiting on SQL, or completes
     * before release for deliberately noncontended stale-read/save races.
     */
    private function race(AuthenticationPendingRequest $a, AuthenticationPendingRequest $b, ?string $contested, string $case = 'native race', ?callable $whileHeld = null): array
    {
        $multi = curl_multi_init();
        $done = [];
        $prefix = $this->barrierDir.DIRECTORY_SEPARATOR;
        // Each interleaving owns fresh barrier names even in a matrix test.
        foreach (['first.ready', 'first.held', 'first.release', 'second.ready'] as $name) {
            if (is_file($prefix.$name)) {
                unlink($prefix.$name);
            }
        }
        $secondAdded = false;

        try {
            $this->assertSame(CURLM_OK, curl_multi_add_handle($multi, $a->handle));
            $this->await($multi, $done, fn () => is_file($prefix.'first.held'), $case.': first request did not reach barrier.', pending: [$a], mustStayPending: [$a]);
            if ($whileHeld !== null) {
                $whileHeld();
            }
            $this->assertSame(CURLM_OK, curl_multi_add_handle($multi, $b->handle));
            $secondAdded = true;
            $this->await($multi, $done, fn () => is_file($prefix.'second.ready'), $case.': second independent server did not start.', pending: [$a, $b], mustStayPending: [$a]);
            $firstId = json_decode(file_get_contents($prefix.'first.ready'), true)['connection_id'];
            $secondId = json_decode(file_get_contents($prefix.'second.ready'), true)['connection_id'];
            $this->assertNotSame($firstId, $secondId);
            $parentId = (int) DB::selectOne('SELECT CONNECTION_ID() AS id')->id;
            $this->assertNotSame($parentId, $secondId);
            $this->assertNotSame($parentId, $firstId);
            if ($contested !== null) {
                $this->await($multi, $done, function () use ($secondId, $contested): bool {
                    foreach (DB::select('SHOW FULL PROCESSLIST') as $entry) {
                        $row = array_change_key_case((array) $entry);
                        if ((int) $row['id'] !== $secondId || ! in_array($row['command'], ['Query', 'Execute'], true)) {
                            continue;
                        }
                        $sql = strtolower(str_replace(chr(96), '', (string) $row['info']));
                        $match = match ($contested) {
                            'manager' => str_contains($sql, 'from roles') && str_contains($sql, 'for update'),
                            'throttle' => str_contains($sql, 'identity_login_throttles') && (str_starts_with($sql, 'insert') || str_contains($sql, 'for update')),
                            'session' => str_contains($sql, 'from sessions') && str_contains($sql, 'for update'),
                            'users' => str_contains($sql, 'from users') && str_contains($sql, 'for update'),
                            'fk' => str_starts_with($sql, 'insert into fixture_user_links'),
                            'cleanup' => str_contains($sql, 'identity_login_throttles') && str_contains($sql, 'for update'),
                        };
                        if ($match) {
                            return true;
                        }
                    }

                    return false;
                }, $case.': second MySQL connection was not observed on the contested query.', 4, [$a, $b], [$a, $b]);
                $this->assertArrayNotHasKey(spl_object_id($b->handle), $done);
            } else {
                $this->await($multi, $done, function () use (&$done, $b): bool {
                    return isset($done[spl_object_id($b->handle)]);
                }, $case.': second request did not commit while first was held.', pending: [$a, $b], mustStayPending: [$a]);
            }
            $this->assertArrayNotHasKey(spl_object_id($a->handle), $done);
            file_put_contents($prefix.'first.release', 'release');
            $this->await($multi, $done, function () use (&$done, $a, $b): bool {
                return isset($done[spl_object_id($a->handle)], $done[spl_object_id($b->handle)]);
            }, $case.': requests did not finish after release.', pending: [$a, $b]);
            $this->assertSame(CURLE_OK, $done[spl_object_id($a->handle)]);
            $this->assertSame(CURLE_OK, $done[spl_object_id($b->handle)]);

            return [$a->finish(curl_multi_getcontent($a->handle), $done[spl_object_id($a->handle)]), $b->finish(curl_multi_getcontent($b->handle), $done[spl_object_id($b->handle)])];
        } finally {
            file_put_contents($prefix.'first.release', 'release');
            curl_multi_remove_handle($multi, $a->handle);
            if ($secondAdded) {
                curl_multi_remove_handle($multi, $b->handle);
            }
            curl_multi_close($multi);
        }
    }

    /**
     * @param  list<AuthenticationPendingRequest>  $pending
     * @param  list<AuthenticationPendingRequest>  $mustStayPending
     */
    private function await(CurlMultiHandle $multi, array &$done, callable $condition, string $failure, int $timeout = 7, array $pending = [], array $mustStayPending = []): void
    {
        $deadline = microtime(true) + $timeout;
        do {
            do {
                $status = curl_multi_exec($multi, $running);
            } while ($status === CURLM_CALL_MULTI_PERFORM);
            foreach ($pending as $request) {
                $request->pump();
            }
            $this->assertSame(CURLM_OK, $status, $failure);
            while ($message = curl_multi_info_read($multi)) {
                if ($message['msg'] === CURLMSG_DONE) {
                    $done[spl_object_id($message['handle'])] = $message['result'];
                }
            }
            // A completed transfer cannot subsequently reach a native
            // barrier. Fail with its actual outcome instead of timing out
            // generically. No retry, and the lock proof remains mandatory.
            foreach ($pending as $request) {
                $id = spl_object_id($request->handle);
                if (isset($done[$id]) && $done[$id] !== CURLE_OK) {
                    $this->fail($failure.' Transport error: '.$request->diagnostic($done[$id]));
                }
            }
            foreach ($mustStayPending as $request) {
                $id = spl_object_id($request->handle);
                if (isset($done[$id])) {
                    $this->fail($failure.' Completed prematurely: '.$request->diagnostic($done[$id]));
                }
            }
            clearstatcache();
            if ($condition()) {
                return;
            }
            usleep(20000);
        } while (microtime(true) < $deadline);

        $diagnostics = array_map(static fn (AuthenticationPendingRequest $request): string => $request->diagnostic($done[spl_object_id($request->handle)] ?? null), $pending);
        $this->fail($failure.' '.implode(' | ', $diagnostics));
    }
}
