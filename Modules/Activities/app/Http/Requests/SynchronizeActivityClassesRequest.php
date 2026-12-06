<?php

namespace Modules\Activities\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Modules\Activities\Support\ActivityClassInput;

final class SynchronizeActivityClassesRequest extends FormRequest
{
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
        return ActivityClassInput::bodyless($this, 'POST');
    }
}
