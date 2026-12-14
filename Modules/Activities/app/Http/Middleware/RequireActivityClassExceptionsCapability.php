<?php

namespace Modules\Activities\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Modules\Activities\Support\ActivityPermissions;
use Modules\Identity\Services\ActivitiesClassExceptionsActivation;
use SensitiveParameter;
use Symfony\Component\HttpFoundation\Response;

final readonly class RequireActivityClassExceptionsCapability
{
    public function __construct(private ActivitiesClassExceptionsActivation $activation) {}

    public function handle(#[SensitiveParameter] Request $request, Closure $next, string $capability): Response
    {
        // RequireStaffSession must run first and supply the fresh authoritative
        // staff projection. Neither F03 grants nor a role name imply F04 access.
        $context = $request->attributes->get('staff_context');
        $permissions = is_array($context) ? ($context['permissions'] ?? null) : null;
        abort_unless(in_array($capability, ActivityPermissions::exceptionKeys(), true)
            && is_array($permissions) && in_array($capability, $permissions, true), 403);
        abort_if($request->getRealMethod() !== 'POST' || $request->getMethod() !== 'POST'
            || $request->headers->has('X-HTTP-Method-Override'), 422);

        $this->activation->requireReadyForRead();

        if ($capability !== 'activities.classes.store_exceptional') {
            $parameter = $request->route('class');
            $maximum = (string) PHP_INT_MAX;
            abort_unless(is_string($parameter) && preg_match('/\A[1-9][0-9]*\z/', $parameter) === 1
                && (strlen($parameter) < strlen($maximum)
                    || (strlen($parameter) === strlen($maximum) && strcmp($parameter, $maximum) <= 0)), 404);
            // Pass only the canonical scalar. No target, receipt or history
            // lookup here; the owner transaction rechecks live authority.
            $request->attributes->set('activity_classes_target_id', (int) $parameter);
        }

        return $next($request);
    }
}
