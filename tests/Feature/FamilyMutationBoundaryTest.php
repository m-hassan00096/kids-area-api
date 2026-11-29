<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use Modules\Identity\Models\Permission;
use Modules\Identity\Models\Role;
use Tests\Support\AuthenticationBrowser;
use Tests\Support\AuthenticationHttpResponse;

class FamilyMutationBoundaryTest extends AuthenticationHttpTestCase
{
    public function test_guardian_resolution_duplicate_and_atomic_rollback(): void
    {
        $actor = $this->user('Family.Mutation.Manager');
        $browser = $this->browser($this->server());
        $this->assertSame(200, $browser->login($actor->username)->status);
        $new = ['name' => 'Child', 'gender' => 1, 'guardian' => ['name' => 'Guardian', 'phone' => '01000000001']];
        $this->boundary($this->store($browser, $new, 'family-rollback'), 500, 'rolled_back', 1);
        $this->assertSame(0, DB::table('guardians')->count());
        $this->assertSame(0, DB::table('children')->count());
        $this->boundary($this->store($browser, $new), 200, 'committed', 1);
        $guardian = DB::table('guardians')->sole();
        $this->assertSame(1, (int) $guardian->is_active);
        $before = (array) $guardian;
        $duplicate = $this->store($browser, $new);
        $this->boundary($duplicate, 409, 'rolled_back', 1);
        $this->assertSame('GUARDIAN_PHONE_ALREADY_EXISTS', $duplicate->json()['errors']['code']);
        $existing = ['name' => 'Child', 'gender' => 2, 'guardianId' => (int) $guardian->id];
        $duplicate = $this->store($browser, $existing);
        $this->boundary($duplicate, 409, 'rolled_back', 1);
        $this->assertSame('CHILD_NAME_ALREADY_EXISTS', $duplicate->json()['errors']['code']);
        $this->assertSame($before, (array) DB::table('guardians')->sole());
        $this->boundary($this->store($browser, array_replace($existing, ['name' => 'Sibling'])), 200, 'committed', 1);
        $this->assertSame(2, DB::table('children')->count());

        DB::table('guardians')->where('id', $guardian->id)->update(['is_active' => 0]);
        $inactive = $this->store($browser, array_replace($existing, ['name' => 'Third']));
        $this->boundary($inactive, 409, 'rolled_back', 1);
        $this->assertSame('GUARDIAN_INACTIVE', $inactive->json()['errors']['code']);
        $inactiveDuplicate = $this->store($browser, $new);
        $this->boundary($inactiveDuplicate, 409, 'rolled_back', 1);
        $this->assertSame('GUARDIAN_PHONE_ALREADY_EXISTS', $inactiveDuplicate->json()['errors']['code']);
        $this->boundary($this->store($browser, array_replace($existing, ['guardianId' => PHP_INT_MAX])), 404, 'rolled_back', 1);
        $this->assertSame(1, DB::table('guardians')->count());
        $this->assertSame(2, DB::table('children')->count());
    }

    public function test_real_timeout_native_deadlock_code_and_lost_commit_ack_are_not_replayed(): void
    {
        $actor = $this->user('Family.Mutation.Fault');
        $browser = $this->browser($this->server());
        $this->assertSame(200, $browser->login($actor->username)->status);
        $new = ['name' => 'Child', 'gender' => 1, 'guardian' => ['name' => 'Guardian', 'phone' => '01000000001']];
        DB::beginTransaction();
        try {
            DB::table('roles')->where('name', 'manager')->where('guard_name', 'web')->lockForUpdate()->first();
            $start = microtime(true);
            $this->boundary($this->store($browser, $new), 503, 'rolled_back', 0);
            $this->assertGreaterThanOrEqual(4.5, microtime(true) - $start);
            $this->assertLessThan(20, microtime(true) - $start);
        } finally {
            DB::rollBack();
        }
        $this->assertSame(0, DB::table('guardians')->count());
        $this->boundary($this->store($browser, $new, 'family-deadlock-code'), 503, 'rolled_back', 1);
        $this->assertSame(0, DB::table('guardians')->count());
        $this->assertSame(0, DB::table('children')->count());
        $response = $this->store($browser, $new, 'family-ack');
        $this->boundary($response, 503, 'unknown', 1);
        $this->assertSame('1', $response->header('X-Test-Family-Commits'));
        $this->assertSame(1, DB::table('guardians')->count());
        $this->assertSame(1, DB::table('children')->count());
    }

    public function test_live_permission_and_session_checks_precede_guardian_writes(): void
    {
        $actor = $this->user('Family.Mutation.Revoked', 'reception');
        $browser = $this->browser($this->server());
        $this->assertSame(200, $browser->login($actor->username)->status);
        $data = ['name' => 'Child', 'gender' => 1, 'guardian' => ['name' => 'Guardian', 'phone' => '01000000001']];
        $this->boundary($this->store($browser, $data, 'family-revoke'), 403, 'rolled_back', 0);
        $this->assertSame(200, $browser->me()->status);
        Role::findByName('reception', 'web')->givePermissionTo(Permission::findByName('people.children.store', 'web'));
        $this->boundary($this->store($browser, $data, 'family-session'), 401, 'rolled_back', 0);
        $this->assertSame(0, DB::table('guardians')->count());
        $this->assertSame(0, DB::table('children')->count());
    }

    private function store(AuthenticationBrowser $browser, array $fields, string $mode = 'family-write'): AuthenticationHttpResponse
    {
        return $browser->request('POST', '/api/v1/children', $fields, ['headers' => ['X-Identity-Test-Mode' => $mode]]);
    }

    private function boundary(AuthenticationHttpResponse $response, int $status, string $outcome, int $calls): void
    {
        $this->assertSame($status, $response->status, $response->header('X-Test-Exception-Class') ?? '');
        $this->assertSame($outcome, $response->header('X-Test-Family-Outcome'));
        $this->assertSame((string) $calls, $response->header('X-Test-Family-Calls'));
        if ($outcome !== 'unknown') {
            $this->assertSame('9', $response->header('X-Test-Family-Wait'));
        }
        if ($status >= 400) {
            $this->assertFalse($response->json()['success']);
            $this->assertArrayNotHasKey('data', $response->json());
        }
    }
}
