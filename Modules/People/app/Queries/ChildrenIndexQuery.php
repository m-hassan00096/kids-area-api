<?php

namespace Modules\People\Queries;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use LogicException;
use Modules\People\Http\Resources\ChildListResource;
use Modules\People\Models\Child;
use SensitiveParameter;
use Spatie\QueryBuilder\AllowedFilter;
use Spatie\QueryBuilder\QueryBuilder;

final class ChildrenIndexQuery
{
    private const COLUMNS = ['id', 'guardian_id', 'name', 'gender', 'birth_date', 'is_active'];

    public function execute(#[SensitiveParameter] array $criteria, #[SensitiveParameter] Request $request): array
    {
        $connection = DB::connection();
        if ($connection->transactionLevel() !== 0) {
            throw new LogicException('Child list requires its own snapshot.');
        }
        $request->attributes->set('family_today', now('Africa/Cairo')->toDateString());
        $connection->statement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ, READ ONLY');

        return $connection->transaction(function () use ($criteria, $request): array {
            $query = $this->filtered($criteria);
            $total = (int) (clone $query)->reorder()->count();
            $page = $criteria['page'];
            $perPage = $criteria['perPage'];
            $lastPage = max(1, intdiv($total, $perPage) + (int) ($total % $perPage !== 0));
            $items = [];
            if ($total > 0 && $page <= $lastPage) {
                $items = $query->with(['guardian' => fn ($relation) => $relation->useWritePdo()->select(['id', 'name', 'phone', 'is_active'])])
                    ->forPage($page, $perPage)->get(self::COLUMNS)
                    ->map(fn (Child $child) => (new ChildListResource($child))->resolve($request))->all();
            }

            return [
                'items' => $items,
                'pagination' => ['total' => $total, 'currentPage' => $page, 'perPage' => $perPage, 'lastPage' => $lastPage],
            ];
        }, 1);
    }

    private function filtered(#[SensitiveParameter] array $criteria): Builder
    {
        $filters = Request::create('/api/v1/children', 'GET', [
            'filter' => $criteria['requested'], 'sort' => $criteria['sort'],
        ]);
        $query = QueryBuilder::for(Child::query()->useWritePdo(), $filters)->allowedFilters([
            AllowedFilter::callback('search', static function (Builder $query) use ($criteria): void {
                $search = $criteria['search'];
                if ($search === null || $search === '') {
                    return;
                }
                $pattern = '%'.strtr($search, ['!' => '!!', '%' => '!%', '_' => '!_']).'%';
                $query->where(static function (Builder $group) use ($pattern, $search): void {
                    $group->whereRaw("children.name LIKE ? ESCAPE '!'", [$pattern])
                        ->orWhereHas('guardian', static function (Builder $guardian) use ($pattern, $search): void {
                            $guardian->where(static function (Builder $names) use ($pattern, $search): void {
                                $names->whereRaw("guardians.name LIKE ? ESCAPE '!'", [$pattern]);
                                if (preg_match('/\A[\x00-\x7f]+\z/', $search) === 1) {
                                    $names->orWhereRaw("guardians.phone LIKE ? ESCAPE '!'", [$pattern]);
                                }
                            });
                        });
                });
            }),
            AllowedFilter::callback('isActive', static function (Builder $query) use ($criteria): void {
                $query->where('children.is_active', $criteria['isActive']);
            }),
            AllowedFilter::callback('gender', static function (Builder $query) use ($criteria): void {
                $query->where('children.gender', $criteria['gender']);
            }),
            AllowedFilter::callback('guardianId', static function (Builder $query) use ($criteria): void {
                $query->where('children.guardian_id', $criteria['guardianId']);
            }),
        ])->allowedSorts(['id', 'name'])->getEloquentBuilder();

        if (in_array($criteria['sort'], ['name', '-name'], true)) {
            $query->orderBy('id');
        }

        return $query;
    }
}
