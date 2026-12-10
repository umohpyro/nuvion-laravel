<?php

declare(strict_types=1);

namespace Nuvion\Laravel;

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;
use Nuvion\Client;
use Nuvion\Laravel\Console\ScanCommand;
use Nuvion\Laravel\Http\WebhookController;

class NuvionServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/nuvion.php', 'nuvion');

        // Built on first use, so an app without keys still boots. The SDK refuses a missing key or environment.
        $this->app->singleton(Client::class, fn () => new Client([
            'api_key' => (string) config('nuvion.api_key'),
            'environment' => config('nuvion.environment'),
        ]));
        $this->app->singleton(Payments::class);
    }

    public function boot(): void
    {
        $this->loadMigrationsFrom(__DIR__.'/../database/migrations');

        // Outside the web group on purpose: no session or CSRF token, the signature is the check.
        if (! $this->app->routesAreCached()) {
            Route::post((string) config('nuvion.webhook_path'), WebhookController::class)->name('nuvion.webhook');
        }

        if ($this->app->runningInConsole()) {
            $this->publishes([__DIR__.'/../config/nuvion.php' => $this->app->configPath('nuvion.php')], 'nuvion-config');
            $this->commands([ScanCommand::class]);
            $this->callAfterResolving(Schedule::class, function (Schedule $schedule): void {
                $schedule->command(ScanCommand::class)->everyFiveMinutes()->withoutOverlapping();
            });
        }
    }
}
