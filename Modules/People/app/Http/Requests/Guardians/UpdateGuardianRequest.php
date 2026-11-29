<?php

namespace Modules\People\Http\Requests\Guardians;

use Modules\People\Http\Requests\FamilyMutationRequest;
use Modules\People\Support\GuardianInput;

final class UpdateGuardianRequest extends FamilyMutationRequest
{
    protected function capability(): string
    {
        return 'people.guardians.update';
    }

    protected function canonicalize(array $data): array
    {
        return GuardianInput::validate($data);
    }
}
