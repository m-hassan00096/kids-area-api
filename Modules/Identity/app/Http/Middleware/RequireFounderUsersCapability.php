<?php

namespace Modules\Identity\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Modules\Identity\Services\EmployeesActivation;
use SensitiveParameter;
use Symfony\Component\HttpFoundation\Response;

final readonly class RequireFounderUsersCapability
{
    public function __construct(private RequireUsersCapability $users, private EmployeesActivation $activation) {}

    public function handle(#[SensitiveParameter] Request $request, Closure $next, string $capability): Response
    {
        $context = $request->attributes->get('staff_context');
        $binding = $request->attributes->get('staff_binding');
        abort_unless(is_object($binding) && is_array($context) && in_array($capability, $context['permissions'] ?? [], true), 403);
        abort_unless((int) $binding->auth_user_id === 1 && $request->route('user') === '1', 404);
        $this->activation->requireReadyForRead();
        $request->attributes->set('founder_users_only', true);

        return $this->users->handle($request, $next, $capability);
    }
}
