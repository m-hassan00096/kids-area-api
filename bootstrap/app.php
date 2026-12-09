<?php

use App\Http\Middleware\FirstPartyCors;
use App\Http\Middleware\ProtectSensitiveQueries;
use App\Http\Middleware\RequestId;
use App\Http\Middleware\TrustedIdentityProxies;
use App\Support\ApiErrors;
use Illuminate\Contracts\Auth\Middleware\AuthenticatesRequests;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Middleware\HandleCors;
use Illuminate\Http\Middleware\TrustProxies;
use Illuminate\Http\Request;
use Modules\Identity\Http\Middleware\FinalizeLoginSession;
use Modules\Identity\Http\Middleware\RequireStatefulBrowser;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpException;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        apiPrefix: 'api/v1',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->prepend([RequestId::class, ProtectSensitiveQueries::class, FinalizeLoginSession::class]);
        $middleware->replace(TrustProxies::class, TrustedIdentityProxies::class);
        $middleware->replace(HandleCors::class, FirstPartyCors::class);
        $middleware->statefulApi();
        $middleware->prependToPriorityList(AuthenticatesRequests::class, RequireStatefulBrowser::class);
        $middleware->redirectGuestsTo(static fn () => null);
        $middleware->trimStrings(except: ['username', 'password', 'currentPassword', 'passwordConfirmation', fn (Request $request) => $request->is('api/v1/users', 'api/v1/users/*', 'api/v1/roles', 'api/v1/roles/*', 'api/v1/activities', 'api/v1/activities/*', 'api/v1/activity-groups', 'api/v1/activity-groups/*', 'api/v1/activity-classes', 'api/v1/activity-classes/*', 'api/v1/customers', 'api/v1/customers/*', 'api/v1/children', 'api/v1/children/*', 'api/v1/guardians', 'api/v1/guardians/*', 'api/v1/jobs', 'api/v1/jobs/*', 'api/v1/employees', 'api/v1/employees/*', 'api/v1/selects')]);
        $middleware->convertEmptyStringsToNull(except: [fn (Request $request) => $request->is('api/v1/auth/login', 'api/v1/profile/password', 'api/v1/users', 'api/v1/users/*', 'api/v1/roles', 'api/v1/roles/*', 'api/v1/activities', 'api/v1/activities/*', 'api/v1/activity-groups', 'api/v1/activity-groups/*', 'api/v1/activity-classes', 'api/v1/activity-classes/*', 'api/v1/customers', 'api/v1/customers/*', 'api/v1/children', 'api/v1/children/*', 'api/v1/guardians', 'api/v1/guardians/*', 'api/v1/jobs', 'api/v1/jobs/*', 'api/v1/employees', 'api/v1/employees/*', 'api/v1/selects')]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        // Laravel normally ignores HttpException, including HTTP 503.
        $exceptions->stopIgnoring(HttpException::class);
        $exceptions->dontReportWhen(fn (Throwable $exception) => $exception instanceof HttpException
            && (! app()->bound('request') || ! ApiErrors::applies(request()) || ApiErrors::status($exception) < 500));
        $exceptions->dontFlash(['username', 'password', 'password_confirmation', 'current_password', 'currentPassword', 'passwordConfirmation', 'email', 'phone', 'name', 'mobile', 'avatar', 'avatar_key', 'avatarUrl', 'guardian', 'guardian.name', 'guardian.phone', 'guardian.address', 'birthDate', 'notes', 'address', 'photo', 'photo_path', 'photoPath', 'account', 'account.password', 'account.passwordConfirmation', 'filter.search', 'monthlySalary', 'classRate', 'reason', 'closePreviousContract', 'closePreviousContract.reason', 'terminationReason']);
        $exceptions->shouldRenderJsonWhen(fn (Request $request, Throwable $exception) => ApiErrors::applies($request) || $request->expectsJson());
        $exceptions->report(fn (Throwable $exception) => ApiErrors::report($exception));
        $exceptions->render(fn (Throwable $exception, Request $request) => ApiErrors::render($exception, $request));
        $exceptions->respond(function (Response $response, Throwable $exception, Request $request): Response {
            $response->headers->set('X-Request-ID', RequestId::id($request));
            if ($request->is('api/v1/children', 'api/v1/children/*', 'api/v1/guardians', 'api/v1/guardians/*', 'api/v1/jobs', 'api/v1/jobs/*', 'api/v1/employees', 'api/v1/employees/*', 'api/v1/activity-classes', 'api/v1/activity-classes/*', 'api/v1/activity-groups/*/synchronize')) {
                $response->headers->set('Cache-Control', 'private, no-store');
            }

            return $response;
        });
    })->create();
