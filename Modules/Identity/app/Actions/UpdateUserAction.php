<?php

namespace Modules\Identity\Actions;

use Illuminate\Http\Request;
use Modules\Identity\Models\User;
use Modules\Identity\Services\Avatar\AvatarLifecycle;
use Modules\Identity\Services\Avatar\NormalizedAvatar;
use Modules\Identity\Services\IdentityAccessMutation;
use Modules\Identity\Services\StaffSession;
use Modules\Identity\Services\UserAccountWriter;
use Modules\Identity\Support\UsersMutationOutcome;
use SensitiveParameter;

final readonly class UpdateUserAction
{
    public function __construct(
        private IdentityAccessMutation $mutation,
        private UserAccountWriter $writer,
        private AvatarLifecycle $avatars,
        private StaffSession $sessions,
    ) {}

    public function execute(#[SensitiveParameter] Request $request, #[SensitiveParameter] array $fields, #[SensitiveParameter] ?NormalizedAvatar $image): void
    {
        $snapshot = $request->attributes->get('users_target');
        $binding = $request->attributes->get('staff_binding');
        abort_unless($snapshot instanceof User && is_object($binding), 403);
        $this->writer->protect($snapshot, (int) $binding->auth_user_id, $fields['isActive'], $fields['password'] !== null);

        $hash = $this->writer->hash($fields['password']);
        unset($fields['password']);
        $candidate = $image === null ? null : $this->avatars->stage($image);
        $outcome = new UsersMutationOutcome;
        $old = null;
        $selfRevoked = false;
        try {
            $this->mutation->executeUsers($request, 'identity.users.update', function (User $actor, User $target) use ($fields, $hash, $candidate, &$old, &$selfRevoked): void {
                $replaceAvatar = $candidate !== null || $fields['removeAvatar'];
                if ($replaceAvatar) {
                    $old = $target->avatar_key;
                }
                $selfRevoked = $this->writer->update($actor, $target, $fields, $hash, $replaceAvatar, $candidate);
            }, $outcome);
        } finally {
            $this->avatars->finish($candidate, $old, $outcome->fileOutcome());
        }
        if ($outcome->state === 'committed' && $selfRevoked) {
            $this->sessions->clearRevokedBrowser($request);
        }
    }
}
