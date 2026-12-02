<?php

declare(strict_types=1);

namespace App\Observers;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class UserObserver
{
    /**
     * Immediately revoke all Sanctum tokens and database sessions when a user account is deactivated.
     */
    public function updated(User $user): void
    {
        if ($user->wasChanged('is_active') && ! (bool) $user->is_active) {
            if (method_exists($user, 'tokens')) {
                $user->tokens()->delete();
            }

            if (config('session.driver') === 'database') {
                $sessionTable = config('session.table', 'sessions');
                $connection = config('session.connection') ?: $user->getConnectionName();
                if (Schema::connection($connection)->hasTable($sessionTable)) {
                    DB::connection($connection)->table($sessionTable)->where('user_id', $user->id)->delete();
                }
            }
        }
    }
}
