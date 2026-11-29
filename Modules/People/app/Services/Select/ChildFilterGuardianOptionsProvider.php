<?php

namespace Modules\People\Services\Select;

use App\Services\Select\SelectProvider;
use App\Support\SensitiveQueryScope;
use Illuminate\Support\Facades\DB;

final class ChildFilterGuardianOptionsProvider implements SelectProvider
{
    public function allows(array $permissions): bool
    {
        return in_array('people.children.index', $permissions, true);
    }

    public function options(): array
    {
        $connection = DB::connection();

        return SensitiveQueryScope::run($connection, static function () use ($connection): array {
            $rows = $connection->table('guardians')->useWritePdo()
                ->whereExists(static fn ($query) => $query->selectRaw('1')->from('children')->whereColumn('children.guardian_id', 'guardians.id'))
                ->orderBy('name')->orderBy('id')->get(['id', 'name', 'phone']);

            return $rows->map(static fn (object $row): array => [
                'value' => (int) $row->id,
                'label' => $row->name.' - '.$row->phone,
            ])->all();
        });
    }
}
