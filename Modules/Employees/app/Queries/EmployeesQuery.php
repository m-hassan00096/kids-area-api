<?php

namespace Modules\Employees\Queries;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use LogicException;
use Modules\Employees\Http\Resources\EmployeeListResource;
use Modules\Employees\Http\Resources\EmployeeResource;
use Modules\Employees\Models\Employee;
use Modules\Identity\Services\EmployeeAccountProjection;
use Modules\Identity\Services\EmploymentContractsActivation;
use SensitiveParameter;
use Spatie\QueryBuilder\AllowedFilter;
use Spatie\QueryBuilder\QueryBuilder;

final readonly class EmployeesQuery
{
    private const COLUMNS = ['id', 'name', 'phone', 'job_id', 'attendance_type', 'photo_path', 'is_active'];

    public function __construct(private EmployeeAccountProjection $accounts, private EmploymentContractsActivation $contracts) {}

    public function index(#[SensitiveParameter] array $criteria, #[SensitiveParameter] Request $request): array
    {
        $connection = DB::connection();
        if ($connection->transactionLevel() !== 0) {
            throw new LogicException('Employees list requires its own snapshot.');
        }
        $connection->statement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ, READ ONLY');

        return $connection->transaction(function () use ($criteria, $request): array {
            $query = $this->filtered($criteria);
            $total = (int) (clone $query)->reorder()->count();
            $page = $criteria['page'];
            $perPage = $criteria['perPage'];
            $lastPage = max(1, intdiv($total, $perPage) + (int) ($total % $perPage !== 0));
            $items = [];
            if ($total > 0 && $page <= $lastPage) {
                $items = $query->with(['job' => fn ($relation) => $relation->useWritePdo()->select(['id', 'name'])])
                    ->forPage($page, $perPage)->get(self::COLUMNS)
                    ->map(fn (Employee $employee) => (new EmployeeListResource($employee))->resolve($request))->all();
            }

            return ['items' => $items, 'pagination' => ['total' => $total, 'currentPage' => $page, 'perPage' => $perPage, 'lastPage' => $lastPage]];
        }, 1);
    }

    public function detail(int $id, #[SensitiveParameter] Request $request): array
    {
        $context = $request->attributes->get('staff_context');
        $canViewAccount = is_array($context) && in_array('identity.users.view', $context['permissions'] ?? [], true);
        $connection = DB::connection();
        if ($connection->transactionLevel() !== 0) {
            throw new LogicException('Employee detail requires its own snapshot.');
        }
        $connection->statement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ, READ ONLY');

        return $connection->transaction(function () use ($id, $request, $canViewAccount): array {
            $contractsActive = $this->contracts->readyForRead();
            $columns = [...self::COLUMNS, 'address', 'notes'];
            if ($canViewAccount) {
                $columns[] = 'user_id';
            }
            $employee = Employee::query()->useWritePdo()->whereKey($id)
                ->with(['job' => fn ($relation) => $relation->useWritePdo()->select(['id', 'name'])])->first($columns);
            abort_unless($employee instanceof Employee, 404);
            $account = $canViewAccount && $employee->user_id !== null ? $this->accounts->read((int) $employee->user_id) : null;

            $hireDate = $contractsActive
                ? DB::table('employment_contracts')->useWritePdo()->where('employee_id', $id)->min('start_date')
                : null;

            return (new EmployeeResource($employee, $canViewAccount, $account, $contractsActive, $hireDate))->resolve($request);
        }, 1);
    }

    private function filtered(#[SensitiveParameter] array $criteria): Builder
    {
        $filters = Request::create('/api/v1/employees', 'GET', ['filter' => $criteria['requested'], 'sort' => $criteria['sort']]);
        $query = QueryBuilder::for(Employee::query()->useWritePdo(), $filters)->allowedFilters([
            AllowedFilter::callback('search', static function (Builder $query) use ($criteria): void {
                $search = $criteria['search'];
                if ($search === null || $search === '') {
                    return;
                }
                $pattern = '%'.strtr($search, ['!' => '!!', '%' => '!%', '_' => '!_']).'%';
                $query->where(static function (Builder $group) use ($pattern, $search): void {
                    $group->whereRaw("employees.name LIKE ? ESCAPE '!'", [$pattern]);
                    if (preg_match('/\A[\x00-\x7f]+\z/', $search) === 1) {
                        $group->orWhereRaw("employees.phone LIKE ? ESCAPE '!'", [$pattern]);
                    }
                });
            }),
            AllowedFilter::callback('isActive', static function (Builder $query) use ($criteria): void {
                $query->where('employees.is_active', $criteria['isActive']);
            }),
            AllowedFilter::callback('attendanceType', static function (Builder $query) use ($criteria): void {
                $query->where('employees.attendance_type', $criteria['attendanceType']);
            }),
            AllowedFilter::callback('jobId', static function (Builder $query) use ($criteria): void {
                $query->where('employees.job_id', $criteria['jobId']);
            }),
        ])->allowedSorts(['id', 'name'])->getEloquentBuilder();
        if (in_array($criteria['sort'], ['name', '-name'], true)) {
            $query->orderBy('id');
        }

        return $query;
    }
}
