<?php

namespace App\Http\Requests\Api\V1\Clinic\Settings;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

class UpdatePrescriptionTemplateRequest extends FormRequest
{
    private const MAX_JSON_BYTES = 131072;

    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'layout_mode' => ['sometimes', 'string', 'in:standard_flow,freeform_canvas'],
            'mode' => ['required', 'string', 'in:letterhead,builtin,custom_image'],
            'paper_size' => ['required', 'string', 'in:A5,A4,A3'],
            'margins' => ['nullable', 'array', 'max:4'],
            'margins.top_cm' => ['nullable', 'numeric', 'min:0', 'max:30'],
            'margins.bottom_cm' => ['nullable', 'numeric', 'min:0', 'max:25'],
            'margins.left_cm' => ['nullable', 'numeric', 'min:0', 'max:15'],
            'margins.right_cm' => ['nullable', 'numeric', 'min:0', 'max:15'],
            'freeform_layout' => ['nullable', 'array', 'max:10'],
            'template_id' => ['nullable', 'string', 'max:100'],
            'body_layout' => ['sometimes', 'string', 'in:columns,stacked'],
            'standard_flow_layout' => ['sometimes', 'string', 'in:side_by_side,stacked'],
            'vitals_direction' => ['sometimes', 'string', 'in:horizontal,vertical'],
            'font_size' => ['sometimes', 'string', 'in:xs,sm,md,base,lg,xl,2xl,3xl'],
            'primary_color' => ['nullable', 'string', 'max:30'],
            'show_diagnosis' => ['sometimes', 'boolean'],
            'show_vitals' => ['sometimes', 'boolean'],
            'show_refraction' => ['sometimes', 'boolean'],
            'show_borders' => ['sometimes', 'boolean'],
            'show_element_backgrounds' => ['sometimes', 'boolean'],
            'show_qr' => ['sometimes', 'boolean'],
            'show_rx_code' => ['sometimes', 'boolean'],
            'auto_print' => ['sometimes', 'boolean'],
            'laser_contrast_opt' => ['sometimes', 'boolean'],
            'header_data' => ['nullable', 'array', 'max:12'],
            'header_data.title' => ['nullable', 'string', 'max:255'],
            'header_data.specialty' => ['nullable', 'string', 'max:255'],
            'header_data.degrees' => ['nullable', 'string', 'max:255'],
            'header_data.sub_specialties' => ['nullable', 'string', 'max:500'],
            'header_data.second_doctor' => ['nullable', 'array', 'max:5'],
            'header_data.second_doctor.name' => ['nullable', 'string', 'max:255'],
            'header_data.second_doctor.title' => ['nullable', 'string', 'max:255'],
            'header_data.second_doctor.degrees' => ['nullable', 'string', 'max:255'],
            'header_data.phones' => ['nullable', 'array', 'max:5'],
            'header_data.phones.*' => ['string', 'max:50'],
            'header_data.address' => ['nullable', 'string', 'max:500'],
            'footer_data' => ['nullable', 'array', 'max:10'],
            'footer_data.services' => ['nullable', 'string', 'max:500'],
            'footer_data.clinic_phones' => ['nullable', 'string', 'max:255'],
            'footer_data.doctor_phones' => ['nullable', 'string', 'max:255'],
            'footer_data.address' => ['nullable', 'string', 'max:500'],
            'doctor_override' => ['nullable', 'boolean'],
            'doctor_id' => ['nullable', 'string'],
            'image_path' => ['nullable', 'string', 'max:500', 'not_regex:/\.\./'],
            'guide_image_path' => ['nullable', 'string', 'max:500', 'not_regex:/\.\./'],
            'background_image' => ['nullable', 'string', 'max:500', 'not_regex:/\.\./'],
            'clear_image' => ['nullable', 'boolean'],
            'clear_guide_image' => ['nullable', 'boolean'],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            $encoded = json_encode($this->all(), JSON_UNESCAPED_UNICODE);
            if ($encoded === false || strlen($encoded) > self::MAX_JSON_BYTES) {
                $validator->errors()->add('freeform_layout', 'حجم بيانات قالب الروشتة يتجاوز الحد الأقصى المسموح به (128 كيلوبايت).');
            }

            $freeform = $this->input('freeform_layout');
            if (is_array($freeform)) {
                foreach ($freeform as $paperKey => $paperLayout) {
                    if (! is_array($paperLayout)) {
                        $validator->errors()->add("freeform_layout.{$paperKey}", 'يجب أن تكون بيانات التخطيط الحر مصفوفة صالحة.');

                        continue;
                    }

                    if (count($paperLayout) > 40) {
                        $validator->errors()->add("freeform_layout.{$paperKey}", 'عدد عناصر التخطيط الحر يتجاوز الحد الأقصى المسموح به.');
                    }

                    if (isset($paperLayout['elements']) && (! is_array($paperLayout['elements']) || count($paperLayout['elements']) > 40)) {
                        $validator->errors()->add("freeform_layout.{$paperKey}.elements", 'عدد العناصر في التخطيط الحر يتجاوز الحد الأقصى المسموح به.');
                    }
                }
            }
        });
    }
}
