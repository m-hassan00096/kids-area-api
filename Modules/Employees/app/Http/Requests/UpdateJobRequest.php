<?php

namespace Modules\Employees\Http\Requests;

final class UpdateJobRequest extends JobMutationRequest
{
    protected function updating(): bool
    {
        return true;
    }
}
