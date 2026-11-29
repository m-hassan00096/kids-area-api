<?php

namespace Modules\People\Http\Requests\Children;

use Modules\People\Http\Requests\FamilyMutationRequest;
use Modules\People\Support\ChildInput;

final class ChangeChildGuardianRequest extends FamilyMutationRequest
{
    protected function capability(): string
    {
        return 'people.children.change_guardian';
    }

    protected function canonicalize(array $data): array
    {
        return ChildInput::changeGuardian($data);
    }
}
