<?php

namespace Modules\Employees\Services;

use Illuminate\Support\Collection;
use Modules\Employees\Models\EmploymentContract;

final readonly class ContractMutationScope
{
    /** @param Collection<int, EmploymentContract> $overlaps */
    public function __construct(
        public string $today,
        public ?EmploymentContract $target,
        public Collection $overlaps,
    ) {}

    public function requireTarget(): EmploymentContract
    {
        abort_unless($this->target instanceof EmploymentContract, 404);

        return $this->target;
    }
}
