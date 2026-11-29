<?php

namespace Modules\People\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\ValidationException;
use Illuminate\Validation\Validator;
use Symfony\Component\HttpFoundation\File\UploadedFile;

abstract class FamilyMutationRequest extends FormRequest
{
    private array $canonical = [];

    abstract protected function capability(): string;

    abstract protected function canonicalize(array $data): array;

    public function authorize(): bool
    {
        $context = request()->attributes->get('staff_context');

        return is_object(request()->attributes->get('staff_binding'))
            && is_array($context) && in_array($this->capability(), $context['permissions'] ?? [], true);
    }

    public function rules(): array
    {
        return [];
    }

    public function validationData(): array
    {
        return $this->attributes->get('family_input', ['_invalid' => true]);
    }

    public function after(): array
    {
        return [function (Validator $validator): void {
            try {
                $this->canonical = $this->canonicalize($validator->getData());
            } catch (ValidationException $failure) {
                foreach ($failure->errors() as $field => $messages) {
                    foreach ($messages as $message) {
                        $validator->errors()->add($field, $message);
                    }
                }
            }
        }];
    }

    public function fields(): array
    {
        return $this->canonical;
    }

    public function photo(): ?UploadedFile
    {
        $file = $this->files->get('photo');

        return $file instanceof UploadedFile ? $file : null;
    }

    protected function today(): string
    {
        return $this->attributes->get('family_today', now('Africa/Cairo')->toDateString());
    }
}
