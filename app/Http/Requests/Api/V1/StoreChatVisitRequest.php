<?php

namespace App\Http\Requests\Api\V1;

use App\Services\Field\FieldChatVisitService;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreChatVisitRequest extends FormRequest
{
    public function authorize(): bool
    {
        return FieldChatVisitService::canLog($this->user());
    }

    public function rules(): array
    {
        return [
            'event_id' => ['required', 'uuid', Rule::in([$this->header('Idempotency-Key')])],
            'date' => ['required', 'date_format:Y-m-d'],
            'visit_stop' => ['required', 'string', 'max:100'],
            'remarks' => ['required', 'string', 'max:2000'],
            'visit_outcome_id' => ['sometimes', 'integer', 'exists:visit_outcomes,id'],
            'next_follow_up_date' => ['sometimes', 'date_format:Y-m-d', 'after_or_equal:date'],
        ];
    }

    public function messages(): array
    {
        return ['event_id.in' => 'Retry using the same visit note identifier.', 'visit_stop.required' => 'Choose the hospital first.',
            'remarks.required' => 'Enter the visit details before saving.'];
    }
}
