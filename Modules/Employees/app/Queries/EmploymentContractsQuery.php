<?php

namespace Modules\Employees\Queries;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use LogicException;
use Modules\Employees\Enums\ContractStatus;
use Modules\Employees\Http\Resources\EmploymentContractListResource;
use Modules\Employees\Http\Resources\EmploymentContractResource;
use Modules\Employees\Models\Employee;
use Modules\Employees\Models\EmploymentContract;
use Modules\Employees\Support\ContractState;
use Modules\Identity\Services\EmploymentContractsActivation;
use SensitiveParameter;
use Spatie\QueryBuilder\AllowedFilter;
use Spatie\QueryBuilder\AllowedSort;
use Spatie\QueryBuilder\QueryBuilder;

final readonly class EmploymentContractsQuery
{
    private const COLUMNS = ['id', 'compensation_type', 'monthly_salary', 'class_rate', 'start_date', 'end_date', 'version'];

    public function __construct(private EmploymentContractsActivation $activation) {}

    public function index(int $employeeId, #[SensitiveParameter] array $criteria, #[SensitiveParameter] Request $request): array
    {
        $connection = DB::connection();
        if ($connection->transactionLevel() !== 0) {
            throw new LogicException('Contract list requires its own snapshot.');
        }
        $connection->statement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ, READ ONLY');

        return $connection->transaction(function () use ($employeeId, $criteria, $request): array {
            $this->activation->requireReadyForRead();
            $this->requireEmployee($employeeId);
            $today = ContractState::today();
            $query = $this->filtered($employeeId, $criteria, $today);
            $total = (int) (clone $query)->reorder()->count();
            $page = $criteria['page'];
            $perPage = $criteria['perPage'];
            $lastPage = max(1, intdiv($total, $perPage) + (int) ($total % $perPage !== 0));
            $items = [];
            if ($total > 0 && $page <= $lastPage) {
                $items = $query->forPage($page, $perPage)->get(self::COLUMNS)
                    ->map(fn (EmploymentContract $contract): array => (new EmploymentContractListResource($contract, $today))->resolve($request))->all();
            }

            return ['items' => $items, 'pagination' => ['total' => $total, 'currentPage' => $page, 'perPage' => $perPage, 'lastPage' => $lastPage]];
        }, 1);
    }

    public function detail(int $employeeId, int $contractId, #[SensitiveParameter] Request $request): array
    {
        $connection = DB::connection();
        if ($connection->transactionLevel() !== 0) {
            throw new LogicException('Contract detail requires its own snapshot.');
        }
        $connection->statement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ, READ ONLY');

        return $connection->transaction(function () use ($employeeId, $contractId, $request): array {
            $this->activation->requireReadyForRead();
            $this->requireEmployee($employeeId);
            $today = ContractState::today();
            $contract = EmploymentContract::query()->useWritePdo()->where('employee_id', $employeeId)
                ->whereKey($contractId)->first([...self::COLUMNS, 'notes', 'termination_reason']);
            abort_unless($contract instanceof EmploymentContract, 404);

            return (new EmploymentContractResource($contract, $today))->resolve($request);
        }, 1);
    }

    private function requireEmployee(int $employeeId): void
    {
        abort_unless(Employee::query()->useWritePdo()->whereKey($employeeId)->exists(), 404);
    }

    private function filtered(int $employeeId, #[SensitiveParameter] array $criteria, string $today): Builder
    {
        $filters = Request::create('/api/v1/employees/'.$employeeId.'/contracts', 'GET', ['filter' => $criteria['requested'], 'sort' => $criteria['sort']]);
        $query = QueryBuilder::for(EmploymentContract::query()->useWritePdo()->where('employee_id', $employeeId), $filters)
            ->allowedFilters([
                AllowedFilter::callback('compensationType', static fn (Builder $query) => $query->where('compensation_type', $criteria['compensationType'])),
                AllowedFilter::callback('status', static function (Builder $query) use ($criteria, $today): void {
                    match (ContractStatus::from($criteria['status'])) {
                        ContractStatus::UPCOMING => $query->where('start_date', '>', $today),
                        ContractStatus::ACTIVE => $query->where('start_date', '<=', $today)
                            ->where(static fn (Builder $group) => $group->whereNull('end_date')->orWhere('end_date', '>=', $today)),
                        ContractStatus::EXPIRED => $query->where('start_date', '<=', $today)->where('end_date', '<', $today),
                    };
                }),
                AllowedFilter::callback('startDateFrom', static fn (Builder $query) => $query->where('start_date', '>=', $criteria['startDateFrom'])),
                AllowedFilter::callback('startDateTo', static fn (Builder $query) => $query->where('start_date', '<=', $criteria['startDateTo'])),
            ])->allowedSorts(['id', AllowedSort::field('startDate', 'start_date')])->getEloquentBuilder();
        if (in_array($criteria['sort'], ['startDate', '-startDate'], true)) {
            $query->orderBy('id', $criteria['sort'] === '-startDate' ? 'desc' : 'asc');
        }

        return $query;
    }
}
