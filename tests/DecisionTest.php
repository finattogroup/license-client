<?php

declare(strict_types=1);

namespace Finatto\LicenseClient\Tests;

use Finatto\LicenseClient\AccessDecider;
use Finatto\LicenseClient\AccessMode;
use Finatto\LicenseClient\Facades\FinattoAccess;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;

final class DecisionTest extends TestCase
{
    /** Ambiente com um "não" guardado, no modo mais duro: o ponto de partida de quase todo teste. */
    private function blocked(string $mode = 'block_modules'): void
    {
        $this->addAnsweredRecord(null, $this->answer(false), $mode);
    }

    // ------------------------------------------------------ ordem da decisão

    #[Test]
    public function a_stored_no_blocks(): void
    {
        $this->blocked();

        $this->assertFalse(FinattoAccess::allows($this->workspace));
        $this->assertFalse(FinattoAccess::allows($this->workspace, 'tires'));
    }

    #[Test]
    public function the_passes_callback_returning_true_lets_the_request_through(): void
    {
        $this->blocked();
        $this->configureAccess(passes: fn (): bool => true);

        $this->assertTrue(FinattoAccess::allows($this->workspace, 'tires'));
    }

    #[Test]
    public function the_passes_callback_returning_false_grants_nothing(): void
    {
        $this->blocked();
        $this->configureAccess(passes: fn (): bool => false);

        $this->assertFalse(FinattoAccess::allows($this->workspace, 'tires'));
    }

    #[Test]
    public function the_passes_callback_is_asked_every_time(): void
    {
        $this->blocked();
        $staff = false;
        $this->configureAccess(passes: function () use (&$staff): bool {
            return $staff;
        });

        $this->assertFalse(FinattoAccess::allows($this->workspace));
        $staff = true;
        $this->assertTrue(FinattoAccess::allows($this->workspace));
        $staff = false;
        $this->assertFalse(FinattoAccess::allows($this->workspace));
    }

    #[Test]
    public function a_running_emergency_lets_everything_through(): void
    {
        $this->blocked();
        FinattoAccess::release('Ana', 'Financeiro fora do ar');

        $this->assertTrue(FinattoAccess::allows($this->workspace));
        $this->assertTrue(FinattoAccess::allows($this->workspace, 'tires'));
    }

    #[Test]
    public function no_row_passes(): void
    {
        $this->assertSame(0, DB::table('finatto_access')->count());

        $this->assertTrue(FinattoAccess::allows($this->workspace));
        $this->assertTrue(FinattoAccess::allows($this->workspace, 'tires'));
        $this->assertSame([], $this->logged('error'));
    }

    #[Test]
    public function a_row_for_another_owner_does_not_affect_this_one(): void
    {
        $this->addAnsweredRecord(999, $this->answer(false), 'block_modules');

        $this->assertTrue(FinattoAccess::allows($this->workspace));
    }

    #[Test]
    public function a_row_without_a_valid_answer_passes_even_with_a_held_no(): void
    {
        $this->addRecord(null, ['mode' => 'block_modules', 'held' => $this->answer(false)]);

        $this->assertTrue(FinattoAccess::allows($this->workspace));
        $this->assertTrue(FinattoAccess::allows($this->workspace, 'tires'));
    }

    #[Test]
    public function the_held_answer_is_never_applied_by_the_decision(): void
    {
        $this->addAnsweredRecord(null, $this->answer(), 'block_modules', ['held' => $this->answer(false)]);

        $this->assertTrue(FinattoAccess::allows($this->workspace));
    }

    // ---------------------------------------------------------------- modos

    /**
     * @return array<string, array{string, bool, string|null, bool}>
     */
    public static function modeMatrix(): array
    {
        // modo, active guardado, módulo perguntado, esperado
        return [
            'observe, suspended' => ['observe', false, null, true],
            'observe, suspended, module' => ['observe', false, 'tires', true],
            'observe, module off' => ['observe', true, 'maintenance', true],
            'block_suspended, suspended' => ['block_suspended', false, null, false],
            'block_suspended, suspended, module on' => ['block_suspended', false, 'tires', false],
            'block_suspended, active, module off passes' => ['block_suspended', true, 'maintenance', true],
            'block_suspended, active, module on' => ['block_suspended', true, 'tires', true],
            'block_suspended, active, no module' => ['block_suspended', true, null, true],
            'block_modules, suspended' => ['block_modules', false, null, false],
            'block_modules, suspended, module on' => ['block_modules', false, 'tires', false],
            'block_modules, active, module off' => ['block_modules', true, 'maintenance', false],
            'block_modules, active, module on' => ['block_modules', true, 'tires', true],
            'block_modules, active, no module' => ['block_modules', true, null, true],
        ];
    }

    #[Test]
    #[DataProvider('modeMatrix')]
    public function each_mode_applies_what_it_promises(string $mode, bool $active, ?string $module, bool $expected): void
    {
        $this->addAnsweredRecord(null, $this->answer($active), $mode);

        $this->assertSame($expected, FinattoAccess::allows($this->workspace, $module));
    }

    #[Test]
    public function a_module_missing_from_the_stored_answer_passes_in_every_mode(): void
    {
        foreach (['observe', 'block_suspended', 'block_modules'] as $mode) {
            DB::table('finatto_access')->delete();
            $this->newRequest();
            $this->addAnsweredRecord(null, $this->answer(), $mode);

            $this->assertTrue(FinattoAccess::allows($this->workspace, 'unknown_module'), $mode);
        }
    }

    #[Test]
    public function observe_registers_the_would_be_no_with_owner_module_and_route_uri(): void
    {
        $this->addAnsweredRecord(null, ['active' => true, 'modules' => ['tires' => false, 'checklist' => false, 'fines' => true]], 'observe');
        $this->app?->make('router')->get('/frota/{veiculo}/pneus', function (): string {
            FinattoAccess::allows(12, 'tires');
            FinattoAccess::allows(12, 'tires');
            FinattoAccess::allows(12, 'checklist');

            return 'ok';
        });

        $this->get('/frota/7/pneus')->assertOk();

        $warnings = $this->logged('warning');
        $tires = array_values(array_filter($warnings, fn (string $line): bool => str_contains($line, 'tires')));
        $checklist = array_values(array_filter($warnings, fn (string $line): bool => str_contains($line, 'checklist')));

        $this->assertCount(1, $tires, 'Uma vez por dono e módulo na requisição.');
        $this->assertCount(1, $checklist);
        $this->assertStringContainsString('12', $tires[0]);
        $this->assertStringContainsString('frota/{veiculo}/pneus', $tires[0], 'O modelo da rota, não o caminho com parâmetros.');
        $this->assertStringNotContainsString('frota/7', $tires[0]);
    }

    #[Test]
    public function block_suspended_registers_a_module_no_but_lets_it_pass(): void
    {
        $this->addAnsweredRecord(null, $this->answer(), 'block_suspended');

        $this->assertTrue(FinattoAccess::allows($this->workspace, 'maintenance'));

        $warnings = $this->logged('warning');
        $this->assertCount(1, $warnings);
        $this->assertStringContainsString('maintenance', $warnings[0]);
    }

    // ------------------------------------------------------- dono: três jeitos

    #[Test]
    public function the_owner_can_be_a_model_an_int_or_a_string(): void
    {
        $this->blocked();

        $this->assertFalse(FinattoAccess::allows($this->workspace));
        $this->assertFalse(FinattoAccess::allows(12));
        $this->assertFalse(FinattoAccess::allows('12'));
        $this->assertTrue(FinattoAccess::allows(13));
    }

    #[Test]
    public function a_string_keyed_owner_works(): void
    {
        $tenant = new Tenant();
        $tenant->forceFill(['code' => 'acme-7', 'nome' => 'Acme'])->save();
        $this->configureAccess(owner: Tenant::class);
        $this->addAnsweredRecord('acme-7', $this->answer(false), 'block_modules');

        $this->assertFalse(FinattoAccess::allows($tenant));
        $this->assertFalse(FinattoAccess::allows('acme-7'));
        $this->assertSame([], $this->logged('error'));
    }

    // --------------------------------------------- qualquer falha deixa passar

    #[Test]
    public function a_dropped_table_passes_and_logs_one_error(): void
    {
        Schema::drop('finatto_access');

        $this->assertTrue(FinattoAccess::allows($this->workspace));
        $this->assertTrue(FinattoAccess::allows($this->workspace, 'tires'));
        $this->assertTrue(FinattoAccess::allows($this->workspace, 'checklist'));

        $this->assertCount(1, $this->logged('error'), 'Uma vez por requisição.');

        $this->newRequest();
        $this->assertTrue(FinattoAccess::allows($this->workspace));
        $this->assertCount(2, $this->logged('error'), 'Em outra requisição, avisa de novo.');
    }

    /**
     * @return array<string, array{string}>
     */
    public static function corruptedAnswers(): array
    {
        return [
            'not json' => ['isto nao e json'],
            'json string' => ['"texto"'],
            'empty list' => ['[]'],
            'active as text' => ['{"active":"false","modules":{"tires":true}}'],
            'modules as text' => ['{"active":false,"modules":"tires"}'],
            'module value as text' => ['{"active":true,"modules":{"tires":"false"}}'],
        ];
    }

    #[Test]
    #[DataProvider('corruptedAnswers')]
    public function a_corrupted_stored_answer_is_not_a_valid_no(string $stored): void
    {
        $this->addRecord(null, ['mode' => 'block_modules']);
        DB::table('finatto_access')->update(['answer' => $stored]);

        $this->assertTrue(FinattoAccess::allows($this->workspace));
        $this->assertTrue(FinattoAccess::allows($this->workspace, 'tires'));
    }

    #[Test]
    public function an_invalid_mode_in_the_database_passes_and_logs_one_error(): void
    {
        $this->addAnsweredRecord(null, $this->answer(false), 'modo_que_nao_existe');

        $this->assertTrue(FinattoAccess::allows($this->workspace));
        $this->assertTrue(FinattoAccess::allows($this->workspace, 'tires'));
        $this->assertCount(1, $this->logged('error'));
    }

    #[Test]
    public function a_passes_callback_that_throws_lets_the_request_through(): void
    {
        $this->blocked();
        $this->configureAccess(passes: fn (): bool => throw new RuntimeException('callback quebrado'));

        $this->assertTrue(FinattoAccess::allows($this->workspace));
        $this->assertTrue(FinattoAccess::allows($this->workspace, 'tires'));
        $this->assertCount(1, $this->logged('error'));
    }

    #[Test]
    public function a_logger_that_throws_neither_blocks_nor_bursts(): void
    {
        $this->addAnsweredRecord(null, $this->answer(false), 'modo_que_nao_existe');
        Event::listen(MessageLogged::class, fn () => throw new RuntimeException('disco cheio'));

        $this->assertTrue(FinattoAccess::allows($this->workspace));

        $this->newRequest();
        DB::table('finatto_access')->update(['mode' => 'observe']);
        $this->assertTrue(FinattoAccess::allows($this->workspace, 'tires'), 'Falha ao registrar no modo Observar.');
    }

    #[Test]
    public function an_owner_of_another_class_passes_and_logs_one_error(): void
    {
        $this->blocked();
        $stranger = new Tenant();
        $stranger->forceFill(['code' => '12', 'nome' => 'Outro tipo'])->save();

        $this->assertTrue(FinattoAccess::allows($stranger));
        $this->assertTrue(FinattoAccess::allows($stranger, 'tires'));
        $this->assertCount(1, $this->logged('error'));
    }

    #[Test]
    public function an_unknown_module_name_passes_without_error(): void
    {
        $this->addAnsweredRecord(77, $this->answer(), 'block_modules');
        $this->assertTrue(FinattoAccess::allows(77, 'does_not_exist'));
        $this->assertSame([], $this->logged('error'));
    }

    // ------------------------------------------- chave e rede ficam de fora

    #[Test]
    public function changing_app_key_does_not_change_the_decision(): void
    {
        $this->blocked();
        $this->addAnsweredRecord(13, $this->answer(), 'block_modules');

        config(['app.key' => 'base64:'.base64_encode(random_bytes(32))]);
        $this->app?->forgetInstance('encrypter');
        Crypt::clearResolvedInstance('encrypter');
        $this->newRequest();

        $this->assertFalse(FinattoAccess::allows($this->workspace));
        $this->assertTrue(FinattoAccess::allows(13));
        $this->assertSame([], $this->logged('error'));
    }

    #[Test]
    public function deciding_never_touches_the_network(): void
    {
        $this->blocked();
        $this->addAnsweredRecord(13, $this->answer(), 'observe');

        FinattoAccess::allows($this->workspace);
        FinattoAccess::allows($this->workspace, 'tires');
        FinattoAccess::allows(13, 'maintenance');
        FinattoAccess::allows(404);
        Schema::drop('finatto_access');
        FinattoAccess::allows($this->workspace);

        Http::assertNothingSent();
    }

    // ------------------------------------------------- consultas e memória

    #[Test]
    public function twenty_checks_in_one_request_cost_at_most_two_queries(): void
    {
        $this->blocked('block_suspended');
        DB::enableQueryLog();
        DB::flushQueryLog();

        for ($i = 0; $i < 20; $i++) {
            FinattoAccess::allows($this->workspace, $i % 2 === 0 ? 'tires' : 'checklist');
        }

        $this->assertLessThanOrEqual(2, count(DB::getQueryLog()), 'Uma consulta da linha e uma da emergência, no máximo.');
        $this->assertGreaterThan(0, count(DB::getQueryLog()));
    }

    #[Test]
    public function twenty_checks_without_a_row_also_cost_at_most_two_queries(): void
    {
        DB::enableQueryLog();
        DB::flushQueryLog();

        for ($i = 0; $i < 20; $i++) {
            FinattoAccess::allows($this->workspace, 'tires');
        }

        $this->assertLessThanOrEqual(2, count(DB::getQueryLog()));
    }

    #[Test]
    public function a_new_request_reads_the_database_again(): void
    {
        $this->blocked();
        $this->assertFalse(FinattoAccess::allows($this->workspace));

        DB::table('finatto_access')->update(['answer' => json_encode($this->answer())]);
        $this->assertFalse(FinattoAccess::allows($this->workspace), 'Na mesma requisição vale a memória.');

        $this->newRequest();
        $this->assertTrue(FinattoAccess::allows($this->workspace), 'O facade não pode segurar uma instância scoped velha.');
    }

    #[Test]
    public function the_decider_is_rebuilt_per_request_but_configuration_survives(): void
    {
        $this->blocked();
        $this->configureAccess(passes: fn (): bool => true);
        $first = $this->app?->make(AccessDecider::class);

        $this->newRequest();

        $this->assertNotSame($first, $this->app?->make(AccessDecider::class));
        $this->assertTrue(FinattoAccess::allows($this->workspace), 'A configuração do boot continua valendo.');
    }

    #[Test]
    public function the_emergency_is_remembered_within_a_request_and_read_again_in_the_next(): void
    {
        $this->blocked();
        $this->assertFalse(FinattoAccess::allows($this->workspace));

        DB::table('finatto_access_releases')->insert(['started_by' => 'Ana', 'reason' => 'x', 'started_at' => now()->toDateTimeString()]);
        $this->assertFalse(FinattoAccess::allows($this->workspace), 'Na mesma requisição vale a memória.');

        $this->newRequest();
        $this->assertTrue(FinattoAccess::allows($this->workspace));
    }

    #[Test]
    public function writing_through_the_api_clears_the_memory(): void
    {
        $this->addAnsweredRecord(null, $this->answer(false), 'observe');
        $this->assertTrue(FinattoAccess::allows($this->workspace));

        FinattoAccess::setMode($this->workspace, AccessMode::BlockSuspended);
        $this->assertFalse(FinattoAccess::allows($this->workspace), 'setMode');

        FinattoAccess::release('Ana', 'Teste');
        $this->assertTrue(FinattoAccess::allows($this->workspace), 'release');

        FinattoAccess::endRelease('Ana');
        $this->assertFalse(FinattoAccess::allows($this->workspace), 'endRelease');
    }

    #[Test]
    public function apply_held_and_sync_clear_the_memory_too(): void
    {
        $this->addAnsweredRecord(null, $this->answer(), 'block_suspended', ['held' => $this->answer(false)]);
        $this->assertTrue(FinattoAccess::allows($this->workspace));

        FinattoAccess::applyHeld($this->workspace, $this->answer(false));
        $this->assertFalse(FinattoAccess::allows($this->workspace), 'applyHeld');

        $this->financeiroReplies($this->answer());
        FinattoAccess::sync();
        $this->assertTrue(FinattoAccess::allows($this->workspace), 'sync');
    }

    #[Test]
    public function connect_clears_the_memory(): void
    {
        $this->addAnsweredRecord(null, $this->answer(), 'block_suspended');
        $this->assertTrue(FinattoAccess::allows($this->workspace));

        $this->financeiroReplies($this->answer(false));
        FinattoAccess::connect($this->workspace, self::KEY);

        $this->assertFalse(FinattoAccess::allows($this->workspace), 'O modo foi mantido e a resposta nova vale.');
    }
}
