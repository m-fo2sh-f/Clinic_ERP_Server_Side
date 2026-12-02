<?php

namespace App\Providers;

use App\Models\Appointment;
use App\Models\DoctorDrug;
use App\Models\Encounter;
use App\Models\LiveQueue;
use App\Models\Patient;
use App\Models\User;
use App\Observers\UserObserver;
use App\Policies\AppointmentPolicy;
use App\Policies\DoctorDrugPolicy;
use App\Policies\EncounterPolicy;
use App\Policies\LiveQueuePolicy;
use App\Policies\PatientPolicy;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        User::observe(UserObserver::class);

        Gate::policy(DoctorDrug::class, DoctorDrugPolicy::class);
        Gate::policy(Encounter::class, EncounterPolicy::class);
        Gate::policy(Appointment::class, AppointmentPolicy::class);
        Gate::policy(LiveQueue::class, LiveQueuePolicy::class);
        Gate::policy(Patient::class, PatientPolicy::class);

        RateLimiter::for('login', function (Request $request): array {
            $email = mb_strtolower(trim((string) $request->input('email', '')));
            $ip = (string) ($request->ip() ?? '0.0.0.0');

            return [
                Limit::perMinute(5)->by($email.'|'.$ip),
                Limit::perMinute(15)->by($ip),
            ];
        });
    }
}
