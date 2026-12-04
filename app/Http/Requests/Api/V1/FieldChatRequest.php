<?php

namespace App\Http\Requests\Api\V1;

use Illuminate\Foundation\Http\FormRequest;

class FieldChatRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->canAccessBusinessPage('View:TodaysTour') ?? false;
    }

    public function rules(): array
    {
        return [
            'message' => ['required', 'string', 'max:2000'],
            'report_mode' => ['sometimes', 'boolean'],
            'visit_mode' => ['sometimes', 'boolean'],
            'visit_stop' => ['sometimes', 'string', 'max:100'],
            'outcome_answer' => ['sometimes', 'string', 'max:2000', 'required_with:outcome_id'],
            'outcome_id' => ['sometimes', 'integer', 'min:1'],
            'ask_outcome' => ['sometimes', 'boolean'],
            'skip_outcome' => ['sometimes', 'boolean'],
            'revision' => ['sometimes', 'required', 'string', 'max:2000'],
            'visit_context' => ['sometimes', 'array:visit_outcome_id,next_follow_up_date'],
            'visit_context.visit_outcome_id' => ['sometimes', 'integer', 'min:1'],
            'visit_context.next_follow_up_date' => ['sometimes', 'date_format:Y-m-d', 'after_or_equal:today'],
        ];
    }

    public function messages(): array
    {
        return [
            'message.required' => 'Enter a question or a work note.',
            'message.max' => 'Keep your message under 2,001 characters.',
        ];
    }
}
