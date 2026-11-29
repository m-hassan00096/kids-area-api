<?php

namespace Modules\People\Actions\Children;

use App\Exceptions\BusinessException;
use App\Support\ApiResponse;
use Illuminate\Http\Request;
use Modules\People\Models\Child;
use Modules\People\Services\Families\FamilyMutation;
use Modules\People\Services\Families\ResolveGuardian;
use Modules\People\Support\ChildInput;
use RuntimeException;
use SensitiveParameter;

final readonly class ChangeChildGuardianAction
{
    public function __construct(private FamilyMutation $mutation, private ResolveGuardian $guardians) {}

    public function execute(#[SensitiveParameter] Request $request, int $id, #[SensitiveParameter] array $fields): void
    {
        $permission = 'people.children.change_guardian';
        $this->mutation->assertAdmitted($request, $permission);
        abort_if($id < 1, 404);
        $fields = ChildInput::changeGuardian($fields);

        $this->mutation->execute($request, $permission, function () use ($id, $fields): void {
            $source = Child::query()->useWritePdo()->whereKey($id)->first(['id', 'guardian_id']);
            abort_unless($source instanceof Child, 404);
            $guardian = $this->guardians->execute(
                array_intersect_key($fields, array_flip(['guardianId', 'guardian'])),
                (int) $source->guardian_id,
            );
            $child = Child::query()->whereKey($id)->lockForUpdate()->first();
            abort_unless($child instanceof Child, 404);
            if ((int) $child->guardian_id !== (int) $source->guardian_id) {
                throw new BusinessException(ApiResponse::text('api.errors.unavailable'), 503);
            }

            $child->guardian()->associate($guardian);
            $child->relationship = $fields['relationship'];
            if ($child->isDirty() && ! $child->save()) {
                throw new RuntimeException('Unable to change Child guardian.');
            }
        });
    }
}
