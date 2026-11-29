<?php

namespace Modules\People\Actions\Children;

use Illuminate\Http\Request;
use Modules\People\Models\Child;
use Modules\People\Services\Families\FamilyMutation;
use Modules\People\Services\Photos\ChildPhotoLifecycle;
use Modules\People\Support\ChildInput;
use Modules\People\Support\FamilyInput;
use RuntimeException;
use SensitiveParameter;
use Symfony\Component\HttpFoundation\File\UploadedFile;

final readonly class UpdateChildAction
{
    public function __construct(private FamilyMutation $mutation, private ChildPhotoLifecycle $photos) {}

    public function execute(#[SensitiveParameter] Request $request, int $id, #[SensitiveParameter] array $fields, #[SensitiveParameter] ?UploadedFile $photo = null): void
    {
        $permission = 'people.children.update';
        $this->mutation->assertAdmitted($request, $permission);
        abort_if($id < 1, 404);
        $fields = ChildInput::update($fields, $request->attributes->get('family_today'));
        if ($photo !== null && $fields['removePhoto']) {
            FamilyInput::invalid('photo');
        }
        $candidate = $photo === null ? null : $this->photos->stage($photo);
        $old = null;
        $request->attributes->remove('family_outcome');

        try {
            $this->mutation->execute($request, $permission, static function () use ($id, $fields, $candidate, &$old): void {
                $child = Child::query()->whereKey($id)->lockForUpdate()->first();
                abort_unless($child instanceof Child, 404);
                $child->fill([
                    'name' => $fields['name'],
                    'gender' => $fields['gender'],
                    'birth_date' => $fields['birthDate'],
                    'relationship' => $fields['relationship'],
                    'notes' => $fields['notes'],
                ]);
                if ($candidate !== null || $fields['removePhoto']) {
                    $old = $child->photo_path;
                    $child->photo_path = $candidate;
                }
                if ($child->isDirty() && ! $child->save()) {
                    throw new RuntimeException('Unable to update Child.');
                }
            });
        } finally {
            $this->photos->finish($candidate, $old, $request->attributes->get('family_outcome', 'unknown'));
        }
    }
}
