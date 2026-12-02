<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use LogicException;
use Modules\Activities\Services\ActivityMutation;
use Modules\Identity\Models\Role;
use Tests\Support\ActivityHttpFixtures;
use Tests\Support\AuthenticationBrowser;
use Tests\Support\AuthenticationHttpResponse;

class GroupsMutationBoundaryTest extends AuthenticationHttpTestCase
{
    use ActivityHttpFixtures;

    public function test_group_write_capabilities_and_real_transaction_outcomes(): void
    {
        $actor = $this->user('Groups.Boundary.Manager');
        $browser = $this->browser($this->server());
        $this->assertSame(200, $browser->login($actor->username)->status);
        $this->activityFixture('Synthetic boundary parent', [
            'supports_hourly' => false, 'hourly_rate' => null, 'supports_subscription' => true, 'monthly_price' => '100.00',
        ]);
        DB::beginTransaction();
        try {
            DB::table('roles')->where('name', 'manager')->where('guard_name', 'web')->lockForUpdate()->first();
            $start = microtime(true);
            $this->boundary($this->send($browser, 'store'), 503, 'rolled_back', 0);
            $this->assertGreaterThanOrEqual(4.5, microtime(true) - $start);
            $this->assertLessThan(20, microtime(true) - $start);
        } finally {
            DB::rollBack();
        }
        $this->assertSame(0, DB::table('activity_groups')->count());
        $this->boundary($this->send($browser, 'store', 'rollback'), 500, 'rolled_back', 1);
        $this->assertSame(0, DB::table('activity_groups')->count());
        $this->boundary($this->send($browser, 'store', 'deadlock-code'), 503, 'rolled_back', 1);
        $this->assertSame(0, DB::table('activity_groups')->count());

        $response = $this->send($browser, 'store');
        $this->boundary($response, 200, 'committed', 1);
        $this->assertOrder($response);
        $this->assertSame(10, (int) DB::table('activity_groups')->sole()->capacity);
        $this->boundary($this->send($browser, 'update', 'rollback'), 500, 'rolled_back', 1);
        $this->assertSame(10, (int) DB::table('activity_groups')->sole()->capacity);
        $response = $this->send($browser, 'update');
        $this->boundary($response, 200, 'committed', 1);
        $this->assertOrder($response, true);
        $this->assertSame(20, (int) DB::table('activity_groups')->sole()->capacity);
        $this->boundary($this->send($browser, 'delete', 'rollback'), 500, 'rolled_back', 1);
        $this->assertSame(1, DB::table('activity_groups')->count());
        $this->boundary($this->send($browser, 'delete'), 200, 'committed', 1);
        $this->assertSame(0, DB::table('activity_groups')->count());

        $response = $this->send($browser, 'store', 'ack');
        $this->boundary($response, 503, 'unknown', 1);
        $this->assertSame('1', $response->header('X-Test-Groups-Commits'));
        $this->assertSame(1, DB::table('activity_groups')->count());
    }

    public function test_live_grant_and_session_checked_before_groups_readiness_and_dml(): void
    {
        $this->user('Groups.Boundary.Founder');
        $staff = $this->user('Groups.Boundary.Staff', 'reception');
        $role = Role::findByName('reception', 'web');
        $browser = $this->browser($this->server());
        $this->assertSame(200, $browser->login($staff->username)->status);
        $this->activityFixture('Synthetic boundary parent', [
            'supports_hourly' => false, 'hourly_rate' => null, 'supports_subscription' => true, 'monthly_price' => '100.00',
        ]);
        $this->assertSame(403, $this->send($browser, 'store')->status);
        $role->givePermissionTo('activities.groups.store');
        $response = $this->send($browser, 'store', 'revoke');
        $this->boundary($response, 403, 'rolled_back', 0);
        $this->assertSame('0', $response->header('X-Test-Groups-Readiness'));
        $this->assertSame(200, $browser->me()->status);
        $role->fresh()->givePermissionTo('activities.groups.store');
        $this->assertSame(403, $this->send($browser, 'update')->status);
        $this->assertSame(403, $this->send($browser, 'delete')->status);

        DB::table('identity_feature_provisions')->where('feature_key', 'activities.groups.v1')->delete();
        $response = $this->send($browser, 'store');
        $this->boundary($response, 409, 'rolled_back', 0);
        $this->assertSame('IDENTITY_SEED_REQUIRED', $response->json()['errors']['code']);
        $this->assertGreaterThan(0, (int) $response->header('X-Test-Groups-Readiness'));
        $response = $this->send($browser, 'store', 'session');
        $this->boundary($response, 401, 'rolled_back', 0);
        $this->assertSame('0', $response->header('X-Test-Groups-Readiness'));
        $this->assertSame(0, DB::table('activity_groups')->count());
    }

    public function test_group_reads_and_deferred_capabilities_are_not_mutation_operations(): void
    {
        foreach (['activities.groups.index', 'activities.groups.show', 'activities.classes.synchronize', 'activities.groups.other'] as $key) {
            $called = false;
            try {
                app(ActivityMutation::class)->execute(request(), $key, static function () use (&$called): void {
                    $called = true;
                });
                $this->fail('Unsupported write capability was admitted.');
            } catch (LogicException $failure) {
                $this->assertSame('Unsupported Activity mutation capability.', $failure->getMessage());
            }
            $this->assertFalse($called);
            $this->assertSame(0, DB::transactionLevel());
        }
    }

    public function test_groups_coordinator_refuses_an_existing_outer_transaction(): void
    {
        DB::beginTransaction();
        try {
            $called = false;
            try {
                app(ActivityMutation::class)->execute(request(), 'activities.groups.store', static function () use (&$called): void {
                    $called = true;
                });
                $this->fail('Nested transaction was admitted.');
            } catch (LogicException $failure) {
                $this->assertSame('Identity access writes must own the outer transaction.', $failure->getMessage());
            }
            $this->assertFalse($called);
            $this->assertSame(1, DB::transactionLevel());
        } finally {
            DB::rollBack();
        }
        $this->assertSame(0, DB::transactionLevel());
    }

    private function send(AuthenticationBrowser $browser, string $operation, string $mode = 'write'): AuthenticationHttpResponse
    {
        return $browser->request('POST', '/api/v1/__fixture-groups-mutation/'.$operation, [], ['headers' => ['X-Identity-Test-Mode' => 'groups-boundary-'.$mode]]);
    }

    private function boundary(AuthenticationHttpResponse $response, int $status, string $outcome, int $calls): void
    {
        $this->assertSame($status, $response->status, $response->header('X-Test-Exception-Class') ?? '');
        $this->assertSame($outcome, $response->header('X-Test-Activity-Outcome'));
        $this->assertSame((string) $calls, $response->header('X-Test-Groups-Calls'));
        if ($outcome !== 'unknown') {
            $this->assertSame('9', $response->header('X-Test-Groups-Wait'));
        }
        if ($status >= 400) {
            $this->assertFalse($response->json()['success']);
            $this->assertArrayNotHasKey('data', $response->json());
        }
    }

    private function assertOrder(AuthenticationHttpResponse $response, bool $existing = false): void
    {
        $order = explode(',', $response->header('X-Test-Groups-Order') ?? '');
        $expected = ['roles', 'users', 'sessions', 'identity_feature_provisions', 'activities'];
        if ($existing) {
            $expected[] = 'activity_groups';
        }
        $last = -1;
        foreach ($expected as $table) {
            $position = array_search($table, $order, true);
            $this->assertIsInt($position);
            $this->assertGreaterThan($last, $position);
            $last = $position;
        }
    }
}
