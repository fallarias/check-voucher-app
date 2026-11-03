<?php

namespace App\Providers;

use App\Support\SecurityLogger;
use Illuminate\Auth\Events\Login;
use Illuminate\Auth\Events\Logout;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Vite;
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
        Vite::prefetch(concurrency: 3);

        Event::listen(Login::class, function (Login $e) {
            if (! request()->isMethod('post')) return; // skips "remember me" cookie restores
            try {
                SecurityLogger::login($e->user->getAuthIdentifier());
            } catch (\Throwable $ex) {
                report($ex);
            }
        });

        Event::listen(Logout::class, function (Logout $e) {
            if (! $e->user) return;
            try {
                SecurityLogger::logout($e->user->getAuthIdentifier());
            } catch (\Throwable $ex) {
                report($ex);
            }
        });
    }
}
