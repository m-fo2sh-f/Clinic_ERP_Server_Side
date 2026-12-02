<?php

declare(strict_types=1);

namespace App\Http\Resources\Api\V1\Billing;

use BackedEnum;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class InvoiceResource extends JsonResource
{
    /**
     * Transform the invoice resource into a strict, PHI-safe array contract.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $paymentStatus = $this->payment_status instanceof BackedEnum
            ? $this->payment_status->value
            : (string) $this->payment_status;

        return [
            'id' => $this->id,
            'invoice_number' => $this->invoice_number,
            'encounter_id' => $this->encounter_id,
            'appointment_id' => $this->appointment_id,
            'patient_id' => $this->patient_id,
            'branch_id' => $this->branch_id,
            'subtotal' => (float) $this->subtotal,
            'discount' => (float) $this->discount,
            'total' => (float) $this->total,
            'payment_status' => $paymentStatus,
            'paid_at' => $this->paid_at?->toIso8601String(),
            'notes' => $this->notes,
            'created_at' => $this->created_at?->toIso8601String(),
            'items' => $this->whenLoaded('items', function () {
                return $this->items->map(function ($item): array {
                    return [
                        'id' => $item->id,
                        'invoice_id' => $item->invoice_id,
                        'service_id' => $item->service_id,
                        'item_name' => $item->item_name,
                        'name' => $item->item_name,
                        'code' => $item->relationLoaded('service') ? $item->service?->code : null,
                        'unit_price' => (float) $item->unit_price,
                        'quantity' => (int) $item->quantity,
                        'total' => (float) $item->total,
                    ];
                })->values()->all();
            }),
            'payments' => $this->whenLoaded('payments', function () {
                return $this->payments->map(function ($payment): array {
                    $method = $payment->payment_method instanceof BackedEnum
                        ? $payment->payment_method->value
                        : (string) $payment->payment_method;

                    return [
                        'id' => $payment->id,
                        'invoice_id' => $payment->invoice_id,
                        'cashier_id' => $payment->cashier_id,
                        'amount' => (float) $payment->amount,
                        'payment_method' => $method,
                        'transaction_reference' => $payment->transaction_reference,
                        'paid_at' => $payment->paid_at?->toIso8601String(),
                        'cashier' => $this->when(
                            $payment->relationLoaded('cashier'),
                            fn () => $payment->cashier ? [
                                'id' => $payment->cashier->id,
                                'name' => $payment->cashier->name,
                            ] : null
                        ),
                    ];
                })->values()->all();
            }),
            'patient' => $this->whenLoaded('patient', function () {
                if (! $this->patient) {
                    return null;
                }

                return [
                    'id' => $this->patient->id,
                    'medical_number' => $this->patient->medical_number,
                    'name' => $this->patient->name,
                    'phone' => $this->patient->phone,
                    'age' => $this->patient->age,
                    'gender' => $this->patient->gender,
                    'blood_group' => $this->patient->blood_group,
                ];
            }),
            'appointment' => $this->whenLoaded('appointment', function () {
                if (! $this->appointment) {
                    return null;
                }

                $type = $this->appointment->type instanceof BackedEnum
                    ? $this->appointment->type->value
                    : $this->appointment->type;

                $status = $this->appointment->status instanceof BackedEnum
                    ? $this->appointment->status->value
                    : $this->appointment->status;

                return [
                    'id' => $this->appointment->id,
                    'branch_id' => $this->appointment->branch_id,
                    'doctor_id' => $this->appointment->doctor_id,
                    'appointment_time' => $this->appointment->appointment_time?->toIso8601String()
                        ?? (string) $this->appointment->appointment_time,
                    'type' => $type,
                    'status' => $status,
                    'doctor' => $this->when(
                        $this->appointment->relationLoaded('doctor'),
                        fn () => $this->appointment->doctor ? [
                            'id' => $this->appointment->doctor->id,
                            'name' => $this->appointment->doctor->name,
                        ] : null
                    ),
                ];
            }),
            'encounter' => $this->whenLoaded('encounter', function () {
                if (! $this->encounter) {
                    return null;
                }

                $type = $this->encounter->type instanceof BackedEnum
                    ? $this->encounter->type->value
                    : $this->encounter->type;

                $status = $this->encounter->status instanceof BackedEnum
                    ? $this->encounter->status->value
                    : $this->encounter->status;

                return [
                    'id' => $this->encounter->id,
                    'branch_id' => $this->encounter->branch_id,
                    'doctor_id' => $this->encounter->doctor_id,
                    'appointment_id' => $this->encounter->appointment_id,
                    'type' => $type,
                    'status' => $status,
                    'doctor' => $this->when(
                        $this->encounter->relationLoaded('doctor'),
                        fn () => $this->encounter->doctor ? [
                            'id' => $this->encounter->doctor->id,
                            'name' => $this->encounter->doctor->name,
                        ] : null
                    ),
                ];
            }),
            'branch' => $this->whenLoaded('branch', function () {
                if (! $this->branch) {
                    return null;
                }

                return [
                    'id' => $this->branch->id,
                    'name' => $this->branch->name,
                ];
            }),
        ];
    }
}
