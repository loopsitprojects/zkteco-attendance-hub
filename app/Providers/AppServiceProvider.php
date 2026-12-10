<?php

namespace App\Providers;

use App\Models\User;
use App\Services\ActivityLog;
use Illuminate\Auth\Events\Failed;
use Illuminate\Auth\Events\Login;
use Illuminate\Auth\Events\Logout;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Event;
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
        // A terminal checks in every 10 seconds and uploads in bursts; this only stops floods.
        RateLimiter::for('adms', fn (Request $request) => Limit::perMinute(300)->by($request->ip()));

        // Sign-ins, sign-outs and wrong passwords go to the activity log.
        Event::listen(Login::class, function (Login $event) {
            if ($event->user instanceof User) {
                ActivityLog::record('auth', 'auth.login', $event->remember ? 'Signed in (remembered on this device)' : 'Signed in', user: $event->user);
            }
        });
        Event::listen(Logout::class, function (Logout $event) {
            if ($event->user instanceof User) {
                ActivityLog::record('auth', 'auth.logout', 'Signed out', user: $event->user);
            }
        });
        Event::listen(Failed::class, function (Failed $event) {
            $email = (string) ($event->credentials['email'] ?? '');
            ActivityLog::record('auth', 'auth.failed', "Wrong email or password for {$email}", ['email' => $email], user: false);
        });
    }
}
