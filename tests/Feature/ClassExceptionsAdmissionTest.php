<?php

namespace Tests\Feature;

use App\Exceptions\BusinessException;
use App\Http\Middleware\ProtectSensitiveQueries;
use App\Http\Middleware\RequestId;
use App\Support\ApiErrors;
use Illuminate\Http\Request;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Modules\Activities\Http\Middleware\RequireActivityClassExceptionsCapability;
use Modules\Activities\Support\ActivityPermissions;
use Modules\Identity\Actions\SeedIdentityCatalogueAction;
use Modules\Identity\Services\ActivitiesClassExceptionsActivation;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Tests\Support\ClassExceptionFixtureMigrations;

final class ClassExceptionsAdmissionTest extends IdentityDatabaseTestCase
{
    private const URL = '/api/v1/activity-classes';

    protected function fixtureMigrationPaths(): array
    {
        return ClassExceptionFixtureMigrations::full();
    }

    public function test_independent_capability_and_real_post_precede_readiness_and_target_lookup(): void
    {
        $keys = ActivityPermissions::exceptionKeys();
        $db = DB::connection();
        $db->enableQueryLog();
        $db->flushQueryLog();

        try {
            foreach ($keys as $required) {
                $this->reject($this->request($required, null, 'invalid'), $required, 403);
                $this->reject($this->request($required, ActivityPermissions::classKeys(), 'invalid', role: 'manager'), $required, 403);
                foreach (array_diff($keys, [$required]) as $other) {
                    $this->reject($this->request($required, [$other], 'invalid'), $required, 403);
                }
                $this->reject($this->request($required, [$required], 'invalid', 'GET'), $required, 422);
                $this->reject($this->request($required, [$required], 'invalid', server: ['HTTP_X_HTTP_METHOD_OVERRIDE' => 'POST']), $required, 422);
                $this->reject($this->request($required, [$required], 'invalid', server: ['HTTP_X_HTTP_METHOD_OVERRIDE' => 'PATCH']), $required, 422);
            }
            foreach ([...ActivityPermissions::classKeys(), 'activities.classes.unknown'] as $wrong) {
                $this->reject($this->request($wrong, [$wrong, ...$keys], '1'), $wrong, 403);
            }
            $this->assertSame([], $db->getQueryLog(), 'Denied admission must not read activation, targets or receipts.');
        } finally {
            $db->disableQueryLog();
            $db->flushQueryLog();
        }

        // Even an invalid target must not bypass missing independent activation.
        $required = 'activities.classes.cancel';
        try {
            $this->admit($this->request($required, [$required], 'invalid'), $required);
            $this->fail('Missing F04 marker must fail closed.');
        } catch (BusinessException $failure) {
            $this->assertSame('IDENTITY_SEED_REQUIRED', $failure->errorCode);
            $this->assertSame(409, $failure->httpStatus);
        }
    }

    public function test_ready_admission_passes_only_canonical_scalars_without_domain_queries(): void
    {
        app(SeedIdentityCatalogueAction::class)->execute();
        $db = DB::connection();
        $db->enableQueryLog();
        $db->flushQueryLog();

        try {
            foreach (ActivityPermissions::exceptionKeys() as $required) {
                if ($required === 'activities.classes.store_exceptional') {
                    $request = $this->request($required, [$required], null);
                    $this->assertSame(204, $this->admit($request, $required)->getStatusCode());
                    $this->assertFalse($request->attributes->has('activity_classes_target_id'));

                    continue;
                }

                foreach ([null, 1, '0', '01', '-1', '+1', '1.0', '1e1', '1 ', '1,2', PHP_INT_MAX.'0'] as $invalid) {
                    $request = $this->request($required, [$required], $invalid);
                    $this->reject($request, $required, 404);
                    $this->assertFalse($request->attributes->has('activity_classes_target_id'));
                }
                $queries = null;
                foreach (['1', (string) PHP_INT_MAX] as $valid) {
                    $db->flushQueryLog();
                    $request = $this->request($required, [$required], $valid);
                    $this->assertSame(204, $this->admit($request, $required)->getStatusCode());
                    $this->assertSame((int) $valid, $request->attributes->get('activity_classes_target_id'));
                    $current = array_map(static fn (array $entry): array => [$entry['query'], $entry['bindings']], $db->getQueryLog());
                    $this->assertNotEmpty($current);
                    foreach ($current as [$sql]) {
                        $this->assertDoesNotMatchRegularExpression('/\b(?:from|join|into|update)\s+[\x60"]?(?:activity_classes|activity_class_trainers|activity_class_changes|activity_class_change_trainers|activity_class_command_receipts|activity_groups)\b/i', $sql);
                    }
                    if ($queries !== null) {
                        $this->assertSame($queries, $current, 'Scalar identity must not change readiness queries.');
                    }
                    $queries = $current;
                }
            }
        } finally {
            $db->disableQueryLog();
            $db->flushQueryLog();
        }

        // Readiness is not cached after one successful admission.
        DB::table('identity_feature_provisions')->where('feature_key', ActivitiesClassExceptionsActivation::FEATURE_KEY)->delete();
        $required = 'activities.classes.reschedule';
        try {
            $this->admit($this->request($required, [$required], '1'), $required);
            $this->fail('Removed marker must fail closed.');
        } catch (BusinessException $failure) {
            $this->assertSame('IDENTITY_SEED_REQUIRED', $failure->errorCode);
        }
    }

    public function test_four_command_paths_keep_private_queries_and_errors_redacted(): void
    {
        $db = DB::connection();
        $dispatcher = $db->getEventDispatcher();
        $this->assertNotNull($dispatcher);
        $db->enableQueryLog();
        $db->flushQueryLog();
        $middleware = app(ProtectSensitiveQueries::class);
        $private = 'synthetic-private-reason-and-hash';

        try {
            foreach (['/exceptional', '/1/reschedule', '/1/substitute', '/1/cancel'] as $suffix) {
                $request = Request::create(self::URL.$suffix, 'POST');
                $response = $middleware->handle($request, function () use ($db, $private): Response {
                    $this->assertFalse($db->logging());
                    $this->assertNull($db->getEventDispatcher());
                    $this->assertSame($private, $db->selectOne('SELECT ? AS private_value', [$private])->private_value);

                    return new Response('', 204);
                });
                $this->assertStringContainsString('private', $response->headers->get('Cache-Control'));
                $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
                $this->assertTrue($db->logging());
                $this->assertSame($dispatcher, $db->getEventDispatcher());
                $this->assertSame([], $db->getQueryLog());
            }

            $request = Request::create(self::URL.'/1/cancel', 'POST');
            $this->app->instance('request', $request);
            $id = RequestId::id($request);
            $failure = new RuntimeException($private.' SELECT private_bindings');
            // Observe the actual Laravel logger without requiring Mockery.
            $errors = [];
            Log::listen(static function (MessageLogged $event) use (&$errors): void {
                if ($event->level === 'error') {
                    $errors[] = ['message' => $event->message, 'context' => $event->context];
                }
            });
            try {
                $middleware->handle($request, static function () use ($db, $private, $failure): never {
                    $db->selectOne('SELECT ? AS private_value', [$private]);

                    throw $failure;
                });
                $this->fail('Expected synthetic sensitive fault.');
            } catch (RuntimeException $caught) {
                $this->assertSame($failure, $caught);
                $this->assertFalse(ApiErrors::report($caught));
                $response = ApiErrors::render($caught, $request);
                $this->assertSame(500, $response->getStatusCode());
                $this->assertStringNotContainsString($private, $response->getContent());
                $this->assertStringNotContainsString('private_bindings', $response->getContent());
            }
            $this->assertSame([[
                'message' => 'API operation failed.',
                'context' => [
                    'request_id' => $id,
                    'exception_class' => RuntimeException::class,
                    'status' => 500,
                ],
            ]], $errors);
            $this->assertTrue($db->logging());
            $this->assertSame($dispatcher, $db->getEventDispatcher());
            $this->assertSame([], $db->getQueryLog());
        } finally {
            $db->disableQueryLog();
            $db->flushQueryLog();
        }
    }

    // Direct middleware admission with synthetic staff projections; native
    // session, CSRF and registered-route coverage belong to T41.
    private function request(string $capability, ?array $permissions, mixed $parameter, string $method = 'POST', array $server = [], string $role = 'custom'): Request
    {
        $exceptional = $capability === 'activities.classes.store_exceptional';
        $path = $exceptional ? self::URL.'/exceptional' : self::URL.'/1/cancel';
        $request = Request::create($path, $method, server: $server);
        $route = new Route([$method], $exceptional ? 'api/v1/activity-classes/exceptional' : 'api/v1/activity-classes/{class}/cancel', static fn () => new Response('', 204));
        $route->bind($request);
        if (! $exceptional) {
            $route->setParameter('class', $parameter);
        }
        $request->setRouteResolver(static fn () => $route);
        if ($permissions !== null) {
            $request->attributes->set('staff_context', ['role' => ['name' => $role], 'permissions' => $permissions]);
        }

        return $request;
    }

    private function admit(Request $request, string $capability): Response
    {
        return app(RequireActivityClassExceptionsCapability::class)->handle($request, static fn () => new Response('', 204), $capability);
    }

    private function reject(Request $request, string $capability, int $status): void
    {
        try {
            $this->admit($request, $capability);
            $this->fail('Expected admission to reject the request.');
        } catch (HttpExceptionInterface $failure) {
            $this->assertSame($status, $failure->getStatusCode());
        }
    }
}
