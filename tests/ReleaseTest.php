<?php

declare(strict_types=1);

namespace Finatto\LicenseClient\Tests;

use Finatto\LicenseClient\Facades\FinattoAccess;
use Finatto\LicenseClient\Models\AccessRelease;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Component\Console\Command\Command;

final class ReleaseTest extends TestCase
{
    /**
     * @return list<array<mixed>>
     */
    private function releases(): array
    {
        return array_values(array_map(fn (object $row): array => (array) $row, DB::table('finatto_access_releases')->orderBy('id')->get()->all()));
    }

    private function blockEveryone(int $extra = 2): void
    {
        $this->addAnsweredRecord(null, $this->answer(false), 'block_modules');

        foreach ($this->makeWorkspaces($extra) as $workspace) {
            $this->addAnsweredRecord($workspace, $this->answer(false), 'block_suspended');
        }
    }

    // ---------------------------------------------------------------- código

    #[Test]
    public function the_emergency_records_who_when_and_why_and_lets_everyone_in(): void
    {
        $this->blockEveryone();
        $this->assertNull(FinattoAccess::currentRelease());
        $this->assertFalse(FinattoAccess::allows($this->workspace));

        FinattoAccess::release('Ana', 'Financeiro fora do ar');

        $current = FinattoAccess::currentRelease();
        $this->assertInstanceOf(AccessRelease::class, $current);
        $this->assertSame('Ana', $current->started_by);
        $this->assertSame('Financeiro fora do ar', $current->reason);
        $this->assertToday($current->started_at);
        $this->assertNull($current->ended_by);
        $this->assertNull($current->ended_at);
        $this->assertCount(1, $this->releases());
        $this->assertTrue(FinattoAccess::allows($this->workspace));
        $this->assertTrue(FinattoAccess::allows($this->workspace, 'tires'));
    }

    #[Test]
    public function the_emergency_lets_in_every_row_without_changing_any_of_them(): void
    {
        $this->blockEveryone();
        $before = DB::table('finatto_access')->orderBy('id')->get()->map(fn (object $r): array => (array) $r)->all();

        FinattoAccess::release('Ana', 'Teste');

        $this->assertSame($before, DB::table('finatto_access')->orderBy('id')->get()->map(fn (object $r): array => (array) $r)->all());
        foreach (DB::table('finatto_access')->pluck('owner_id') as $owner) {
            $this->assertTrue(FinattoAccess::allows($this->text($owner)));
        }
    }

    #[Test]
    public function ending_the_emergency_records_who_and_when_and_blocking_returns(): void
    {
        $this->blockEveryone();
        FinattoAccess::release('Ana', 'Financeiro fora do ar');

        FinattoAccess::endRelease('Bia');

        $this->assertNull(FinattoAccess::currentRelease());
        $row = $this->releases()[0];
        $this->assertSame('Ana', $row['started_by']);
        $this->assertSame('Bia', $row['ended_by']);
        $this->assertToday($row['ended_at']);
        $this->assertFalse(FinattoAccess::allows($this->workspace));
    }

    #[Test]
    public function ending_closes_every_open_emergency(): void
    {
        $now = now()->toDateTimeString();
        DB::table('finatto_access_releases')->insert(['started_by' => 'Ana', 'reason' => 'a', 'started_at' => $now]);
        DB::table('finatto_access_releases')->insert(['started_by' => 'Caio', 'reason' => 'b', 'started_at' => $now]);
        DB::table('finatto_access_releases')->insert(['started_by' => 'Dora', 'reason' => 'c', 'started_at' => $now, 'ended_by' => 'Eva', 'ended_at' => '2026-01-01 10:00:00']);

        FinattoAccess::endRelease('Bia');

        $this->assertNull(FinattoAccess::currentRelease());
        $rows = $this->releases();
        $this->assertSame('Bia', $rows[0]['ended_by']);
        $this->assertSame('Bia', $rows[1]['ended_by']);
        $this->assertSame('Eva', $rows[2]['ended_by'], 'A já encerrada não muda.');
        $this->assertSame('2026-01-01 10:00:00', $rows[2]['ended_at']);
    }

    #[Test]
    public function ending_with_nothing_open_changes_nothing(): void
    {
        FinattoAccess::endRelease('Bia');

        $this->assertSame([], $this->releases());
        $this->assertNull(FinattoAccess::currentRelease());
    }

    #[Test]
    public function the_emergency_works_with_the_financeiro_down_and_no_request_is_made(): void
    {
        $this->blockEveryone();
        $this->financeiroIsDown();

        FinattoAccess::release('Ana', 'Financeiro fora do ar');
        $this->assertTrue(FinattoAccess::allows($this->workspace));
        FinattoAccess::endRelease('Ana');
        $this->assertFalse(FinattoAccess::allows($this->workspace));

        Http::assertNothingSent();
    }

    #[Test]
    public function the_emergency_needs_no_rows(): void
    {
        FinattoAccess::release('Ana', 'Teste');

        $this->assertNotNull(FinattoAccess::currentRelease());
        $this->assertTrue(FinattoAccess::allows($this->workspace));
    }

    #[Test]
    public function a_sync_during_the_emergency_reports_not_enforcing(): void
    {
        $this->addAnsweredRecord(null, $this->answer(), 'block_modules');
        FinattoAccess::release('Ana', 'Teste');
        $this->financeiroReplies($this->answer());

        FinattoAccess::sync();

        Http::assertSent(fn (Request $request): bool => data_get($request->data(), 'report.enforcing') === false);
    }

    // --------------------------------------------------------------- comando

    #[Test]
    public function the_command_turns_the_emergency_on_with_options(): void
    {
        $this->blockEveryone();

        $tester = $this->runCommand('access:release', ['--by' => 'Ana', '--reason' => 'Financeiro fora do ar']);

        $this->assertSame(Command::SUCCESS, $tester->getStatusCode());
        $current = FinattoAccess::currentRelease();
        $this->assertNotNull($current);
        $this->assertSame('Ana', $current->started_by);
        $this->assertSame('Financeiro fora do ar', $current->reason);
        $this->assertTrue(FinattoAccess::allows($this->workspace));
    }

    #[Test]
    public function the_command_turns_it_off_with_off(): void
    {
        $this->blockEveryone();
        FinattoAccess::release('Ana', 'Teste');

        $tester = $this->runCommand('access:release', ['--off' => true, '--by' => 'Bia']);

        $this->assertSame(Command::SUCCESS, $tester->getStatusCode());
        $this->assertNull(FinattoAccess::currentRelease());
        $this->assertSame('Bia', $this->releases()[0]['ended_by']);
        $this->assertFalse(FinattoAccess::allows($this->workspace));
    }

    #[Test]
    public function the_command_works_with_the_financeiro_down(): void
    {
        $this->financeiroIsDown();

        $tester = $this->runCommand('access:release', ['--by' => 'Ana', '--reason' => 'Fora do ar']);

        $this->assertSame(Command::SUCCESS, $tester->getStatusCode());
        Http::assertNothingSent();
    }

    #[Test]
    public function the_command_asks_for_what_is_missing_when_interactive(): void
    {
        $tester = $this->runCommand('access:release', [], ['Ana', 'Financeiro fora do ar'], interactive: true);

        $this->assertSame(Command::SUCCESS, $tester->getStatusCode());
        $current = FinattoAccess::currentRelease();
        $this->assertNotNull($current);
        $this->assertSame('Ana', $current->started_by);
        $this->assertSame('Financeiro fora do ar', $current->reason);
    }

    #[Test]
    public function the_command_asks_only_for_the_reason_when_by_was_given(): void
    {
        $tester = $this->runCommand('access:release', ['--by' => 'Ana'], ['Financeiro fora do ar'], interactive: true);

        $this->assertSame(Command::SUCCESS, $tester->getStatusCode());
        $current = FinattoAccess::currentRelease();
        $this->assertNotNull($current);
        $this->assertSame('Ana', $current->started_by);
        $this->assertSame('Financeiro fora do ar', $current->reason);
    }

    #[Test]
    public function the_command_asks_who_is_turning_it_off_when_interactive(): void
    {
        FinattoAccess::release('Ana', 'Teste');

        $tester = $this->runCommand('access:release', ['--off' => true], ['Bia'], interactive: true);

        $this->assertSame(Command::SUCCESS, $tester->getStatusCode());
        $this->assertNull(FinattoAccess::currentRelease());
        $this->assertSame('Bia', $this->releases()[0]['ended_by']);
    }

    #[Test]
    public function without_interaction_and_without_data_the_command_fails_and_names_the_options(): void
    {
        $tester = $this->runCommand('access:release');

        $this->assertSame(Command::FAILURE, $tester->getStatusCode());
        $this->assertStringContainsString('--by', $tester->getDisplay());
        $this->assertStringContainsString('--reason', $tester->getDisplay());
        $this->assertSame([], $this->releases());
        $this->assertNull(FinattoAccess::currentRelease());
    }

    #[Test]
    public function without_interaction_a_missing_reason_is_named(): void
    {
        $tester = $this->runCommand('access:release', ['--by' => 'Ana']);

        $this->assertSame(Command::FAILURE, $tester->getStatusCode());
        $this->assertStringContainsString('--reason', $tester->getDisplay());
        $this->assertSame([], $this->releases());
    }

    #[Test]
    public function without_interaction_turning_off_without_by_fails_and_names_it(): void
    {
        FinattoAccess::release('Ana', 'Teste');

        $tester = $this->runCommand('access:release', ['--off' => true]);

        $this->assertSame(Command::FAILURE, $tester->getStatusCode());
        $this->assertStringContainsString('--by', $tester->getDisplay());
        $this->assertNotNull(FinattoAccess::currentRelease(), 'Continua ligada.');
    }

    #[Test]
    public function the_sync_command_runs_a_sync(): void
    {
        $this->addAnsweredRecord();
        $this->financeiroReplies(['active' => true, 'modules' => ['tires' => true]]);

        $tester = $this->runCommand('access:sync');

        $this->assertSame(Command::SUCCESS, $tester->getStatusCode());
        $this->assertSame(1, $this->requestCount());
        $this->assertSame(['active' => true, 'modules' => ['tires' => true]], $this->row()['answer']);
    }

    #[Test]
    public function the_sync_command_succeeds_even_when_the_financeiro_is_down(): void
    {
        $this->addAnsweredRecord();
        $this->financeiroIsDown();

        $tester = $this->runCommand('access:sync');

        $this->assertSame(Command::SUCCESS, $tester->getStatusCode());
        $this->assertSame($this->answer(), $this->row()['answer']);
    }
}
