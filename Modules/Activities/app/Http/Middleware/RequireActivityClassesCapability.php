<?php

namespace Modules\Activities\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Modules\Activities\Support\ActivityPermissions;
use Modules\Identity\Services\ActivitiesClassesActivation;
use Symfony\Component\HttpFoundation\Response;

final readonly class RequireActivityClassesCapability
{
    public function __construct(private ActivitiesClassesActivation $activation) {}

    public function handle(Request $request, Closure $next, string $capability): Response
    {
        // RequireStaffSession supplies the current authenticated projection.
        // No role-name bypass or implication between the four capabilities.
        $context = $request->attributes->get('staff_context');
        $permissions = is_array($context) ? ($context['permissions'] ?? null) : null;
        abort_unless(in_array($capability, ActivityPermissions::classKeys(), true)
            && is_array($permissions) && in_array($capability, $permissions, true), 403);
        abort_if($request->getRealMethod() !== $request->getMethod(), 422);
        $this->activation->requireReadyForRead();

        $target = match ($capability) {
            'activities.classes.show' => 'class',
            'activities.classes.synchronize' => 'group',
            default => null,
        };
        if ($target !== null) {
            $parameter = $request->route($target);
            $maximum = (string) PHP_INT_MAX;
            abort_unless(is_string($parameter) && preg_match('/\A[1-9][0-9]*\z/', $parameter) === 1
                && (strlen($parameter) < strlen($maximum)
                    || (strlen($parameter) === strlen($maximum) && strcmp($parameter, $maximum) <= 0)), 404);
            // Only the validated scalar ID crosses admission; no target query
            // or model binding. Writes recheck live authority and activation.
            $attribute = $target === 'class' ? 'activity_classes_target_id' : 'activity_groups_target_id';
            $request->attributes->set($attribute, (int) $parameter);
        }

        return $next($request);
    }
}
