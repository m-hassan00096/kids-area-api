<?php

namespace Modules\Activities\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\ValidationException;
use Illuminate\Validation\Validator;
use Modules\Activities\Support\ActivityGroupInput;

final class ActivityGroupsIndexRequest extends FormRequest
{
    private array $criteria = [];

    public function authorize(): bool
    {
        return true;
    }

    public function validationData(): array
    {
        if ($this->getRealMethod() !== 'GET' || $this->getMethod() !== 'GET'
            || $this->getContent() !== '' || $this->files->count() !== 0) {
            return ['_invalid' => true];
        }

        return $this->query->all();
    }

    public function rules(): array
    {
        return [];
    }

    public function after(): array
    {
        return [function (Validator $validator): void {
            try {
                $this->criteria = ActivityGroupInput::index($validator->getData());
            } catch (ValidationException $failure) {
                foreach ($failure->errors() as $field => $messages) {
                    foreach ($messages as $message) {
                        $validator->errors()->add($field, $message);
                    }
                }
            }
        }];
    }

    public function criteria(): array
    {
        return $this->criteria;
    }
}
