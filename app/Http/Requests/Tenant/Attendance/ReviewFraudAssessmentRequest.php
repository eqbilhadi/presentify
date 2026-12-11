<?php

declare(strict_types=1);

namespace App\Http\Requests\Tenant\Attendance;

use App\Models\AttendanceFraudAssessment;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class ReviewFraudAssessmentRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'review_status' => [
                'required',
                'string',
                Rule::in([
                    AttendanceFraudAssessment::REVIEW_CONFIRMED_FRAUD,
                    AttendanceFraudAssessment::REVIEW_FALSE_POSITIVE,
                ]),
            ],
            'review_notes' => ['nullable', 'string', 'max:1000'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'review_status.required' => 'Keputusan tinjauan wajib dipilih.',
            'review_status.in' => 'Status tinjauan hanya boleh confirmed_fraud atau false_positive.',
            'review_notes.max' => 'Catatan tinjauan maksimal 1000 karakter.',
        ];
    }
}
