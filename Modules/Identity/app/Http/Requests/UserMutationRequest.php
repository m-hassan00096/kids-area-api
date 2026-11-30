<?php

namespace Modules\Identity\Http\Requests;

use App\Support\ApiResponse;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Illuminate\Validation\Validator;
use Modules\Identity\Models\User;
use Modules\Identity\Services\Avatar\AvatarImageNormalizer;
use Modules\Identity\Services\Avatar\NormalizedAvatar;
use Modules\Identity\Support\UserCredentialRules;
use Symfony\Component\HttpFoundation\File\UploadedFile;

abstract class UserMutationRequest extends FormRequest
{
    private array $fields = [];

    private ?NormalizedAvatar $image = null;

    abstract protected function updating(): bool;

    public function authorize(): bool
    {
        // Read trusted context from the original HTTP request.
        $binding = request()->attributes->get('staff_binding');
        $context = request()->attributes->get('staff_context');
        $permission = $this->updating() ? 'identity.users.update' : 'identity.users.create';
        if (! is_object($binding) || ! is_array($context) || ! in_array($permission, $context['permissions'] ?? [], true)) {
            return false;
        }
        if (! $this->updating()) {
            return true;
        }

        $target = $this->target();
        $actorId = (int) $binding->auth_user_id;
        $data = $this->validationData();

        return ! ($target->id === 1 && ($actorId !== 1 || ($data['isActive'] ?? null) === false))
            && ! ($actorId === $target->id && is_string($data['password'] ?? null) && $data['password'] !== '');
    }

    public function validationData(): array
    {
        return $this->isJson() ? $this->json()->all() : $this->request->all();
    }

    public function rules(): array
    {
        // Preserve whitespace in passwords; check exact types below.
        $rules = ['name' => ['present'], 'username' => ['present'], 'roleId' => ['present']];
        if ($this->updating()) {
            $rules += ['email' => ['present'], 'phone' => ['present'], 'isActive' => ['present']];
        } else {
            $rules += ['password' => ['present'], 'passwordConfirmation' => ['present']];
        }

        return $rules;
    }

    public function after(): array
    {
        return [function (Validator $validator): void {
            $data = $validator->getData();
            $invalid = static fn (string $field) => $validator->errors()->add($field, ApiResponse::text('api.errors.validation'));
            $allowed = ['name', 'username', 'email', 'phone', 'roleId', 'password', 'passwordConfirmation', 'avatar'];
            if ($this->updating()) {
                $allowed = [...$allowed, 'isActive', 'removeAvatar'];
            }
            if (array_diff(array_keys($data), $allowed) !== [] || $this->query->count() !== 0) {
                $invalid('request');
            }
            $name = $data['name'] ?? null;
            if (! is_string($name) || ! mb_check_encoding($name, 'UTF-8') || Str::trim($name) === '' || mb_strlen($name) > 255) {
                $invalid('name');
            }
            if (! UserCredentialRules::validUsername($data['username'] ?? null)) {
                $invalid('username');
            }
            $email = $data['email'] ?? null;
            $phone = $data['phone'] ?? null;
            if (! UserCredentialRules::validEmail($email)) {
                $invalid('email');
            }
            if ($phone !== null && (! is_string($phone) || preg_match('/\A[0-9]{11}\z/', $phone) !== 1)) {
                $invalid('phone');
            }
            $roleId = $data['roleId'] ?? null;
            if (! is_int($roleId) || $roleId < 1) {
                $invalid('roleId');
            }
            if ($this->updating() && ! is_bool($data['isActive'] ?? null)) {
                $invalid('isActive');
            }
            if (array_key_exists('removeAvatar', $data) && ! is_bool($data['removeAvatar'])) {
                $invalid('removeAvatar');
            }

            $password = $data['password'] ?? null;
            $confirmation = $data['passwordConfirmation'] ?? null;
            if ($this->updating() && ($password === null || $password === '')) {
                $password = null;
                if ($confirmation !== null && $confirmation !== '') {
                    $invalid('passwordConfirmation');
                }
            } else {
                if (! UserCredentialRules::validPassword($password)) {
                    $invalid('password');
                }
                if (! is_string($confirmation) || $confirmation !== $password) {
                    $invalid('passwordConfirmation');
                }
            }
            $files = $this->files->all();
            $file = $files['avatar'] ?? null;
            if (($files !== [] && (array_keys($files) !== ['avatar'] || ! $file instanceof UploadedFile))
                || ($data['avatar'] ?? null) !== null || (($data['removeAvatar'] ?? false) && $file !== null)) {
                $invalid('avatar');
            }
            if ($validator->errors()->isNotEmpty()) {
                return;
            }

            $target = $this->updating() ? $this->target() : null;
            UserCredentialRules::validateAvailability([
                'username' => $data['username'], 'email' => $email, 'phone' => $phone,
                'roleId' => $roleId, 'isActive' => $data['isActive'] ?? true,
            ], $target, $invalid);
            if ($validator->errors()->isNotEmpty()) {
                return;
            }

            if ($file instanceof UploadedFile) {
                try {
                    $this->image = app(AvatarImageNormalizer::class)->fromUpload($file);
                } catch (ValidationException) {
                    $invalid('avatar');

                    return;
                }
            }

            $this->fields = [
                'name' => Str::trim($name),
                'username' => $data['username'],
                'email' => $email,
                'phone' => $phone,
                'roleId' => $roleId,
                'password' => $password,
                'isActive' => $this->updating() ? $data['isActive'] : true,
                'removeAvatar' => $data['removeAvatar'] ?? false,
            ];
        }];
    }

    public function fields(): array
    {
        return $this->fields;
    }

    public function normalizedAvatar(): ?NormalizedAvatar
    {
        return $this->image;
    }

    private function target(): User
    {
        $target = request()->attributes->get('users_target');
        abort_unless($target instanceof User, 404);

        return $target;
    }
}
