<?php

namespace Modules\Employees\Services;

use Illuminate\Support\Collection;
use LogicException;
use Modules\Employees\Models\Employee;
use Modules\Employees\Models\Job;
use Modules\Identity\Models\User;

final readonly class EmployeeMutationContext
{
    /** @param Collection<int, Job> $jobs */
    public function __construct(
        public string $operation,
        public User $actor,
        public Collection $jobs,
        public ?Employee $employee,
        public ?User $linkedUser,
        public bool $canUpdateAccount,
        public EmployeeMutationOutcome $outcome,
        public ?ContractMutationScope $contracts = null,
        public bool $contractSchema = false,
    ) {}

    public function contractScope(): ContractMutationScope
    {
        return $this->contracts ?? throw new LogicException('Contract rows are outside the locked mutation scope.');
    }

    public function job(int $id): Job
    {
        $job = $this->jobs->get($id);
        if (! $job instanceof Job) {
            throw new LogicException('Job is outside the locked mutation scope.');
        }

        return $job;
    }
}
