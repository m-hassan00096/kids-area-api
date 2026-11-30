<?php

namespace Modules\Employees\Http\Requests;

final class StoreJobRequest extends JobMutationRequest
{
    protected function updating(): bool
    {
        return false;
    }
}
