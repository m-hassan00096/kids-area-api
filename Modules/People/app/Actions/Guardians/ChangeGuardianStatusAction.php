<?php

namespace Modules\People\Actions\Guardians;

use Illuminate\Http\Request;
use Modules\People\Enums\GuardianStatus;
use Modules\People\Models\Guardian;
use Modules\People\Services\Families\FamilyMutation;
use Modules\People\Support\GuardianInput;
use RuntimeException;
use SensitiveParameter;

final readonly class ChangeGuardianStatusAction
{
    public function __construct(private FamilyMutation $mutation) {}

    public function execute(#[SensitiveParameter] Request $request, int $id, #[SensitiveParameter] array $fields): void
    {
        $permission = 'people.guardians.change_status';
        $this->mutation->assertAdmitted($request, $permission);
        abort_if($id < 1, 404);
        $status = GuardianStatus::from(GuardianInput::status($fields)['isActive']);

        $this->mutation->execute($request, $permission, static function () use ($id, $status): void {
            $target = Guardian::query()->whereKey($id)->lockForUpdate()->first();
            abort_unless($target instanceof Guardian, 404);
            if ($target->is_active === $status) {
                return;
            }
            $target->is_active = $status;
            if (! $target->save()) {
                throw new RuntimeException('Unable to change Guardian status.');
            }
        });
    }
}
