<?php

declare(strict_types=1);

namespace App\Http\Requests\Api\V1\Clinic\Settings;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

class UpdateVitalsConfigRequest extends FormRequest
{
    private const MAX_JSON_BYTES = 65536;

    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'doctor_id' => ['nullable', 'string'],
            'refraction_card_enabled' => ['sometimes', 'boolean'],
            'enable_refraction' => ['sometimes', 'boolean'],
            'enabled_keys' => ['sometimes', 'array', 'max:40'],
            'enabled_keys.*' => ['string', 'max:100', 'regex:/^[a-zA-Z0-9_]+$/'],
            'custom_vitals' => ['sometimes', 'array', 'max:25'],
            'custom_vitals.*.key' => ['required_with:custom_vitals', 'string', 'max:100', 'regex:/^[a-zA-Z0-9_]+$/'],
            'custom_vitals.*.label' => ['required_with:custom_vitals', 'string', 'max:255'],
            'custom_vitals.*.label_en' => ['nullable', 'string', 'max:255'],
            'custom_vitals.*.unit' => ['nullable', 'string', 'max:50'],
            'custom_vitals.*.placeholder' => ['nullable', 'string', 'max:255'],
            'fields' => ['sometimes', 'array', 'max:50'],
            'fields.*.key' => ['required_with:fields', 'string', 'max:100', 'regex:/^[a-zA-Z0-9_]+$/'],
            'fields.*.label' => ['required_with:fields', 'string', 'max:255'],
            'fields.*.label_en' => ['nullable', 'string', 'max:255'],
            'fields.*.unit' => ['nullable', 'string', 'max:50'],
            'fields.*.type' => ['nullable', 'string', 'max:50'],
            'fields.*.is_enabled' => ['sometimes', 'boolean'],
            'fields.*.show_in_prescription' => ['sometimes', 'boolean'],
            'fields.*.is_custom' => ['sometimes', 'boolean'],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            $encoded = json_encode($this->all(), JSON_UNESCAPED_UNICODE);
            if ($encoded === false || strlen($encoded) > self::MAX_JSON_BYTES) {
                $validator->errors()->add('fields', 'حجم بيانات إعدادات العلامات الحيوية يتجاوز الحد المسموح به (64 كيلوبايت).');
            }
        });
    }
}
