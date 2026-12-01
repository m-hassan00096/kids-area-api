<?php

namespace Modules\Employees\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Modules\Identity\Services\EmploymentContractsActivation;
use SensitiveParameter;
use Symfony\Component\HttpFoundation\Response;

final readonly class RequireEmploymentContractsActivated
{
    public function __construct(private EmploymentContractsActivation $activation) {}

    public function handle(#[SensitiveParameter] Request $request, Closure $next): Response
    {
        $this->activation->requireReadyForRead();

        return $next($request);
    }
}
