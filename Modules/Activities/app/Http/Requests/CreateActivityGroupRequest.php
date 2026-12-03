<?php

namespace Modules\Activities\Http\Requests;

final class CreateActivityGroupRequest extends ActivityGroupMutationRequest
{
    protected function updating(): bool
    {
        return false;
    }
}
