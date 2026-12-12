<?php

namespace Tests\Feature;

use App\Exceptions\BusinessException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use LogicException;
use Modules\Identity\Actions\SeedIdentityCatalogueAction;
use Modules\Identity\Services\ActivitiesClassesActivation;
use Modules\Identity\Services\ActivitiesClassExceptionsActivation;
use Modules\Identity\Services\IdentityMutex;
use Tests\Support\ClassExceptionFixtureMigrations;

final class ClassExceptionsActivationTest extends IdentityDatabaseTestCase
{
    public function test_legacy_and_full_profiles_require_the_independent_marker_and_prior_chain(): void
    {
        app(SeedIdentityCatalogueAction::class)->execute();
        $activation = app(ActivitiesClassExceptionsActivation::class);
        $this->assertTrue(app(ActivitiesClassesActivation::class)->readyForRead());
        $this->assertFalse($activation->readyForRead());
        $this->refuse(fn () => $activation->requireReadyForRead());
        DB::transaction(function () use ($activation): void {
            app(IdentityMutex::class)->lock();
            $this->assertFalse($activation->completed());
            $this->refuse(fn () => $activation->assertPrerequisites());
        });

        $this->assertSame(0, Artisan::call('migrate', ['--force' => true, '--path' => ClassExceptionFixtureMigrations::EXCEPTIONS]), Artisan::output());
        $this->assertTrue(app(ActivitiesClassesActivation::class)->readyForRead());
        $this->assertFalse($activation->readyForRead());
        DB::transaction(function () use ($activation): void {
            app(IdentityMutex::class)->lock();
            $activation->assertPrerequisites();
            $this->assertFalse($activation->completed());
            $this->refuse(fn () => $activation->requireCompleted());
        });

        // A synthetic marker tests only schema/marker readiness, not grants.
        $this->insertMarker();
        $this->assertTrue($activation->readyForRead());
        DB::transaction(function () use ($activation): void {
            app(IdentityMutex::class)->lock();
            $this->assertTrue($activation->completed());
        });

        // Prior activation remains independently required; no cross-request cache.
        DB::table('identity_feature_provisions')->where('feature_key', ActivitiesClassesActivation::FEATURE_KEY)->delete();
        $this->refuse(fn () => $activation->readyForRead());
        DB::transaction(function () use ($activation): void {
            app(IdentityMutex::class)->lock();
            $this->refuse(fn () => $activation->completed());
        });
    }

    public function test_marker_on_legacy_or_partial_schema_fails_closed(): void
    {
        app(SeedIdentityCatalogueAction::class)->execute();
        $activation = app(ActivitiesClassExceptionsActivation::class);
        $this->insertMarker();
        $this->refuse(fn () => $activation->readyForRead());
        DB::transaction(function () use ($activation): void {
            app(IdentityMutex::class)->lock();
            $this->refuse(fn () => $activation->completed());
        });

        $this->assertSame(0, Artisan::call('migrate', ['--force' => true, '--path' => [ClassExceptionFixtureMigrations::EXCEPTIONS[0]]]), Artisan::output());
        $this->refuse(fn () => $activation->readyForRead());
        DB::transaction(function () use ($activation): void {
            app(IdentityMutex::class)->lock();
            $this->refuse(fn () => $activation->completed());
        });
    }

    public function test_locked_readiness_requires_a_caller_owned_transaction(): void
    {
        $this->expectException(LogicException::class);
        app(ActivitiesClassExceptionsActivation::class)->completed();
    }

    private function insertMarker(): void
    {
        DB::table('identity_feature_provisions')->insert([
            'feature_key' => ActivitiesClassExceptionsActivation::FEATURE_KEY,
            'completed_at' => now()->utc()->format('Y-m-d H:i:s'),
        ]);
    }

    private function refuse(callable $operation): void
    {
        try {
            $operation();
            $this->fail('Expected an incoherent or incomplete activation to fail closed.');
        } catch (BusinessException $failure) {
            $this->assertSame('IDENTITY_SEED_REQUIRED', $failure->errorCode);
        }
    }
}
