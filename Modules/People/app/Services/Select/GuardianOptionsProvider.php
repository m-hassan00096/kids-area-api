<?php

namespace Modules\People\Services\Select;

use App\Services\Select\SelectProvider;
use App\Support\SensitiveQueryScope;
use Illuminate\Support\Facades\DB;
use Modules\People\Enums\GuardianStatus;

final class GuardianOptionsProvider implements SelectProvider
{
    public function allows(array $permissions): bool
    {
        return in_array('people.children.store', $permissions, true)
            || in_array('people.children.change_guardian', $permissions, true);
    }

    public function options(): array
    {
        $connection = DB::connection();

        return SensitiveQueryScope::run($connection, static function () use ($connection): array {
            $rows = $connection->table('guardians')->useWritePdo()
                ->where('is_active', GuardianStatus::ACTIVE->value)
                ->orderBy('name')->orderBy('id')->get(['id', 'name', 'phone']);

            return $rows->map(static fn (object $row): array => [
                'value' => (int) $row->id,
                'label' => $row->name.' - '.$row->phone,
            ])->all();
        });
    }
}
