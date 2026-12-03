<?php

namespace Modules\Activities\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Modules\Identity\Services\ActivitiesGroupsActivation;
use Symfony\Component\HttpFoundation\Response;

final readonly class RequireActivityGroupsCapability
{
    public function __construct(private ActivitiesGroupsActivation $activation) {}

    public function handle(Request $request, Closure $next, string $capability): Response
    {
        $context = $request->attributes->get('staff_context');
        abort_unless(is_array($context) && in_array($capability, $context['permissions'] ?? [], true), 403);
        abort_if($request->getRealMethod() !== $request->getMethod(), 422);
        $this->activation->requireReadyForRead();

        $parameter = $request->route('group');
        if ($parameter !== null) {
            $maximum = (string) PHP_INT_MAX;
            abort_unless(is_string($parameter) && preg_match('/\A[1-9][0-9]*\z/', $parameter) === 1
                && (strlen($parameter) < strlen($maximum)
                    || (strlen($parameter) === strlen($maximum) && strcmp($parameter, $maximum) <= 0)), 404);
            // Do not bind a model or read group state at admission. Reads use
            // their own snapshot; mutations recheck live authority and lock
            // the target in the common transaction.
            $request->attributes->set('activity_groups_target_id', (int) $parameter);
        }

        return $next($request);
    }
}
