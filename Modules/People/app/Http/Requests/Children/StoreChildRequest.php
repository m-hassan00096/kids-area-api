<?php

namespace Modules\People\Http\Requests\Children;

use Modules\People\Http\Requests\FamilyMutationRequest;
use Modules\People\Support\ChildInput;

final class StoreChildRequest extends FamilyMutationRequest
{
    protected function capability(): string
    {
        return 'people.children.store';
    }

    protected function canonicalize(array $data): array
    {
        return ChildInput::store($data, $this->today());
    }
}
