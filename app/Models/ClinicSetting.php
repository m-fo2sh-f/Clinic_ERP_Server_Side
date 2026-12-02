<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ClinicSetting extends Model
{
    use HasFactory;

    protected $fillable = [
        'branch_id',
        'doctor_id',
        'queue_strategy',
        'avg_appointment_duration',
        'follow_up_window_days',
        'vitals_config',
        'prescription_template',
    ];

    protected function casts(): array
    {
        return [
            'vitals_config' => 'array',
            'prescription_template' => 'array',
            'avg_appointment_duration' => 'integer',
            'follow_up_window_days' => 'integer',
        ];
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    public function doctor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'doctor_id');
    }
}
