<?php

declare(strict_types=1);

namespace App\Http\Requests\Tenant\Attendance;

use App\Models\AttendancePolicy;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

abstract class AttendanceCaptureRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    protected function prepareForValidation(): void
    {
        $rawLiveness = $this->input('liveness_meta');

        if (is_string($rawLiveness) && $rawLiveness !== '' && json_validate($rawLiveness)) {
            $decoded = json_decode($rawLiveness, true);
            if (is_array($decoded)) {
                $this->merge(['liveness_meta' => $decoded]);
            }
        }
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    protected function captureRules(): array
    {
        return [
            'method' => ['required', 'string', Rule::in(AttendancePolicy::METHODS)],
            'latitude' => ['nullable', 'numeric', 'between:-90,90', 'required_with:longitude'],
            'longitude' => ['nullable', 'numeric', 'between:-180,180', 'required_with:latitude'],
            'accuracy_meters' => ['nullable', 'numeric', 'min:0', 'max:10000'],
            'is_mock_location' => ['sometimes', 'boolean'],
            'photo' => ['nullable', 'file', 'image', 'mimes:jpg,jpeg,png,webp', 'max:2048'],
            'device_fingerprint' => ['nullable', 'string', 'max:128'],
            'device_label' => ['nullable', 'string', 'max:150'],
            'kiosk_qr_token' => ['nullable', 'string', 'max:120'],
            'client_recorded_at' => ['nullable', 'date'],
            'notes' => ['nullable', 'string', 'max:500'],
            'liveness_meta' => ['nullable', 'array'],
            'liveness_meta.passed' => ['sometimes', 'boolean'],
            'liveness_meta.confidence' => ['sometimes', 'numeric', 'between:0,1'],
            'liveness_meta.challenges' => ['sometimes', 'array'],
            'liveness_meta.challenges.*' => ['string', 'max:40'],
            'liveness_meta.duration_ms' => ['sometimes', 'integer', 'min:0', 'max:600000'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'method.required' => 'Metode presensi wajib dipilih.',
            'method.in' => 'Metode presensi tidak valid.',
            'latitude.numeric' => 'Koordinat lintang harus berupa angka.',
            'latitude.between' => 'Koordinat lintang harus berada di antara -90 hingga 90.',
            'latitude.required_with' => 'Koordinat lintang wajib diisi jika bujur disertakan.',
            'longitude.numeric' => 'Koordinat bujur harus berupa angka.',
            'longitude.between' => 'Koordinat bujur harus berada di antara -180 hingga 180.',
            'longitude.required_with' => 'Koordinat bujur wajib diisi jika lintang disertakan.',
            'accuracy_meters.numeric' => 'Akurasi GPS harus berupa angka.',
            'photo.file' => 'Swafoto harus berupa berkas yang valid.',
            'photo.image' => 'Swafoto harus berupa berkas gambar.',
            'photo.mimes' => 'Format swafoto hanya mendukung JPG, JPEG, PNG, atau WebP.',
            'photo.max' => 'Ukuran swafoto maksimal 2 MB.',
            'client_uuid.uuid' => 'Format client_uuid tidak valid.',
            'client_recorded_at.date' => 'Format waktu perangkat tidak valid.',
            'notes.max' => 'Catatan maksimal 500 karakter.',
            'liveness_meta.array' => 'Metadata liveness harus berupa objek JSON yang valid.',
            'kiosk_qr_token.string' => 'Format token QR Kiosk tidak valid.',
            'kiosk_qr_token.max' => 'Format token QR Kiosk melebihi panjang maksimal.',
        ];
    }
}
