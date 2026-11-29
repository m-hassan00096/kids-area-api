<?php

namespace Modules\People\Queries;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use LogicException;
use Modules\People\Http\Resources\ChildResource;
use Modules\People\Models\Child;
use SensitiveParameter;

final class ChildDetailQuery
{
    public function execute(int $id, #[SensitiveParameter] Request $request): array
    {
        $connection = DB::connection();
        if ($connection->transactionLevel() !== 0) {
            throw new LogicException('Child detail requires its own snapshot.');
        }
        $request->attributes->set('family_today', now('Africa/Cairo')->toDateString());
        $connection->statement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ, READ ONLY');

        return $connection->transaction(static function () use ($id, $request): array {
            $child = Child::query()->useWritePdo()
                ->with(['guardian' => fn ($relation) => $relation->useWritePdo()->select(['id', 'name', 'phone', 'address', 'is_active'])])
                ->whereKey($id)->first(['id', 'guardian_id', 'name', 'gender', 'birth_date', 'relationship', 'notes', 'is_active', 'photo_path']);
            abort_unless($child instanceof Child, 404);

            return (new ChildResource($child))->resolve($request);
        }, 1);
    }
}
