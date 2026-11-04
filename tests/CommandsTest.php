<?php

declare(strict_types=1);

namespace Finatto\LicenseClient\Tests;

use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Testing\PendingCommand;
use PHPUnit\Framework\Attributes\Test;

final class CommandsTest extends TestCase
{
    #[Test]
    public function it_activates_validates_and_shows_the_key_from_the_console(): void
    {
        $this->respondWithToken('activate', $this->signedToken());
        $this->respondWithToken('validate', $this->signedToken());

        $this->command('finatto-key:activate', ['owner' => '1', 'key' => self::SERIAL, 'document' => self::DOCUMENT])
            ->expectsOutputToContain('ativada')
            ->assertSuccessful();
        $this->command('finatto-key:validate')->expectsOutputToContain('1 chaves validadas, 0 com erro')->assertSuccessful();
        $this->command('finatto-key:status')->expectsOutputToContain('MemphisLab')->assertSuccessful();
    }

    #[Test]
    public function it_reports_a_refused_activation_without_a_stack_trace(): void
    {
        $this->respond('activate', ['error' => 'key_not_found', 'message' => 'Chave não encontrada.'], 404);

        $this->command('finatto-key:activate', ['owner' => '1', 'key' => self::SERIAL, 'document' => self::DOCUMENT])
            ->expectsOutputToContain('key_not_found')
            ->assertFailed();
    }

    #[Test]
    public function it_schedules_the_daily_validation(): void
    {
        $events = $this->app?->make(Schedule::class)->events() ?? [];
        $commands = array_map(fn (Event $event): string => (string) $event->command, $events);

        $this->assertNotEmpty(array_filter($commands, fn (string $command): bool => str_contains($command, 'finatto-key:validate')));
    }

    /**
     * @param  array<string, string>  $parameters
     */
    private function command(string $command, array $parameters = []): PendingCommand
    {
        $pending = $this->artisan($command, $parameters);
        $this->assertInstanceOf(PendingCommand::class, $pending);

        return $pending;
    }
}
