<?php

namespace App\Providers;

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
        // Copie push des notifications in-app (sans effet tant que le push n'est pas configuré).
        \App\Models\InboxNotification::created(fn ($n) => \App\Support\Push::queue($n));
    }
}
