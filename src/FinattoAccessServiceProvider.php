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
            // call(), não command(): a saída de um comando agendado vai para /dev/null e os avisos do sync sumiriam.
            // Minutos 3, 13, 23...: a chamada atrasa só as rotinas do mesmo minuto.
            $schedule->call(fn () => $this->app->make(FinattoAccess::class)->sync())
                ->name('access:sync')
                ->cron('3-59/10 * * * *')
                ->withoutOverlapping(15);
        });
    }
}
