<?php

namespace Modules\People\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Modules\People\Support\FamilyInput;
use Modules\People\Support\FamilyPermissions;
use SensitiveParameter;
use Symfony\Component\HttpFoundation\Response;

final class RequireFamilyCapability
{
    public function handle(#[SensitiveParameter] Request $request, Closure $next, string $capability): Response
    {
        $context = $request->attributes->get('staff_context');
        abort_unless(in_array($capability, FamilyPermissions::keys(), true)
            && is_array($context) && in_array($capability, $context['permissions'] ?? [], true), 403);

        foreach (['child', 'guardian'] as $parameter) {
            $raw = $request->route($parameter);
            if ($raw !== null) {
                $id = FamilyInput::positiveToken($raw);
                abort_if($id === null, 404);
                $request->attributes->set('family_target_id', $id);
            }
        }

        return $next($request);
    }
}
