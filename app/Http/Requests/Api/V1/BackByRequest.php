<?php

namespace App\Http\Requests\Api\V1;

use Illuminate\Foundation\Http\FormRequest;

class BackByRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->canAccessBusinessPage('View:TodaysTour') ?? false;
    }

    public function rules(): array
    {
        return ['detail_id' => ['required', 'integer', 'min:1'], 'patch_id' => ['required', 'integer', 'min:1'],
            'doctor_id' => ['required', 'integer', 'min:1'], 'return_at' => ['required', 'date'],
            'follow_up_id' => ['nullable', 'integer', 'min:1']];
    }

    public function messages(): array
    {
        return ['return_at.date' => 'Choose a valid return time.', 'doctor_id.required' => 'Choose a doctor on today’s tour.'];
    }
}
