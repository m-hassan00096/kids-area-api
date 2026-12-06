<?php

namespace Modules\Activities\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Modules\Activities\Support\ActivityClassInput;

final class MaterializeActivityClassRequest extends FormRequest
{
    private array $fields = [];

    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [];
    }

    public function validationData(): array
    {
        return $this->fields = ActivityClassInput::store($this);
    }

    public function fields(): array
    {
        return $this->fields;
    }
}
