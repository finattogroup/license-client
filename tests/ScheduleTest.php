<?php

declare(strict_types=1);

namespace Finatto\LicenseClient\Tests;

use Illuminate\Console\Scheduling\CallbackEvent;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Console\Kernel;
use PHPUnit\Framework\Attributes\Test;

/**
 * A configuração do agendamento. O que ele faz com os avisos do sync está em ScheduleRunTest.
 */
final class ScheduleTest extends TestCase
{
    private function syncEvent(): CallbackEvent
    {
        $schedule = $this->app?->make(Schedule::class);
        $this->assertInstanceOf(Schedule::class, $schedule);

        $events = array_values(array_filter($schedule->events(), fn (Event $event): bool => $event->getSummaryForDisplay() === 'access:sync'));
        $this->assertCount(1, $events, 'access:sync deve estar agendado uma única vez, com esse nome.');
        $this->assertInstanceOf(CallbackEvent::class, $events[0], 'Agendado com call(): o comando agendado teria a saída descartada.');

        return $events[0];
    }

    #[Test]
    public function the_sync_is_the_only_scheduled_entry_and_not_a_scheduled_command(): void
    {
        $schedule = $this->app?->make(Schedule::class);
        $this->assertInstanceOf(Schedule::class, $schedule);

        $this->assertCount(1, $schedule->events());
        $this->assertNull($this->syncEvent()->command);
    }

    #[Test]
    public function the_sync_runs_at_minute_three_of_every_ten(): void
    {
        $this->assertSame('3-59/10 * * * *', $this->syncEvent()->expression);
    }

    #[Test]
    public function the_sync_is_due_only_in_those_minutes(): void
    {
        $event = $this->syncEvent();
        $app = $this->app;
        $this->assertNotNull($app);

        foreach (['12:03', '12:13', '12:23', '12:33', '12:43', '12:53'] as $time) {
            $this->travelTo("2026-12-03 $time:00");
            $this->assertTrue($event->isDue($app), $time);
        }

        foreach (['12:00', '12:10', '12:20', '12:30', '12:40', '12:50', '12:04'] as $time) {
            $this->travelTo("2026-12-03 $time:00");
            $this->assertFalse($event->isDue($app), $time);
        }
    }

    #[Test]
    public function the_sync_does_not_run_in_the_background(): void
    {
        $this->assertFalse($this->syncEvent()->runInBackground);
    }

    #[Test]
    public function the_sync_does_not_overlap_and_the_lock_expires_after_fifteen_minutes(): void
    {
        $event = $this->syncEvent();

        $this->assertTrue($event->withoutOverlapping);
        $this->assertSame(15, $event->expiresAt);
    }

    #[Test]
    public function the_manual_command_still_exists(): void
    {
        $this->assertArrayHasKey('access:sync', $this->app?->make(Kernel::class)->all() ?? []);
    }
}
