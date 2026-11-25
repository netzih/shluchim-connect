<?php

namespace App\Providers;

use App\Services\InboxUpdates;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->scoped(InboxUpdates::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // Announce inbox changes once per request or command (after the response is sent) and once per queued job.
        $this->app->terminating(fn () => $this->app->make(InboxUpdates::class)->flush());
        Queue::after(fn () => $this->app->make(InboxUpdates::class)->flush());
        Queue::failing(fn () => $this->app->make(InboxUpdates::class)->flush());
    }
}
