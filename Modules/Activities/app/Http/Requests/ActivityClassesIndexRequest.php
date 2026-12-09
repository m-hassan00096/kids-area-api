<?php

namespace Modules\Activities\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Modules\Activities\Support\ActivityClassInput;

final class ActivityClassesIndexRequest extends FormRequest
{
    private array $criteria = [];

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
        return $this->criteria = ActivityClassInput::index($this);
    }

    public function criteria(): array
    {
        return $this->criteria;
    }
}
