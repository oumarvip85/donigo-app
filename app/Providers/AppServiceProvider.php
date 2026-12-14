<?php

namespace App\Providers;

use App\Models\InboxNotification;
use App\Support\Push;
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
        InboxNotification::created(fn ($n) => Push::queue($n));
    }
}
