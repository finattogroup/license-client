<?php

declare(strict_types=1);

namespace Finatto\LicenseClient\Tests;

use Finatto\LicenseClient\Facades\FinattoAccess;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;

final class AlertsTest extends TestCase
{
    private const PREFIX = 'finatto-access';

    /**
     * @return list<string>
     */
    private function alerts(string $level): array
    {
        return array_values(array_filter($this->logged($level), fn (string $line): bool => str_contains($line, self::PREFIX)));
    }

    /**
     * Ambientes já checados hoje, para a execução não ser "a primeira do dia".
     *
     * @return list<Workspace>
     */
    private function checkedToday(int $count): array
    {
        $workspaces = $this->makeWorkspaces($count);

        foreach ($workspaces as $workspace) {
            $this->addAnsweredRecord($workspace, $this->answer(), 'observe', ['checked_at' => now()->toDateTimeString()]);
        }

        return $workspaces;
    }

    // ------------------------------------------------------- erros novos

    #[Test]
    public function new_errors_are_reported_in_one_aggregated_line_with_ids_and_reasons(): void
    {
        [$a, $b, $ok] = $this->checkedToday(3);
        $this->financeiroRepliesPerWorkspace([
            $a->id => new \Illuminate\Http\Client\ConnectionException('fora'),
            $b->id => ['active' => 'x'],
            $ok->id => ['active' => true, 'modules' => ['tires' => true]],
        ]);

        FinattoAccess::sync();

        $errors = $this->alerts('error');
        $this->assertCount(1, $errors, 'Uma linha agregada por execução.');
        $this->assertStringContainsString((string) $a->id, $errors[0]);
        $this->assertStringContainsString((string) $b->id, $errors[0]);
        $this->assertStringContainsString($this->text($this->row($a)['last_error']), $errors[0]);
        $this->assertStringContainsString($this->text($this->row($b)['last_error']), $errors[0]);
        $this->assertNoSecretLeaked();
    }

    #[Test]
    public function an_error_that_repeats_does_not_warn_again(): void
    {
        $this->checkedToday(2);
        $this->financeiroIsDown();

        FinattoAccess::sync();
        FinattoAccess::sync();
        FinattoAccess::sync();

        $this->assertCount(1, $this->alerts('error'));
    }

    #[Test]
    public function an_error_that_changes_warns_again(): void
    {
        $this->checkedToday(1);
        $this->financeiroIsDown();
        FinattoAccess::sync();
        $this->assertCount(1, $this->alerts('error'));

        $this->financeiroReplies(['message' => 'Chave não aceita.'], 401);
        FinattoAccess::sync();

        $this->assertCount(2, $this->alerts('error'));
    }

    #[Test]
    public function an_error_that_comes_back_after_a_good_answer_is_new_again(): void
    {
        $this->checkedToday(1);
        $this->financeiroIsDown();
        FinattoAccess::sync();

        $this->financeiroReplies(['active' => true, 'modules' => ['tires' => true]]);
        FinattoAccess::sync();
        $this->assertCount(1, $this->alerts('error'), 'Resposta boa não avisa erro.');

        $this->financeiroIsDown();
        FinattoAccess::sync();

        $this->assertCount(2, $this->alerts('error'));
    }

    #[Test]
    public function a_run_without_errors_logs_no_error(): void
    {
        $this->checkedToday(2);
        $this->financeiroReplies(['active' => true, 'modules' => ['tires' => true]]);

        FinattoAccess::sync();

        $this->assertSame([], $this->logged('error'));
        $this->assertSame([], $this->logged('critical'));
    }

    // ------------------------------------------------------ perdas retidas

    #[Test]
    public function newly_held_losses_are_reported_once_as_critical_with_their_ids(): void
    {
        $workspaces = $this->checkedToday(4);
        $this->financeiroRepliesToAll($workspaces, $this->answer(false));

        FinattoAccess::sync();

        $critical = $this->alerts('critical');
        $this->assertCount(1, $critical);
        foreach ($workspaces as $workspace) {
            $this->assertStringContainsString((string) $workspace->id, $critical[0]);
        }

        FinattoAccess::sync();
        $this->assertCount(1, $this->alerts('critical'), 'Retida de antes não é recém-retida.');
    }

    #[Test]
    public function a_later_newly_held_loss_is_reported_on_its_own(): void
    {
        $workspaces = $this->checkedToday(4);
        $this->financeiroRepliesToAll($workspaces, $this->answer(false));
        FinattoAccess::sync();
        [$late] = $this->checkedToday(1);
        $this->financeiroRepliesToAll([...$workspaces, $late], $this->answer(false));

        FinattoAccess::sync();

        $critical = $this->alerts('critical');
        $this->assertCount(2, $critical);
        $this->assertStringContainsString((string) $late->id, $critical[1]);
    }

    #[Test]
    public function applied_losses_under_the_limit_are_not_critical(): void
    {
        $workspaces = $this->checkedToday(3);
        $this->financeiroRepliesToAll($workspaces, $this->answer(false));

        FinattoAccess::sync();

        $this->assertSame([], $this->logged('critical'));
    }

    // -------------------------------------------------- lembrete diário

    private function pendingHold(): void
    {
        $this->addAnsweredRecord(null, $this->answer(), 'observe', ['held' => $this->answer(false), 'checked_at' => now()->subDay()->toDateTimeString()]);
        $this->financeiroReplies($this->answer(false));
    }

    #[Test]
    public function the_first_run_of_the_day_reminds_of_a_running_emergency(): void
    {
        $this->addAnsweredRecord(null, $this->answer(), 'observe', ['checked_at' => now()->subDay()->toDateTimeString()]);
        FinattoAccess::release('Ana', 'Financeiro fora do ar');
        $this->financeiroReplies($this->answer());

        FinattoAccess::sync();

        $this->assertNotEmpty($this->alerts('warning'));
    }

    #[Test]
    public function the_first_run_of_the_day_reminds_of_pending_held_losses(): void
    {
        $this->pendingHold();

        FinattoAccess::sync();

        $this->assertNotEmpty($this->alerts('warning'));
    }

    #[Test]
    public function the_reminder_comes_once_a_day(): void
    {
        $this->pendingHold();
        FinattoAccess::release('Ana', 'Teste');

        FinattoAccess::sync();
        $first = count($this->alerts('warning'));
        FinattoAccess::sync();
        FinattoAccess::sync();

        $this->assertGreaterThan(0, $first);
        $this->assertCount($first, $this->alerts('warning'), 'Mais execuções no mesmo dia não lembram de novo.');

        $this->travel(1)->day();
        FinattoAccess::sync();

        $this->assertGreaterThan($first, count($this->alerts('warning')), 'No dia seguinte lembra de novo.');
    }

    #[Test]
    public function there_is_no_reminder_when_nothing_is_pending(): void
    {
        $this->addAnsweredRecord(null, $this->answer(), 'observe', ['checked_at' => now()->subDay()->toDateTimeString()]);
        $this->financeiroReplies($this->answer());

        FinattoAccess::sync();

        $this->assertSame([], $this->alerts('warning'));
    }

    #[Test]
    public function a_row_already_checked_today_means_it_is_not_the_first_run(): void
    {
        $this->addAnsweredRecord(null, $this->answer(), 'observe', ['held' => $this->answer(false), 'checked_at' => now()->toDateTimeString()]);
        FinattoAccess::release('Ana', 'Teste');
        $this->financeiroReplies($this->answer(false));

        FinattoAccess::sync();

        $this->assertSame([], $this->alerts('warning'));
    }

    #[Test]
    public function the_reminder_does_not_leak_the_key(): void
    {
        $this->pendingHold();
        DB::table('finatto_access')->update(['key' => \Illuminate\Support\Facades\Crypt::encryptString(self::KEY)]);

        FinattoAccess::sync();

        $this->assertNoSecretLeaked();
    }
}
