<?php

declare(strict_types=1);

namespace Finatto\LicenseClient;

use Finatto\LicenseClient\Console\ActivateKeyCommand;
use Finatto\LicenseClient\Console\KeyStatusCommand;
use Finatto\LicenseClient\Console\ValidateKeyCommand;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\ServiceProvider;

final class FinattoKeyServiceProvider extends ServiceProvider
{
    public const VALIDATE_DAILY_AT = '03:17';

    public function register(): void
    {
        $this->app->singleton(TokenVerifier::class, fn (): TokenVerifier => new TokenVerifier(FinattoKey::ISSUER));
        $this->app->singleton(FinattoKey::class);
    }

    public function boot(): void
    {
        $this->loadMigrationsFrom(__DIR__.'/../database/migrations');

        if (! $this->app->runningInConsole()) {
            return;
        }

        $this->commands([ActivateKeyCommand::class, ValidateKeyCommand::class, KeyStatusCommand::class]);

        $this->callAfterResolving(Schedule::class, function (Schedule $schedule): void {
            $schedule->command('finatto-key:validate')->dailyAt(self::VALIDATE_DAILY_AT);
        });
    }
}
