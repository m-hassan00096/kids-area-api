<?php

namespace Tests\Feature;

use App\Exceptions\BusinessException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Modules\Identity\Actions\BootstrapManagerAction;
use Modules\Identity\Actions\SeedIdentityCatalogueAction;
use Modules\Identity\Services\ActivitiesClassesActivation;
use Modules\Identity\Services\ActivitiesClassSchemaProfile;
use Modules\Identity\Services\ActivitiesGroupsActivation;
use Modules\Identity\Services\IdentityMutex;
use Modules\Identity\Support\PermissionCatalogue;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\ClassExceptionFixtureMigrations;

class ClassExceptionsSchemaProfileTest extends IdentityDatabaseTestCase
{
    public function test_partial_forward_stages_fail_closed_and_complete_profiles_preserve_prior_readiness(): void
    {
        app(SeedIdentityCatalogueAction::class)->execute();
        $this->assertReady(ActivitiesClassSchemaProfile::LEGACY);
        $this->assertSame(21, DB::table('migrations')->count());
        $this->assertSame(0, DB::table('identity_feature_provisions')->where('feature_key', ActivitiesClassSchemaProfile::EXCEPTION_FEATURE_KEY)->count());

        foreach (ClassExceptionFixtureMigrations::EXCEPTIONS as $index => $path) {
            $this->assertSame(0, Artisan::call('migrate', ['--force' => true, '--path' => [$path]]), Artisan::output());
            $this->assertSame(22 + $index, DB::table('migrations')->count());
            if ($index < 3) {
                $this->assertBlocked();
            }
        }

        $this->assertReady(ActivitiesClassSchemaProfile::FULL);
        $this->assertSame(0, DB::table('identity_feature_provisions')->where('feature_key', ActivitiesClassSchemaProfile::EXCEPTION_FEATURE_KEY)->count());
        // A synthetic marker exercises only the schema requirement. Real
        // F04 provisioning and authority are separate, not yet implemented.
        DB::table('identity_feature_provisions')->insert(['feature_key' => ActivitiesClassSchemaProfile::EXCEPTION_FEATURE_KEY, 'completed_at' => now()]);
        $this->assertReady(ActivitiesClassSchemaProfile::FULL);
        $checks = DB::select("SELECT CONSTRAINT_NAME AS name, CHECK_CLAUSE AS clause FROM information_schema.CHECK_CONSTRAINTS WHERE CONSTRAINT_SCHEMA=DATABASE() AND LEFT(CONSTRAINT_NAME, 6) IN ('chk_ag', 'chk_ac') ORDER BY CONSTRAINT_NAME");
        fwrite(STDOUT, 'F04_PROFILE_CHECK_CLAUSES '.json_encode($checks, JSON_THROW_ON_ERROR).PHP_EOL);
        fwrite(STDOUT, 'F04_SCHEMA_PROFILE '.json_encode(['legacy21' => true, 'partialStagesRejected' => 3, 'full25BeforeMarker' => true, 'full25WithSyntheticMarker' => true], JSON_THROW_ON_ERROR).PHP_EOL);
    }

    public function test_full_schema_preserves_prior_bootstrap_and_readiness_without_exception_marker(): void
    {
        app(SeedIdentityCatalogueAction::class)->execute();
        $this->assertReady(ActivitiesClassSchemaProfile::LEGACY);
        $founder = app(BootstrapManagerAction::class)->execute([
            'name' => 'Synthetic founder',
            'username' => 'Founder.F04.Profile',
            'email' => null,
            'phone' => null,
            'password' => 'synthetic-founder-password',
            'password_confirmation' => 'synthetic-founder-password',
        ]);
        $this->assertSame(1, (int) $founder->id);
        $this->assertSame(0, Artisan::call('migrate', ['--force' => true, '--path' => ClassExceptionFixtureMigrations::EXCEPTIONS]), Artisan::output());
        app(SeedIdentityCatalogueAction::class)->execute();
        $this->assertReady(ActivitiesClassSchemaProfile::FULL);
        $this->assertCount(52, PermissionCatalogue::keys(includeClassExceptions: false));
        $this->assertCount(56, PermissionCatalogue::keys(includeClassExceptions: true));
        $this->assertSame(56, DB::table('permissions')->count());
        $this->assertEqualsCanonicalizing(PermissionCatalogue::keys(includeClassExceptions: false), $founder->fresh()->getAllPermissions()->pluck('name')->all());
        $this->assertSame(0, DB::table('identity_feature_provisions')->where('feature_key', ActivitiesClassSchemaProfile::EXCEPTION_FEATURE_KEY)->count());
        foreach (ClassExceptionFixtureMigrations::EXCEPTION_TABLES as $table) {
            $this->assertSame(0, DB::table($table)->count());
        }
    }

    public function test_legacy_same_name_check_with_wrong_predicate_fails_closed(): void
    {
        app(SeedIdentityCatalogueAction::class)->execute();
        $this->assertReady(ActivitiesClassSchemaProfile::LEGACY);
        // Only the reviewed disposable fixture; preserve the name and enforcement.
        DB::statement('ALTER TABLE activity_groups DROP CHECK chk_ag_capacity, ADD CONSTRAINT chk_ag_capacity CHECK (capacity IS NULL OR capacity>=0)');
        $this->assertBlocked();
    }

    public function test_legacy_schema_rejects_unapproved_column(): void
    {
        app(SeedIdentityCatalogueAction::class)->execute();
        $this->assertReady(ActivitiesClassSchemaProfile::LEGACY);
        DB::statement('ALTER TABLE activity_classes ADD COLUMN fixture_unapproved_column BIGINT UNSIGNED NULL');
        $this->assertBlocked();
    }

    public function test_exception_marker_without_full_schema_fails_closed(): void
    {
        app(SeedIdentityCatalogueAction::class)->execute();
        $this->assertReady(ActivitiesClassSchemaProfile::LEGACY);
        DB::table('identity_feature_provisions')->insert(['feature_key' => ActivitiesClassSchemaProfile::EXCEPTION_FEATURE_KEY, 'completed_at' => now()]);
        $this->assertBlocked();
    }

    #[DataProvider('wrongProfiles')]
    public function test_full_profile_rejects_metadata_mismatch_without_cached_readiness(string $problem): void
    {
        app(SeedIdentityCatalogueAction::class)->execute();
        $this->assertSame(0, Artisan::call('migrate', ['--force' => true, '--path' => ClassExceptionFixtureMigrations::EXCEPTIONS]), Artisan::output());
        $this->assertReady(ActivitiesClassSchemaProfile::FULL);
        // These are synthetic schema mismatch probes on the already guarded
        // disposable database. No production schema or migration edits.
        match ($problem) {
            'wrong-default' => DB::statement('ALTER TABLE activity_classes ALTER COLUMN revision SET DEFAULT 2'),
            'extra-index' => DB::statement('ALTER TABLE activity_class_command_receipts ADD INDEX ix_fixture_extra (context_id)'),
            'invisible-index' => DB::statement('ALTER TABLE activity_classes ALTER INDEX ix_ac_start_status INVISIBLE'),
            'unenforced-check' => DB::statement('ALTER TABLE activity_class_changes ALTER CHECK chk_acc_reason NOT ENFORCED'),
            'wrong-check-predicate' => DB::statement('ALTER TABLE activity_classes DROP CHECK chk_ac_revision, ADD CONSTRAINT chk_ac_revision CHECK (revision BETWEEN 0 AND 9007199254740991)'),
            'unexpected-fk' => DB::statement('ALTER TABLE activity_class_command_receipts ADD CONSTRAINT fk_fixture_receipt_actor FOREIGN KEY (actor_user_id) REFERENCES users(id) ON DELETE CASCADE'),
            'unknown-record' => DB::table('migrations')->insert(['migration' => '2026_12_09_000026_fixture_unknown', 'batch' => 99]),
            'wrong-record' => DB::table('migrations')->where('migration', ActivitiesClassSchemaProfile::EXCEPTION_MIGRATIONS[3])->update(['migration' => '2026_12_09_000025_fixture_mismatch']),
        };
        $this->assertBlocked();
    }

    public static function wrongProfiles(): array
    {
        return array_map(static fn (string $problem): array => [$problem], ['wrong-default', 'extra-index', 'invisible-index', 'unenforced-check', 'wrong-check-predicate', 'unexpected-fk', 'unknown-record', 'wrong-record']);
    }

    private function assertReady(string $expected): void
    {
        $this->assertSame($expected, app(ActivitiesClassSchemaProfile::class)->detect(locked: false));
        $this->assertTrue(app(ActivitiesGroupsActivation::class)->readyForRead());
        $this->assertTrue(app(ActivitiesClassesActivation::class)->readyForRead());
        DB::transaction(function () use ($expected): void {
            app(IdentityMutex::class)->lock();
            $this->assertSame($expected, app(ActivitiesGroupsActivation::class)->schemaProfileForDependencies());
            $this->assertTrue(app(ActivitiesClassesActivation::class)->completed());
        });
    }

    private function assertBlocked(): void
    {
        $this->refuse(fn () => app(ActivitiesClassSchemaProfile::class)->detect(locked: false));
        $this->refuse(fn () => app(ActivitiesGroupsActivation::class)->readyForRead());
        $this->refuse(fn () => app(ActivitiesClassesActivation::class)->readyForRead());
        DB::transaction(function (): void {
            app(IdentityMutex::class)->lock();
            $this->refuse(fn () => app(ActivitiesGroupsActivation::class)->schemaForDependencies());
            $this->refuse(fn () => app(ActivitiesClassesActivation::class)->completed());
        });
    }

    private function refuse(callable $operation): void
    {
        try {
            $operation();
            $this->fail('Expected the mismatched schema to fail closed.');
        } catch (BusinessException $failure) {
            $this->assertSame('IDENTITY_SEED_REQUIRED', $failure->errorCode);
        }
    }
}
