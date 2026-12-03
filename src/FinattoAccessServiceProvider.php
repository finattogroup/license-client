<?php

declare(strict_types=1);

namespace Finatto\LicenseClient;

use Finatto\LicenseClient\Console\ReleaseCommand;
use Finatto\LicenseClient\Console\SyncCommand;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\ServiceProvider;

final class FinattoAccessServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(FinattoAccess::class);
        $this->app->scoped(AccessDecider::class);
    }

    public function boot(): void
    {
        $this->loadMigrationsFrom(__DIR__.'/../database/migrations');
        $this->commands([SyncCommand::class, ReleaseCommand::class]);

        $this->callAfterResolving(Schedule::class, function (Schedule $schedule): void {
            $schedule->command('access:sync')->everyTenMinutes()->withoutOverlapping(15)->runInBackground();
        });
    }
}
