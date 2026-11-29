<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use Tests\Support\AuthenticationHttpResponse;
use Tests\Support\AuthenticationRaceHarness;
use Tests\Support\AvatarFixtures;
use Tests\Support\FamilyHttpFixtures;

class FamilyFaultHttpTest extends AuthenticationHttpTestCase
{
    use AuthenticationRaceHarness, FamilyHttpFixtures;

    public function test_real_dml_failures_and_unrelated_check_rollback_both_records(): void
    {
        $actor = $this->user('Family.Fault.Manager');
        $browser = $this->browser($this->server());
        $this->assertSame(200, $browser->login($actor->username)->status);
        $fields = ['name' => 'Synthetic child', 'gender' => '1', 'guardian[name]' => 'Synthetic guardian', 'guardian[phone]' => '01000000001'];
        $before = $this->familySnapshot();
        foreach (['family-real-fault-guardian', 'family-real-fault-child', 'family-real-fault-check'] as $mode) {
            $response = $browser->request('POST', '/api/v1/children', options: $this->familyUpload($fields, AvatarFixtures::image('png'), $mode));
            $this->familyFailure($response, 500, 'rolled_back');
            if ($mode === 'family-real-fault-check') {
                $this->assertSame('3819', $response->header('X-Test-Family-MySQL-Code'));
                $this->assertSame('1', $response->header('X-Test-Family-MySQL-Count'));
            }
            $this->assertSame($before, $this->familySnapshot());
            $this->assertSame([], glob($this->barrierDir.'/child-photos/*') ?: []);
        }
        $this->assertSame(200, $browser->me()->status);
    }

    public function test_actual_timeout_failed_restore_and_native_deadlock_are_not_retried(): void
    {
        $actor = $this->user('Family.Fault.Lock');
        $browser = $this->browser($this->server());
        $external = $this->browser($this->server());
        $this->assertSame(200, $browser->login($actor->username)->status);
        $target = $this->familyChild($this->familyGuardian('01000000001'));
        $path = '/api/v1/children/'.$target;
        $before = $this->familySnapshot();
        DB::beginTransaction();
        try {
            DB::table('roles')->where('name', 'manager')->where('guard_name', 'web')->lockForUpdate()->first(['id']);
            $start = microtime(true);
            $response = $browser->request('PUT', $path, ['name' => 'Timed out', 'gender' => 1], $this->familyMode('family-real-timeout-restore'));
            $this->assertGreaterThanOrEqual(4.5, microtime(true) - $start);
            $this->assertLessThan(20, microtime(true) - $start);
            $this->familyFailure($response, 503, 'rolled_back');
            $this->assertSame('1205', $response->header('X-Test-Family-MySQL-Code'));
            $this->assertSame('1', $response->header('X-Test-Family-MySQL-Count'));
            $this->assertSame('1', $response->header('X-Test-Family-Restore-Warning'));
            $this->assertSame('0', $response->header('X-Test-Family-Writes'));
        } finally {
            DB::rollBack();
        }
        $this->assertSame($before, $this->familySnapshot());
        [$first, $second] = $this->race(
            $external->prepare('POST', '/api/v1/__fixture-roles-deadlock/'.$actor->id, options: $this->familyMode('hold-roles-deadlock', 'first')),
            $browser->prepare('PUT', $path, ['name' => 'Deadlocked', 'gender' => 1], $this->familyMode('family-real-observe', 'second')),
            'users',
        );
        $this->assertSame(201, $first->status);
        $this->familyFailure($second, 503, 'rolled_back');
        $this->assertSame('1213', $second->header('X-Test-Family-MySQL-Code'));
        $this->assertSame('1', $second->header('X-Test-Family-MySQL-Count'));
        $this->assertSame('0', $second->header('X-Test-Family-Writes'));
        $this->assertSame($before, $this->familySnapshot());
        $this->assertSame(100, DB::table('identity_login_throttles')->where('scope', 250)->count());
    }

    public function test_uncertain_commit_session_fault_and_reference_cleanup_preserve_real_state(): void
    {
        $actor = $this->user('Family.Fault.Files');
        $browser = $this->browser($this->server());
        $this->assertSame(200, $browser->login($actor->username)->status);
        $g = $this->familyGuardian('01000000001');
        $target = $this->familyChild($g);
        $path = '/api/v1/children/'.$target;
        $fields = ['_method' => 'PUT', 'name' => 'Child', 'gender' => '1'];
        $root = $this->barrierDir.'/child-photos/';
        $this->familyCommitted($browser->request('POST', $path, options: $this->familyUpload($fields, AvatarFixtures::image('png'))));
        $old = DB::table('children')->value('photo_path');
        $uncertain = $browser->request('POST', $path, options: $this->familyUpload($fields, AvatarFixtures::image('png', 16), 'family-real-commit-ack'));
        $this->familyFailure($uncertain, 503, 'unknown');
        $this->assertSame('1', $uncertain->header('X-Test-Actual-Commit-Count'));
        $this->assertSame('1', $uncertain->header('X-Test-Family-Writes'));
        $current = DB::table('children')->value('photo_path');
        $this->assertNotSame($old, $current);
        $this->assertFileExists($root.$old);
        $this->assertFileExists($root.$current);
        $sessionFault = $browser->request('PUT', $path, ['name' => 'Committed despite session failure', 'gender' => 1], $this->familyMode('family-real-fault-session'));
        $this->familyFailure($sessionFault, 500, 'committed');
        $this->assertSame('Committed despite session failure', DB::table('children')->value('name'));
        $this->assertSame($current, DB::table('children')->value('photo_path'));
        $this->assertSame(200, $browser->me()->status);
        foreach (['family-real-fault-reference', 'family-real-fault-cleanup'] as $mode) {
            $response = $browser->request('PUT', $path, ['name' => 'Child', 'gender' => 1, 'removePhoto' => true], $this->familyMode($mode));
            $this->familyCommitted($response);
            $this->assertSame('1', $response->header('X-Test-Family-Cleanup-Warning'));
            $this->assertNull(DB::table('children')->value('photo_path'));
            $this->assertFileExists($root.$current);
            $this->familyCommitted($browser->request('POST', $path, options: $this->familyUpload($fields, AvatarFixtures::image('png'))));
            $current = DB::table('children')->value('photo_path');
        }
        $this->familyCommitted($browser->request('DELETE', $path));
        $this->assertFileDoesNotExist($root.$current);
        $this->assertSame(0, DB::table('children')->count());
        $this->assertSame(1, DB::table('guardians')->count());
    }

    private function familyFailure(AuthenticationHttpResponse $response, int $status, string $outcome): void
    {
        $this->assertSame($status, $response->status, $response->header('X-Test-Exception-Class') ?? '');
        $this->assertSame(['success' => false, 'message' => __($status === 503 ? 'api.errors.unavailable' : 'api.errors.internal'), 'errors' => []], $response->json());
        $this->assertSame($outcome, $response->header('X-Test-Family-Outcome'));
        $this->assertSame('1', $response->header('X-Test-Family-Outcome-Reported'));
        $this->assertSame('1', $response->header('X-Test-Redacted'));
        $this->assertSame('0', $response->header('X-Test-Family-Sensitive-Query-Visible'));
    }
}
