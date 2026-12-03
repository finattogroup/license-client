<?php

declare(strict_types=1);

namespace Finatto\LicenseClient\Tests;

use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use PHPUnit\Framework\Attributes\Test;

final class ScheduleTest extends TestCase
{
    private function syncEvent(): Event
    {
        $schedule = $this->app?->make(Schedule::class);
        $this->assertInstanceOf(Schedule::class, $schedule);

        $events = array_values(array_filter($schedule->events(), fn (Event $event): bool => str_contains((string) $event->command, 'access:sync')));
        $this->assertCount(1, $events, 'access:sync deve estar agendado uma única vez.');

        return $events[0];
    }

    #[Test]
    public function the_sync_runs_every_ten_minutes(): void
    {
        $this->assertSame('*/10 * * * *', $this->syncEvent()->expression);
    }

    #[Test]
    public function the_sync_runs_in_the_background(): void
    {
        $this->assertTrue($this->syncEvent()->runInBackground);
    }

    #[Test]
    public function the_sync_does_not_overlap_and_the_lock_expires_after_fifteen_minutes(): void
    {
        $event = $this->syncEvent();

        $this->assertTrue($event->withoutOverlapping);
        $this->assertSame(15, $event->expiresAt);
    }
}
