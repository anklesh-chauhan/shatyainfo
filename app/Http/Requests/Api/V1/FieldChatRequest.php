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
