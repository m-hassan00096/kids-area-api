<?php

namespace Modules\Employees\Queries;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use LogicException;
use Modules\Employees\Http\Resources\JobResource;
use Modules\Employees\Models\Job;
use SensitiveParameter;
use Spatie\QueryBuilder\AllowedFilter;
use Spatie\QueryBuilder\QueryBuilder;

final class JobsQuery
{
    public function index(#[SensitiveParameter] array $criteria, #[SensitiveParameter] Request $request): array
    {
        $connection = DB::connection();
        if ($connection->transactionLevel() !== 0) {
            throw new LogicException('Jobs list requires its own snapshot.');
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
                $items = $query->forPage($page, $perPage)->get(['id', 'name', 'is_active'])
                    ->map(fn (Job $job) => (new JobResource($job))->resolve($request))->all();
            }

            return ['items' => $items, 'pagination' => ['total' => $total, 'currentPage' => $page, 'perPage' => $perPage, 'lastPage' => $lastPage]];
        }, 1);
    }

    public function detail(int $id, #[SensitiveParameter] Request $request): array
    {
        $job = Job::query()->useWritePdo()->whereKey($id)->first(['id', 'name', 'is_active']);
        abort_unless($job instanceof Job, 404);

        return (new JobResource($job))->resolve($request);
    }

    private function filtered(#[SensitiveParameter] array $criteria): Builder
    {
        $filters = Request::create('/api/v1/jobs', 'GET', ['filter' => $criteria['requested'], 'sort' => $criteria['sort']]);
        $query = QueryBuilder::for(Job::query()->useWritePdo(), $filters)->allowedFilters([
            AllowedFilter::callback('search', static function (Builder $query) use ($criteria): void {
                $search = $criteria['search'];
                if ($search !== null && $search !== '') {
                    $pattern = '%'.strtr($search, ['!' => '!!', '%' => '!%', '_' => '!_']).'%';
                    $query->whereRaw("jobs.name LIKE ? ESCAPE '!'", [$pattern]);
                }
            }),
            AllowedFilter::callback('isActive', static function (Builder $query) use ($criteria): void {
                $query->where('jobs.is_active', $criteria['isActive']);
            }),
        ])->allowedSorts(['id', 'name'])->getEloquentBuilder();
        if (in_array($criteria['sort'], ['name', '-name'], true)) {
            $query->orderBy('id');
        }

        return $query;
    }
}
