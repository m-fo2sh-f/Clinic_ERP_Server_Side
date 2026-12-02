<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        if (! Schema::hasColumn('clinic_settings', 'follow_up_window_days')) {
            Schema::table('clinic_settings', function (Blueprint $table) {
                $table->unsignedSmallInteger('follow_up_window_days')->default(14)->after('avg_appointment_duration');
            });
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        if (Schema::hasColumn('clinic_settings', 'follow_up_window_days')) {
            Schema::table('clinic_settings', function (Blueprint $table) {
                $table->dropColumn('follow_up_window_days');
            });
        }
    }
};
