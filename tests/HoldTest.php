<?php

declare(strict_types=1);

namespace Finatto\LicenseClient\Tests;

use Finatto\LicenseClient\Facades\FinattoAccess;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;

final class HoldTest extends TestCase
{
    /**
     * Cria ambientes já respondidos como "tudo liberado".
     *
     * @param  array<string, mixed>|null  $answer
     * @return list<Workspace>
     */
    private function environments(int $count, ?array $answer = null, string $mode = 'block_modules'): array
    {
        $workspaces = $this->makeWorkspaces($count);

        foreach ($workspaces as $workspace) {
            $this->addAnsweredRecord($workspace, $answer ?? $this->answer(), $mode);
        }

        return $workspaces;
    }

    /**
     * Resposta sem o módulo "tires", mas com o ambiente ainda ativo.
     *
     * @return array{active: bool, modules: array<string, bool>}
     */
    private function moduleLoss(): array
    {
        return ['active' => true, 'modules' => ['tires' => false, 'checklist' => true, 'maintenance' => false, 'fines' => false]];
    }

    // ------------------------------------------------------- até 3 passam

    #[Test]
    public function three_losses_in_one_run_are_all_applied(): void
    {
        $workspaces = $this->environments(3);
        $this->financeiroRepliesToAll($workspaces, $this->answer(false));

        FinattoAccess::sync();

        foreach ($workspaces as $workspace) {
            $row = $this->row($workspace);
            $this->assertSame($this->answer(false), $row['answer']);
            $this->assertNull($row['held']);
            $this->assertToday($row['lost_at']);
            $this->assertFalse(FinattoAccess::allows($workspace));
        }
        $this->assertCount(0, FinattoAccess::held());
    }

    #[Test]
    public function four_losses_at_once_hold_every_one_of_them(): void
    {
        $workspaces = $this->environments(4);
        $this->financeiroRepliesToAll($workspaces, $this->answer(false));

        FinattoAccess::sync();

        foreach ($workspaces as $workspace) {
            $row = $this->row($workspace);
            $this->assertSame($this->answer(false), $row['held']);
            $this->assertSame($this->answer(), $row['answer'], 'Nada foi cortado.');
            $this->assertNull($row['lost_at']);
            $this->assertTrue(FinattoAccess::allows($workspace), 'Ninguém perde acesso.');
            $this->assertTrue(FinattoAccess::allows($workspace, 'tires'));
        }
        $this->assertCount(4, FinattoAccess::held());
    }

    #[Test]
    public function held_lists_the_rows_with_a_held_answer(): void
    {
        $workspaces = $this->environments(4);
        $this->financeiroRepliesToAll($workspaces, $this->answer(false));
        FinattoAccess::sync();

        $held = FinattoAccess::held();

        $this->assertSame(
            array_map(fn (Workspace $w): string => (string) $w->id, $workspaces),
            $held->map(fn ($record): string => (string) $record->owner_id)->sort()->values()->all(),
        );
    }

    #[Test]
    public function three_module_losses_are_applied(): void
    {
        $workspaces = $this->environments(3);
        $this->financeiroRepliesToAll($workspaces, $this->moduleLoss());

        FinattoAccess::sync();

        foreach ($workspaces as $workspace) {
            $this->assertSame($this->moduleLoss(), $this->row($workspace)['answer']);
            $this->assertFalse(FinattoAccess::allows($workspace, 'tires'));
        }
    }

    #[Test]
    public function four_module_losses_are_held_exactly_like_suspensions(): void
    {
        $workspaces = $this->environments(4);
        $this->financeiroRepliesToAll($workspaces, $this->moduleLoss());

        FinattoAccess::sync();

        foreach ($workspaces as $workspace) {
            $this->assertSame($this->moduleLoss(), $this->row($workspace)['held']);
            $this->assertSame($this->answer(), $this->row($workspace)['answer']);
            $this->assertTrue(FinattoAccess::allows($workspace, 'tires'));
        }
    }

    #[Test]
    public function a_row_without_an_answer_counts_a_new_no_as_a_loss_and_stays_empty_when_held(): void
    {
        $workspaces = $this->makeWorkspaces(4);
        foreach ($workspaces as $workspace) {
            $this->addRecord($workspace, ['mode' => 'block_modules']);
        }
        $this->financeiroRepliesToAll($workspaces, $this->answer(false));

        FinattoAccess::sync();

        foreach ($workspaces as $workspace) {
            $row = $this->row($workspace);
            $this->assertNull($row['answer'], 'Resposta nula continua nula.');
            $this->assertSame($this->answer(false), $row['held']);
            $this->assertTrue(FinattoAccess::allows($workspace));
        }
    }

    #[Test]
    public function a_row_without_an_answer_gets_a_no_applied_when_under_the_limit(): void
    {
        $this->addRecord(null, ['mode' => 'block_modules']);
        $this->financeiroReplies($this->answer(false));

        FinattoAccess::sync();

        $this->assertSame($this->answer(false), $this->row()['answer']);
        $this->assertToday($this->row()['lost_at']);
    }

    // ------------------------------------------------ o dia e o conjunto

    #[Test]
    public function three_today_then_one_later_holds_only_the_new_one(): void
    {
        [$a, $b, $c, $d] = $this->environments(4);
        $this->financeiroRepliesPerWorkspace([
            $a->id => $this->answer(false), $b->id => $this->answer(false), $c->id => $this->answer(false), $d->id => $this->answer(),
        ]);
        FinattoAccess::sync();

        $this->travel(2)->hours();
        $this->financeiroRepliesToAll([$a, $b, $c, $d], $this->answer(false));
        FinattoAccess::sync();

        foreach ([$a, $b, $c] as $applied) {
            $this->assertSame($this->answer(false), $this->row($applied)['answer']);
            $this->assertNull($this->row($applied)['held']);
        }
        $this->assertSame($this->answer(), $this->row($d)['answer']);
        $this->assertSame($this->answer(false), $this->row($d)['held']);
        $this->assertTrue(FinattoAccess::allows($d));
        $this->assertFalse(FinattoAccess::allows($a));
    }

    #[Test]
    public function new_losses_on_the_day_of_a_held_incident_are_held_too(): void
    {
        $held = $this->environments(4);
        $this->financeiroRepliesToAll($held, $this->answer(false));
        FinattoAccess::sync();

        [$late] = $this->environments(1);
        $this->financeiroRepliesToAll([...$held, $late], $this->answer(false));
        $this->travel(3)->hours();
        FinattoAccess::sync();

        $this->assertSame($this->answer(false), $this->row($late)['held']);
        $this->assertSame($this->answer(), $this->row($late)['answer']);
        $this->assertTrue(FinattoAccess::allows($late));
        $this->assertCount(5, FinattoAccess::held());
    }

    #[Test]
    public function a_held_loss_stays_held_the_next_day_even_with_the_same_answer(): void
    {
        $workspaces = $this->environments(4);
        $this->financeiroRepliesToAll($workspaces, $this->answer(false));
        FinattoAccess::sync();

        $this->travel(1)->day();
        FinattoAccess::sync();
        $this->travel(1)->day();
        FinattoAccess::sync();

        foreach ($workspaces as $workspace) {
            $row = $this->row($workspace);
            $this->assertSame($this->answer(false), $row['held']);
            $this->assertSame($this->answer(), $row['answer']);
            $this->assertNull($row['lost_at']);
            $this->assertTrue(FinattoAccess::allows($workspace));
        }
    }

    #[Test]
    public function a_held_loss_from_an_earlier_day_stays_held_while_a_small_new_loss_is_applied(): void
    {
        [$old, $fresh] = $this->environments(2);
        DB::table('finatto_access')->where('owner_id', (string) $old->id)->update(['held' => json_encode($this->answer(false))]);
        $this->financeiroRepliesToAll([$old, $fresh], $this->answer(false));

        FinattoAccess::sync();

        $this->assertSame($this->answer(false), $this->row($old)['held'], 'Continua retido até alguém aplicar.');
        $this->assertSame($this->answer(), $this->row($old)['answer']);
        $this->assertSame($this->answer(false), $this->row($fresh)['answer'], 'Dois no conjunto: a perda nova passa.');
        $this->assertNull($this->row($fresh)['held']);
    }

    #[Test]
    public function three_held_from_an_earlier_day_plus_one_new_loss_holds_the_new_one(): void
    {
        $workspaces = $this->environments(4);
        foreach (array_slice($workspaces, 0, 3) as $old) {
            DB::table('finatto_access')->where('owner_id', (string) $old->id)->update(['held' => json_encode($this->answer(false))]);
        }
        $this->financeiroRepliesToAll($workspaces, $this->answer(false));

        FinattoAccess::sync();

        $this->assertSame($this->answer(false), $this->row($workspaces[3])['held']);
        $this->assertSame($this->answer(), $this->row($workspaces[3])['answer']);
    }

    #[Test]
    public function the_held_answer_follows_the_latest_reply(): void
    {
        $workspaces = $this->environments(4);
        $this->financeiroRepliesToAll($workspaces, $this->answer(false));
        FinattoAccess::sync();

        $this->financeiroRepliesToAll($workspaces, $this->moduleLoss());
        FinattoAccess::sync();

        foreach ($workspaces as $workspace) {
            $this->assertSame($this->moduleLoss(), $this->row($workspace)['held']);
            $this->assertSame($this->answer(), $this->row($workspace)['answer']);
        }
    }

    // --------------------------------------------------- volta e ganho

    #[Test]
    public function a_gain_is_never_held_even_among_many_losses(): void
    {
        $losers = $this->environments(4);
        [$gainer] = $this->environments(1, $this->answer(false));
        $this->financeiroRepliesPerWorkspace(array_replace(
            array_fill_keys(array_map(fn (Workspace $w): int => $w->id, $losers), $this->answer(false)),
            [$gainer->id => $this->answer()],
        ));

        FinattoAccess::sync();

        $row = $this->row($gainer);
        $this->assertSame($this->answer(), $row['answer'], 'Quem volta a ter acesso volta na hora.');
        $this->assertNull($row['held']);
        $this->assertNull($row['lost_at']);
        $this->assertTrue(FinattoAccess::allows($gainer));
        $this->assertCount(4, FinattoAccess::held());
    }

    #[Test]
    public function a_held_row_whose_access_comes_back_is_released_and_the_held_is_cleared(): void
    {
        [$workspace] = $this->environments(1);
        DB::table('finatto_access')->update(['held' => json_encode($this->answer(false))]);
        $this->financeiroReplies($this->answer());

        FinattoAccess::sync();

        $row = $this->row($workspace);
        $this->assertNull($row['held']);
        $this->assertSame($this->answer(), $row['answer']);
        $this->assertNull($row['lost_at']);
        $this->assertCount(0, FinattoAccess::held());
    }

    #[Test]
    public function an_unchanged_answer_is_not_a_loss(): void
    {
        $workspaces = $this->environments(5, $this->answer(false));
        $this->financeiroRepliesToAll($workspaces, $this->answer(false));

        FinattoAccess::sync();

        foreach ($workspaces as $workspace) {
            $this->assertNull($this->row($workspace)['held']);
            $this->assertNull($this->row($workspace)['lost_at']);
        }
    }

    /**
     * @return array<string, array{array<string, mixed>, array<string, mixed>, array<string, mixed>}>
     */
    public static function unions(): array
    {
        $old = ['active' => true, 'modules' => ['tires' => false, 'checklist' => true, 'fines' => false, 'only_old' => false]];

        return [
            'partial gain next to a loss keeps what was had and what came back' => [
                ['active' => true, 'modules' => ['tires' => false, 'checklist' => true]],
                ['active' => true, 'modules' => ['tires' => true, 'checklist' => false]],
                ['active' => true, 'modules' => ['tires' => true, 'checklist' => true]],
            ],
            'a module is lost, another comes back, a module absent from the new answer is dropped' => [
                $old,
                ['active' => true, 'modules' => ['tires' => true, 'checklist' => false, 'fines' => false]],
                ['active' => true, 'modules' => ['tires' => true, 'checklist' => true, 'fines' => false]],
            ],
            'active is lost, modules stay' => [
                ['active' => true, 'modules' => ['tires' => true]],
                ['active' => false, 'modules' => ['tires' => true]],
                ['active' => true, 'modules' => ['tires' => true]],
            ],
        ];
    }

    /**
     * @param  array<string, mixed>  $old
     * @param  array<string, mixed>  $new
     * @param  array<string, mixed>  $union
     */
    #[Test]
    #[DataProvider('unions')]
    public function a_held_loss_keeps_the_union_so_that_what_comes_back_is_never_held(array $old, array $new, array $union): void
    {
        $workspaces = $this->environments(4, $old);
        $this->financeiroRepliesToAll($workspaces, $new);

        FinattoAccess::sync();

        $row = $this->row($workspaces[0]);
        $this->assertEquals($new, $row['held']);
        $this->assertEquals($union, $row['answer']);
    }

    // ------------------------------------------------------------ applyHeld

    #[Test]
    public function apply_held_applies_the_held_answer_and_stamps_the_loss(): void
    {
        $workspaces = $this->environments(4);
        $this->financeiroRepliesToAll($workspaces, $this->answer(false));
        FinattoAccess::sync();
        [$first, $second] = $workspaces;
        $this->assertTrue(FinattoAccess::allows($first));

        FinattoAccess::applyHeld($first, $this->answer(false));

        $row = $this->row($first);
        $this->assertSame($this->answer(false), $row['answer']);
        $this->assertNull($row['held']);
        $this->assertToday($row['lost_at']);
        $this->assertFalse(FinattoAccess::allows($first), 'A memória da requisição foi limpa.');
        $this->assertTrue(FinattoAccess::allows($second), 'Só aquele ambiente muda.');
        $this->assertCount(3, FinattoAccess::held());
    }

    #[Test]
    public function apply_held_accepts_an_id_and_a_string(): void
    {
        $workspaces = $this->environments(4);
        $this->financeiroRepliesToAll($workspaces, $this->answer(false));
        FinattoAccess::sync();

        FinattoAccess::applyHeld($workspaces[1]->id, $this->answer(false));
        FinattoAccess::applyHeld((string) $workspaces[2]->id, $this->answer(false));

        $this->assertNull($this->row($workspaces[1])['held']);
        $this->assertNull($this->row($workspaces[2])['held']);
        $this->assertCount(2, FinattoAccess::held());
    }

    #[Test]
    public function a_held_loss_that_was_applied_no_longer_holds_the_next_new_loss_back(): void
    {
        $workspaces = $this->environments(4);
        $this->financeiroRepliesToAll($workspaces, $this->answer(false));
        FinattoAccess::sync();
        foreach ($workspaces as $workspace) {
            FinattoAccess::applyHeld($workspace, $this->answer(false));
        }
        $this->assertCount(0, FinattoAccess::held());

        $this->travel(1)->day();
        [$next] = $this->environments(1);
        $this->financeiroRepliesToAll([...$workspaces, $next], $this->answer(false));
        FinattoAccess::sync();

        $this->assertSame($this->answer(false), $this->row($next)['answer']);
        $this->assertNull($this->row($next)['held']);
    }

    // ------------------------------------------------------------- lost_at

    /**
     * @return array<string, array{string}>
     */
    public static function modes(): array
    {
        return ['observe' => ['observe'], 'block_suspended' => ['block_suspended'], 'block_modules' => ['block_modules']];
    }

    #[Test]
    #[DataProvider('modes')]
    public function an_applied_loss_stamps_lost_at_in_every_mode(string $mode): void
    {
        $this->addAnsweredRecord(null, $this->answer(), $mode);
        $this->financeiroReplies($this->answer(false));

        FinattoAccess::sync();

        $this->assertToday($this->row()['lost_at']);
        $this->assertSame($this->answer(false), $this->row()['answer']);
    }

    #[Test]
    public function a_gain_does_not_stamp_lost_at(): void
    {
        $this->addAnsweredRecord(null, $this->answer(false));
        $this->financeiroReplies($this->answer());

        FinattoAccess::sync();

        $this->assertNull($this->row()['lost_at']);
    }

    #[Test]
    public function losses_from_yesterday_do_not_count_against_today(): void
    {
        foreach ($this->makeWorkspaces(3) as $old) {
            $this->addAnsweredRecord($old, $this->answer(false), 'observe', ['lost_at' => now()->subDay()->toDateTimeString()]);
        }
        [$a, $b, $c] = $this->environments(3);
        $this->financeiroRepliesToAll([$a, $b, $c], $this->answer(false));

        FinattoAccess::sync();

        foreach ([$a, $b, $c] as $workspace) {
            $this->assertSame($this->answer(false), $this->row($workspace)['answer']);
        }
    }

    #[Test]
    public function a_gain_in_one_row_does_not_count_toward_the_limit(): void
    {
        $losers = $this->environments(3);
        [$gainer] = $this->environments(1, $this->answer(false));
        $this->financeiroRepliesPerWorkspace(array_replace(
            array_fill_keys(array_map(fn (Workspace $w): int => $w->id, $losers), $this->answer(false)),
            [$gainer->id => $this->answer()],
        ));

        FinattoAccess::sync();

        foreach ($losers as $workspace) {
            $this->assertSame($this->answer(false), $this->row($workspace)['answer'], 'Três perdas e um ganho: as três passam.');
        }
    }
}
