<?php

namespace Modules\Identity\Actions;

use Illuminate\Http\Request;
use Modules\Identity\Services\Avatar\AvatarLifecycle;
use Modules\Identity\Services\Avatar\NormalizedAvatar;
use Modules\Identity\Services\IdentityAccessMutation;
use Modules\Identity\Services\UserAccountWriter;
use Modules\Identity\Support\UsersMutationOutcome;
use SensitiveParameter;

final readonly class CreateUserAction
{
    public function __construct(
        private IdentityAccessMutation $mutation,
        private UserAccountWriter $writer,
        private AvatarLifecycle $avatars,
    ) {}

    public function execute(#[SensitiveParameter] Request $request, #[SensitiveParameter] array $fields, #[SensitiveParameter] ?NormalizedAvatar $image): void
    {
        $hash = $this->writer->hash($fields['password']);
        unset($fields['password']);
        $candidate = $image === null ? null : $this->avatars->stage($image);
        $outcome = new UsersMutationOutcome;
        try {
            $this->mutation->executeUsers($request, 'identity.users.create', function () use ($fields, $hash, $candidate): void {
                $this->writer->create($fields, $hash, $candidate);
            }, $outcome);
        } finally {
            $this->avatars->finish($candidate, null, $outcome->fileOutcome());
        }
    }
}
