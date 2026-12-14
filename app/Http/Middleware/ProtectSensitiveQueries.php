<?php

namespace App\Http\Middleware;

use App\Support\SensitiveQueryScope;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use SensitiveParameter;
use Symfony\Component\HttpFoundation\Response;

final class ProtectSensitiveQueries
{
    public function handle(#[SensitiveParameter] Request $request, Closure $next): Response
    {
        // Credential/access operations in Identity need suppression, not every
        // business API. All Users endpoints exclusively handle staff PII, keys
        // or credentials. Role access-management and People PII queries are protected as well;
        // match the path before effective-method dispatch. The existing
        // activity-classes prefix also covers F04 exceptional, reschedule,
        // substitute and cancel commands, including their private reasons
        // and receipt hashes; no broader path suppression is needed.
        // Native session I/O is independently protected by the
        // database session handler, including on future non-Identity routes.
        if (! $request->is('api/v1/auth/*', 'api/v1/profile/*', 'api/v1/users', 'api/v1/users/*', 'api/v1/roles', 'api/v1/roles/*', 'api/v1/customers', 'api/v1/customers/*', 'api/v1/children', 'api/v1/children/*', 'api/v1/guardians', 'api/v1/guardians/*', 'api/v1/jobs', 'api/v1/jobs/*', 'api/v1/employees', 'api/v1/employees/*', 'api/v1/activity-groups', 'api/v1/activity-groups/*', 'api/v1/activity-classes', 'api/v1/activity-classes/*')) {
            // Keep Core Select dispatch unchanged; its data-backed providers
            // individually suppress sensitive queries. Prevent caching Family,
            // Employees and Groups batches containing operational names.
            $keys = $request->query->all()['selects'] ?? null;
            $response = $next($request);
            if ($request->is('api/v1/selects') && is_string($keys)
                && array_intersect(explode(',', $keys), ['guardians', 'childFilterGuardians', 'genders', 'guardianRelationships', 'peopleStatuses', 'jobs', 'attendanceTypes', 'employeeStatuses', 'jobStatuses', 'compensationTypes', 'contractStatuses', 'groups', 'activeGroups', 'trainers']) !== []) {
                $response->headers->set('Cache-Control', 'private, no-store');
            }

            return $response;
        }

        $response = SensitiveQueryScope::run(DB::connection(), fn () => $next($request));
        if ($request->is('api/v1/children', 'api/v1/children/*', 'api/v1/guardians', 'api/v1/guardians/*', 'api/v1/jobs', 'api/v1/jobs/*', 'api/v1/employees', 'api/v1/employees/*', 'api/v1/activity-groups', 'api/v1/activity-groups/*', 'api/v1/activity-classes', 'api/v1/activity-classes/*')) {
            $response->headers->set('Cache-Control', 'private, no-store');
        }

        return $response;
    }
}
