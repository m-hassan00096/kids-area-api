<?php

namespace Modules\Employees\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\ValidationException;
use Illuminate\Validation\Validator;

abstract class EmployeesWriteRequest extends FormRequest
{
    private array $fields = [];

    abstract protected function capabilities(): array;

    abstract protected function canonicalize(array $data): array;

    public function authorize(): bool
    {
        $context = request()->attributes->get('staff_context');

        return is_object(request()->attributes->get('staff_binding')) && is_array($context)
            && array_diff($this->capabilities(), $context['permissions'] ?? []) === [];
    }

    public function rules(): array
    {
        return [];
    }

    public function validationData(): array
    {
        return $this->attributes->get('employees_input', ['_invalid' => true]);
    }

    public function after(): array
    {
        return [function (Validator $validator): void {
            try {
                $this->fields = $this->canonicalize($validator->getData());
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
        return $this->fields;
    }

    protected function targetId(): int
    {
        $id = request()->attributes->get('employees_target_id');
        abort_unless(is_int($id) && $id > 0, 404);

        return $id;
    }
}
