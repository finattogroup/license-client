<?php

declare(strict_types=1);

namespace Finatto\LicenseClient\Tests;

use Finatto\LicenseClient\Facades\FinattoAccess;
use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\Events\RetrievingKey;
use Illuminate\Cache\Events\WritingKey;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;

/**
 * O "seria negado" do modo Observar tem de aparecer com LOG_LEVEL=warning, sem inundar o log:
 * um registro por ambiente e módulo a cada hora, mesmo entre requisições (Cache do Laravel).
 */
final class ObserveLogTest extends TestCase
{
    private const NOTE = 'finatto-access: acesso que seria negado';

    private string $file = '';

    protected function setUp(): void
    {
        parent::setUp();

        // Canal de verdade, no nível da produção: o que ele filtra não chega ao arquivo.
        $this->file = tempnam(sys_get_temp_dir(), 'finatto-access-log-') ?: '';
        $this->assertNotSame('', $this->file);
        config([
            'cache.default' => 'array',
            'logging.default' => 'prod',
            'logging.channels.prod' => ['driver' => 'single', 'path' => $this->file, 'level' => 'warning'],
        ]);
    }

    protected function tearDown(): void
    {
        @unlink($this->file);

        parent::tearDown();
    }

    /**
     * @return list<string> Linhas do arquivo com o aviso.
     */
    private function notes(): array
    {
        $lines = array_filter(explode("\n", (string) file_get_contents($this->file)), fn (string $line): bool => str_contains($line, self::NOTE));

        return array_values($lines);
    }

    /** Ambiente com um "não" de tires e checklist, no modo Observar. */
    private function observing(int $id = 12): void
    {
        if ($id !== 12) {
            $this->makeWorkspace($id, "Ambiente $id");
        }

        $this->addAnsweredRecord($id, ['active' => true, 'modules' => ['tires' => false, 'checklist' => false, 'fines' => true]], 'observe');
    }

    private function breakTheCache(): void
    {
        Cache::extend('broken', fn () => Cache::repository(new class extends ArrayStore
        {
            public function get($key)
            {
                throw new RuntimeException('cache fora do ar');
            }

            public function put($key, $value, $seconds)
            {
                throw new RuntimeException('cache fora do ar');
            }
        }));
        config(['cache.stores.broken' => ['driver' => 'broken'], 'cache.default' => 'broken']);
    }

    #[Test]
    public function the_would_be_no_is_written_at_warning_level_to_a_real_channel(): void
    {
        $this->observing();

        $this->assertTrue(FinattoAccess::allows(12, 'tires'));

        $notes = $this->notes();
        $this->assertCount(1, $notes);
        $this->assertStringContainsString('.WARNING:', $notes[0]);
        $this->assertStringContainsString('"owner":"12"', $notes[0]);
        $this->assertStringContainsString('"module":"tires"', $notes[0]);
        $this->assertSame([], $this->logged('info'), 'Nada em info: a produção não o veria.');
    }

    #[Test]
    public function many_requests_in_the_same_hour_write_one_record(): void
    {
        $this->observing();

        for ($request = 0; $request < 5; $request++) {
            $this->newRequest();
            $this->assertTrue(FinattoAccess::allows(12, 'tires'));
        }

        $this->assertCount(1, $this->notes());
    }

    #[Test]
    public function a_new_record_is_written_after_one_hour(): void
    {
        $this->observing();

        FinattoAccess::allows(12, 'tires');
        $this->travel(59)->minutes();
        $this->newRequest();
        FinattoAccess::allows(12, 'tires');
        $this->assertCount(1, $this->notes(), 'Aos 59 minutos ainda vale o registro de antes.');

        $this->travel(2)->minutes();
        $this->newRequest();
        FinattoAccess::allows(12, 'tires');
        $this->assertCount(2, $this->notes(), 'Passou de 1 hora.');

        $this->newRequest();
        FinattoAccess::allows(12, 'tires');
        $this->assertCount(2, $this->notes(), 'E a hora recomeça desse registro.');
    }

    #[Test]
    public function different_modules_are_written_separately(): void
    {
        $this->observing();

        foreach (['tires', 'checklist', 'tires', 'checklist'] as $module) {
            $this->newRequest();
            FinattoAccess::allows(12, $module);
        }

        $notes = $this->notes();
        $this->assertCount(2, $notes);
        $this->assertStringContainsString('"module":"tires"', $notes[0]);
        $this->assertStringContainsString('"module":"checklist"', $notes[1]);
    }

    #[Test]
    public function different_workspaces_are_written_separately(): void
    {
        $this->observing(12);
        $this->observing(13);

        foreach ([12, 13, 12, 13] as $id) {
            $this->newRequest();
            FinattoAccess::allows($id, 'tires');
        }

        $notes = $this->notes();
        $this->assertCount(2, $notes);
        $this->assertStringContainsString('"owner":"12"', $notes[0]);
        $this->assertStringContainsString('"owner":"13"', $notes[1]);
    }

    #[Test]
    public function a_module_without_a_no_writes_nothing(): void
    {
        $this->observing();

        $this->assertTrue(FinattoAccess::allows(12, 'fines'));
        $this->assertTrue(FinattoAccess::allows(12));

        $this->assertSame([], $this->notes());
    }

    #[Test]
    public function a_broken_cache_does_not_throw_does_not_change_the_access_and_still_writes(): void
    {
        $this->observing();
        $this->breakTheCache();

        $this->assertTrue(FinattoAccess::allows(12, 'tires'));
        $this->assertTrue(FinattoAccess::allows(12, 'tires'));
        $this->assertCount(1, $this->notes(), 'Sem cache, uma vez por requisição.');

        $this->newRequest();
        $this->assertTrue(FinattoAccess::allows(12, 'tires'));
        $this->assertCount(2, $this->notes());
    }

    #[Test]
    public function a_broken_cache_does_not_make_the_request_unreadable(): void
    {
        $this->observing();
        $this->breakTheCache();

        $this->assertTrue(FinattoAccess::allows(12, 'tires'));
        $this->assertSame([], $this->logged('error'), 'O cache não é o banco: sem erro de decisão.');
        $this->assertCount(1, $this->notes());
    }

    #[Test]
    public function the_no_is_still_decided_by_the_stored_answer_when_the_cache_works(): void
    {
        $this->addAnsweredRecord(null, ['active' => true, 'modules' => ['tires' => false, 'fines' => true]], 'observe');
        FinattoAccess::allows(12, 'tires');

        $this->newRequest();
        $this->assertTrue(FinattoAccess::allows(12, 'tires'), 'Registrar a menos não muda a decisão.');
    }

    /**
     * @return array<string, array{string, bool}>
     */
    public static function blockingModes(): array
    {
        return [
            'block_modules blocks a module no' => ['block_modules', false],
            'block_suspended lets a module no pass' => ['block_suspended', true],
        ];
    }

    #[Test]
    #[DataProvider('blockingModes')]
    public function the_blocking_modes_keep_their_decision_in_every_request(string $mode, bool $allowed): void
    {
        $this->addAnsweredRecord(null, ['active' => true, 'modules' => ['tires' => false, 'fines' => true]], $mode);

        for ($request = 0; $request < 3; $request++) {
            $this->newRequest();
            $this->assertSame($allowed, FinattoAccess::allows(12, 'tires'));
        }

        $this->assertCount($allowed ? 1 : 0, $this->notes(), $allowed ? 'O "não" que passou é registrado uma vez.' : 'O que bloqueou não é "passou".');
    }

    #[Test]
    public function a_suspended_workspace_is_blocked_in_block_suspended_and_not_written(): void
    {
        $this->addAnsweredRecord(null, $this->answer(false), 'block_suspended');

        $this->assertFalse(FinattoAccess::allows(12, 'tires'));
        $this->assertFalse(FinattoAccess::allows(12));
        $this->assertSame([], $this->notes());
    }

    #[Test]
    public function an_open_transaction_is_not_touched_and_the_record_waits_for_the_commit(): void
    {
        $this->observing();
        $touched = 0;
        Event::listen([RetrievingKey::class, WritingKey::class], function () use (&$touched): void {
            $touched++;
        });

        DB::transaction(function () use (&$touched): void {
            $this->assertTrue(FinattoAccess::allows(12, 'tires'));
            $this->assertSame(0, $touched, 'Com o cache no banco, um erro aqui desfaria a transação do aplicativo.');
            $this->assertSame([], $this->notes());
        });

        $this->assertCount(1, $this->notes());
    }

    #[Test]
    public function a_cache_that_stores_nothing_still_writes_once_per_request(): void
    {
        $this->observing();
        config(['cache.stores.nothing' => ['driver' => 'null'], 'cache.default' => 'nothing']);

        for ($request = 0; $request < 2; $request++) {
            $this->newRequest();
            FinattoAccess::allows(12, 'tires');
            FinattoAccess::allows(12, 'tires');
        }

        $this->assertCount(2, $this->notes());
    }

    #[Test]
    public function a_broken_cache_is_tried_only_once_per_request(): void
    {
        $this->observing();
        $tries = 0;
        Cache::extend('slow', function () use (&$tries) {
            $tries++;

            throw new RuntimeException('cache fora do ar');
        });
        config(['cache.stores.slow' => ['driver' => 'slow'], 'cache.default' => 'slow']);

        FinattoAccess::allows(12, 'tires');
        FinattoAccess::allows(12, 'checklist');

        $this->assertSame(1, $tries, 'Cada tentativa pode esperar um timeout.');
        $this->assertCount(2, $this->notes());
    }

    #[Test]
    public function a_log_that_fails_does_not_silence_the_next_request(): void
    {
        $this->observing();
        $logged = 0;
        Event::listen(MessageLogged::class, function () use (&$logged): void {
            if (++$logged === 1) {
                throw new RuntimeException('log fora do ar');
            }
        });

        $this->assertTrue(FinattoAccess::allows(12, 'tires'));
        $before = count($this->notes());

        $this->newRequest();
        $this->assertTrue(FinattoAccess::allows(12, 'tires'));
        $this->assertCount($before + 1, $this->notes());
    }
}
