<?php

namespace Modules\Employees\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Modules\Identity\Services\EmployeesActivation;
use SensitiveParameter;
use Symfony\Component\HttpFoundation\Response;

final readonly class RequireEmployeesActivated
{
    public function __construct(private EmployeesActivation $activation) {}

    public function handle(#[SensitiveParameter] Request $request, Closure $next): Response
    {
        $this->activation->requireReadyForRead();

        return $next($request);
    }
}
