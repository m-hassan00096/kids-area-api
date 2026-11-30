<?php

namespace Modules\Employees\Services;

final class EmployeeMutationOutcome
{
    public string $state = 'rolled_back';

    public bool $retainFiles = false;

    public bool $selfRevoked = false;

    public function fileOutcome(): string
    {
        return $this->retainFiles ? 'unknown' : $this->state;
    }
}
