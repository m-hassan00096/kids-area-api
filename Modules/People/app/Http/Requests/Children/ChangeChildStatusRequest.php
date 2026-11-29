<?php

namespace Modules\People\Http\Requests\Children;

use Modules\People\Http\Requests\FamilyMutationRequest;
use Modules\People\Support\ChildInput;

final class ChangeChildStatusRequest extends FamilyMutationRequest
{
    protected function capability(): string
    {
        return 'people.children.change_status';
    }

    protected function canonicalize(array $data): array
    {
        return ChildInput::status($data);
    }
}
