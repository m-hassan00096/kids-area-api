<?php

namespace Modules\People\Http\Requests\Children;

use Modules\People\Http\Requests\FamilyMutationRequest;
use Modules\People\Support\ChildInput;

final class UpdateChildRequest extends FamilyMutationRequest
{
    protected function capability(): string
    {
        return 'people.children.update';
    }

    protected function canonicalize(array $data): array
    {
        return ChildInput::update($data, $this->today());
    }
}
