<?php

namespace Modules\People\Actions\Children;

use Illuminate\Http\Request;
use Modules\People\Enums\ChildStatus;
use Modules\People\Models\Child;
use Modules\People\Services\Families\FamilyMutation;
use Modules\People\Support\ChildInput;
use RuntimeException;
use SensitiveParameter;

final readonly class ChangeChildStatusAction
{
    public function __construct(private FamilyMutation $mutation) {}

    public function execute(#[SensitiveParameter] Request $request, int $id, #[SensitiveParameter] array $fields): void
    {
        $permission = 'people.children.change_status';
        $this->mutation->assertAdmitted($request, $permission);
        abort_if($id < 1, 404);
        $status = ChildStatus::from(ChildInput::status($fields)['isActive']);

        $this->mutation->execute($request, $permission, static function () use ($id, $status): void {
            $target = Child::query()->whereKey($id)->lockForUpdate()->first();
            abort_unless($target instanceof Child, 404);
            if ($target->is_active === $status) {
                return;
            }
            $target->is_active = $status;
            if (! $target->save()) {
                throw new RuntimeException('Unable to change Child status.');
            }
        });
    }
}
