<?php

namespace App\Http\Middleware;

use App\Support\BrowserOrigins;
use Closure;
use Illuminate\Http\Middleware\HandleCors;
use Illuminate\Http\Request;

final class FirstPartyCors extends HandleCors
{
    public function handle($request, Closure $next)
    {
        if ($request->is('api/v1/auth/*', 'api/v1/profile/*', 'api/v1/users', 'api/v1/users/*', 'api/v1/roles', 'api/v1/roles/*', 'api/v1/activities', 'api/v1/activities/*', 'api/v1/customers', 'api/v1/customers/*', 'api/v1/children', 'api/v1/children/*', 'api/v1/guardians', 'api/v1/guardians/*', 'api/v1/jobs', 'api/v1/jobs/*', 'api/v1/employees', 'api/v1/employees/*', 'api/v1/selects', 'sanctum/csrf-cookie')) {
            $this->assertBrowser($request);
            $this->assertMethodOverride($request);
        }

        return parent::handle($request, $next);
    }

    private function assertMethodOverride(Request $request): void
    {
        // Symfony also accepts header/query overrides on POST. The approved
        // browser contract allows only a parsed multipart body _method=PUT.
        abort_if($request->headers->has('X-HTTP-Method-Override') || $request->query->has('_method')
            || $request->files->has('_method'), 422);

        $body = $request->request->all();
        if (! array_key_exists('_method', $body)) {
            return;
        }

        $mediaType = strtolower(trim(explode(';', (string) $request->headers->get('Content-Type'), 2)[0]));
        $path = $request->getPathInfo();
        $usersUpdate = preg_match('#\A/api/v1/users/[1-9][0-9]*\z#D', $path) === 1;
        $childUpdate = preg_match('#\A/api/v1/children/([1-9][0-9]*)\z#D', $path, $match) === 1;
        if ($childUpdate) {
            $max = (string) PHP_INT_MAX;
            $id = $match[1];
            $childUpdate = strlen($id) < strlen($max) || (strlen($id) === strlen($max) && strcmp($id, $max) <= 0);
        }
        $employeeUpdate = preg_match('#\A/api/v1/employees/([1-9][0-9]*)\z#D', $path, $employeeMatch) === 1;
        if ($employeeUpdate) {
            $max = (string) PHP_INT_MAX;
            $id = $employeeMatch[1];
            $employeeUpdate = strlen($id) < strlen($max) || (strlen($id) === strlen($max) && strcmp($id, $max) <= 0);
        }
        abort_unless($request->getRealMethod() === 'POST'
            && $mediaType === 'multipart/form-data'
            && ($usersUpdate || $childUpdate || $employeeUpdate)
            && $body['_method'] === 'PUT'
            && $request->getMethod() === 'PUT', 422);
    }

    private function assertBrowser(Request $request): void
    {
        $api = BrowserOrigins::normalize((string) config('identity-browser.api_origin'));
        $allowed = config('identity-browser.frontend_origins', []);
        $origins = array_map(fn (string $origin) => BrowserOrigins::normalize($origin), $allowed);

        abort_if($api === null || in_array(null, $origins, true) || BrowserOrigins::normalize($request->getSchemeAndHttpHost()) !== $api, 403);
        if (! app()->environment('local', 'testing')) {
            abort_unless($request->isSecure() && config('session.secure') === true, 403);
            foreach ($origins as $configuredOrigin) {
                abort_unless(str_starts_with($configuredOrigin, 'https://'), 403);
            }
        }
        abort_if($request->headers->has('Authorization'), 403);

        $origin = $request->headers->get('Origin');
        $referer = $request->headers->get('Referer');
        abort_if($origin === null && $referer === null, 403);

        $fromOrigin = $origin === null ? null : BrowserOrigins::normalize($origin);
        $fromReferer = $referer === null ? null : BrowserOrigins::normalize($referer, false);
        abort_if($origin !== null && ($fromOrigin === null || ! in_array($fromOrigin, $origins, true)), 403);
        abort_if($referer !== null && ($fromReferer === null || ! in_array($fromReferer, $origins, true)), 403);
        abort_if($fromOrigin !== null && $fromReferer !== null && $fromOrigin !== $fromReferer, 403);

        // Use the same canonical authority in the native Sanctum and CORS checks.
        // These staff routes do not consume the referring page path.
        if ($fromOrigin !== null) {
            $request->headers->set('Origin', $fromOrigin);
        }
        if ($fromReferer !== null) {
            $request->headers->set('Referer', $fromReferer.'/');
        }
    }
}
