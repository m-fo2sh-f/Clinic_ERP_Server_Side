<?php

namespace App\Http\Resources\Api\V1\Encounter;

use App\Http\Resources\Api\V1\Patient\PatientResource;
use BackedEnum;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class EncounterResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $user = $request->user();
        $isClinicalStaff = $user && method_exists($user, 'hasAnyRole')
            && $user->hasAnyRole(['doctor', 'clinic_owner']);
        $isEncounterDoctor = $user
            && $user->id !== null
            && $this->doctor_id !== null
            && (string) $user->id === (string) $this->doctor_id;

        return [
            'id' => $this->id,
            'branch_id' => $this->branch_id,
            'branch_name' => $this->whenLoaded('branch', fn () => $this->branch?->name),
            'patient_id' => $this->patient_id,
            'doctor_id' => $this->doctor_id,
            'doctor_name' => $this->whenLoaded('doctor', fn () => $this->doctor?->name),
            'appointment_id' => $this->appointment_id,
            'type' => $this->type?->value ?? $this->type,
            'status' => $this->status?->value ?? $this->status,
            'chief_complaint' => $this->when($isClinicalStaff, $this->chief_complaint),
            'clinical_examination' => $this->when($isClinicalStaff, $this->clinical_examination),
            'diagnosis' => $this->when($isClinicalStaff, $this->diagnosis),
            'vitals' => $this->when($isClinicalStaff, $this->vitals),
            'private_notes' => $this->when($isClinicalStaff && $isEncounterDoctor, $this->private_notes),
            'started_at' => $this->started_at?->toISOString(),
            'completed_at' => $this->completed_at?->toISOString(),
            'created_at' => $this->created_at?->toISOString(),
            'doctor' => $this->whenLoaded('doctor', fn () => $this->doctor ? [
                'id' => $this->doctor->id,
                'name' => $this->doctor->name,
            ] : null),
            'branch' => $this->whenLoaded('branch', fn () => $this->branch ? [
                'id' => $this->branch->id,
                'name' => $this->branch->name,
            ] : null),
            'patient' => $this->whenLoaded('patient', fn () => new PatientResource($this->patient)),
            'prescription' => $this->when(
                $isClinicalStaff && $this->relationLoaded('prescription'),
                fn () => $this->prescription ? [
                    'id' => $this->prescription->id,
                    'prescription_code' => $this->prescription->prescription_code,
                    'prescription_date' => $this->prescription->prescription_date,
                    'general_advice' => $this->prescription->general_advice,
                    'follow_up_date' => $this->prescription->follow_up_date,
                    'items' => $this->prescription->relationLoaded('items')
                        ? $this->prescription->items->map(fn ($item) => [
                            'id' => (string) $item->id,
                            'drug_id' => $item->drug_id ? (string) $item->drug_id : null,
                            'drug_name' => (string) $item->drug_name,
                            'dosage' => (string) ($item->dosage ?? ''),
                            'sort_order' => (int) ($item->sort_order ?? 0),
                        ])->values()->all()
                        : [],
                ] : null
            ),
            'invoice' => $this->whenLoaded('invoice', fn () => $this->invoice ? [
                'id' => $this->invoice->id,
                'invoice_number' => $this->invoice->invoice_number,
                'subtotal' => (float) $this->invoice->subtotal,
                'discount' => (float) $this->invoice->discount,
                'total' => (float) $this->invoice->total,
                'payment_status' => $this->invoice->payment_status?->value ?? $this->invoice->payment_status,
                'paid_at' => $this->invoice->paid_at?->toISOString(),
                'items' => $this->invoice->relationLoaded('items')
                    ? $this->invoice->items->map(fn ($item) => [
                        'id' => $item->id,
                        'invoice_id' => $item->invoice_id,
                        'service_id' => $item->service_id,
                        'item_name' => $item->item_name,
                        'name' => $item->item_name,
                        'unit_price' => (float) $item->unit_price,
                        'quantity' => (int) $item->quantity,
                        'total' => (float) $item->total,
                    ])->values()->all()
                    : [],
                'payments' => $this->invoice->relationLoaded('payments')
                    ? $this->invoice->payments->map(fn ($payment) => [
                        'id' => $payment->id,
                        'invoice_id' => $payment->invoice_id,
                        'cashier_id' => $payment->cashier_id,
                        'amount' => (float) $payment->amount,
                        'payment_method' => $payment->payment_method instanceof BackedEnum
                            ? $payment->payment_method->value
                            : (string) $payment->payment_method,
                        'transaction_reference' => $payment->transaction_reference,
                        'paid_at' => $payment->paid_at?->toISOString(),
                    ])->values()->all()
                    : [],
            ] : null),
        ];
    }
}
