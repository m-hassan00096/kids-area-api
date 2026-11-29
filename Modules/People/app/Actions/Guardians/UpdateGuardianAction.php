<?php

namespace Modules\People\Actions\Guardians;

use Illuminate\Http\Request;
use Modules\People\Models\Guardian;
use Modules\People\Services\Families\FamilyMutation;
use Modules\People\Support\GuardianInput;
use RuntimeException;
use SensitiveParameter;

final readonly class UpdateGuardianAction
{
    public function __construct(private FamilyMutation $mutation) {}

    public function execute(#[SensitiveParameter] Request $request, int $id, #[SensitiveParameter] array $fields): void
    {
        $permission = 'people.guardians.update';
        $this->mutation->assertAdmitted($request, $permission);
        abort_if($id < 1, 404);
        $fields = GuardianInput::validate($fields);

        $this->mutation->execute($request, $permission, static function () use ($id, $fields): void {
            $guardian = Guardian::query()->whereKey($id)->lockForUpdate()->first();
            abort_unless($guardian instanceof Guardian, 404);
            $guardian->fill($fields);
            if ($guardian->isDirty() && ! $guardian->save()) {
                throw new RuntimeException('Unable to update Guardian.');
            }
        });
    }
}
