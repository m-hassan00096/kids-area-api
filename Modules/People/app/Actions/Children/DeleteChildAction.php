<?php

namespace Modules\People\Actions\Children;

use Illuminate\Http\Request;
use Modules\People\Models\Child;
use Modules\People\Services\Families\FamilyMutation;
use Modules\People\Services\Photos\ChildPhotoLifecycle;
use RuntimeException;
use SensitiveParameter;

final readonly class DeleteChildAction
{
    public function __construct(private FamilyMutation $mutation, private ChildPhotoLifecycle $photos) {}

    public function execute(#[SensitiveParameter] Request $request, int $id): void
    {
        $permission = 'people.children.delete';
        $this->mutation->assertAdmitted($request, $permission);
        abort_if($id < 1, 404);
        $old = null;
        $request->attributes->remove('family_outcome');

        try {
            $this->mutation->execute($request, $permission, static function () use ($id, &$old): void {
                $child = Child::query()->whereKey($id)->lockForUpdate()->first();
                abort_unless($child instanceof Child, 404);
                // F02 has no downstream Child references yet. Each owning
                // feature must add its reviewed restrictive FK and deletion guard.
                $old = $child->photo_path;
                if (! $child->delete()) {
                    throw new RuntimeException('Unable to delete Child.');
                }
            });
        } finally {
            $this->photos->finish(null, $old, $request->attributes->get('family_outcome', 'unknown'));
        }
    }
}
