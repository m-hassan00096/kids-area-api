<?php

namespace Modules\People\Http\Requests\Guardians;

use Modules\People\Http\Requests\FamilyMutationRequest;
use Modules\People\Support\GuardianInput;

final class ChangeGuardianStatusRequest extends FamilyMutationRequest
{
    protected function capability(): string
    {
        return 'people.guardians.change_status';
    }

    protected function canonicalize(array $data): array
    {
        return GuardianInput::status($data);
    }
}
