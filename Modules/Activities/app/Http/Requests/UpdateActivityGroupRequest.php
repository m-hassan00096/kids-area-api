<?php

namespace Modules\Activities\Http\Requests;

final class UpdateActivityGroupRequest extends ActivityGroupMutationRequest
{
    protected function updating(): bool
    {
        return true;
    }
}
