<?php

namespace Modules\People\Actions\Children;

use Illuminate\Http\Request;
use Modules\People\Enums\ChildStatus;
use Modules\People\Models\Child;
use Modules\People\Services\Families\FamilyMutation;
use Modules\People\Services\Families\ResolveGuardian;
use Modules\People\Services\Photos\ChildPhotoLifecycle;
use Modules\People\Support\ChildInput;
use RuntimeException;
use SensitiveParameter;
use Symfony\Component\HttpFoundation\File\UploadedFile;

final readonly class CreateChildAction
{
    public function __construct(
        private FamilyMutation $mutation,
        private ResolveGuardian $guardians,
        private ChildPhotoLifecycle $photos,
    ) {}

    public function execute(#[SensitiveParameter] Request $request, #[SensitiveParameter] array $fields, #[SensitiveParameter] ?UploadedFile $photo = null): void
    {
        $permission = 'people.children.store';
        $this->mutation->assertAdmitted($request, $permission);
        $fields = ChildInput::store($fields, $request->attributes->get('family_today'));
        $candidate = $photo === null ? null : $this->photos->stage($photo);
        $request->attributes->remove('family_outcome');

        try {
            $this->mutation->execute($request, $permission, function () use ($fields, $candidate): void {
                $guardian = $this->guardians->execute(array_intersect_key($fields, array_flip(['guardianId', 'guardian'])));
                $child = new Child([
                    'name' => $fields['name'],
                    'gender' => $fields['gender'],
                    'birth_date' => $fields['birthDate'],
                    'relationship' => $fields['relationship'],
                    'notes' => $fields['notes'],
                ]);
                $child->guardian()->associate($guardian);
                $child->is_active = ChildStatus::ACTIVE;
                $child->photo_path = $candidate;
                if (! $child->save() || ! $child->exists) {
                    throw new RuntimeException('Unable to create Child.');
                }
            });
        } finally {
            $this->photos->finish($candidate, null, $request->attributes->get('family_outcome', 'unknown'));
        }
    }
}
