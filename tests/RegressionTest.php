<?php

declare(strict_types=1);

namespace Finatto\LicenseClient\Tests;

use Closure;
use Finatto\LicenseClient\Facades\FinattoAccess;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;

/**
 * Erros achados na leitura do código que a primeira suíte não pegava.
 */
final class RegressionTest extends TestCase
{
    private function blocked(): void
    {
        $this->addAnsweredRecord(null, $this->answer(false), 'block_modules');
    }

    // 1. Emergência ilegível: depois da primeira falha, tudo passa até o fim da requisição.

    #[Test]
    public function after_an_unreadable_emergency_every_later_check_of_the_request_passes(): void
    {
        $this->blocked();
        Schema::drop('finatto_access_releases');

        $this->assertTrue(FinattoAccess::allows($this->workspace));
        $this->assertTrue(FinattoAccess::allows($this->workspace), 'A 2ª checagem da mesma requisição também passa.');
        $this->assertTrue(FinattoAccess::allows($this->workspace, 'tires'), 'A 3ª também.');
        $this->assertCount(1, $this->logged('error'), 'O erro vai para o log uma vez só.');
    }

    #[Test]
    public function a_new_request_after_an_unreadable_emergency_tries_again_and_logs_again(): void
    {
        $this->blocked();
        Schema::drop('finatto_access_releases');
        FinattoAccess::allows($this->workspace);

        $this->newRequest();

        $this->assertTrue(FinattoAccess::allows($this->workspace));
        $this->assertCount(2, $this->logged('error'));
    }

    // 2. connect() em ambiente novo devolve o registro já com o modo.

    #[Test]
    public function connect_on_a_new_environment_returns_a_record_in_observe_without_reloading(): void
    {
        $this->financeiroReplies($this->answer());

        $record = FinattoAccess::connect($this->workspace, self::KEY);

        $this->assertSame('observe', $record->mode);
        $this->assertFalse($record->enforces());
        $this->assertSame('observe', $record->getAttributes()['mode'] ?? null, 'O atributo está no objeto, sem recarregar do banco.');
    }

    // 3. passes: qualquer valor "verdadeiro" passa (coluna is_staff sem cast devolve 1).

    /**
     * @return array<string, array{Closure(): mixed, bool}>
     */
    public static function passesResults(): array
    {
        return [
            'true' => [fn (): bool => true, true],
            'int 1' => [fn (): int => 1, true],
            'text "1"' => [fn (): string => '1', true],
            'false' => [fn (): bool => false, false],
            'int 0' => [fn (): int => 0, false],
            'text "0"' => [fn (): string => '0', false],
            'null' => [fn (): mixed => null, false],
        ];
    }

    /**
     * @param  Closure(): mixed  $passes
     */
    #[Test]
    #[DataProvider('passesResults')]
    public function the_passes_callback_result_is_read_as_truthy_or_falsy(Closure $passes, bool $lets): void
    {
        $this->blocked();
        $this->configureAccess(passes: $passes);

        $this->assertSame($lets, FinattoAccess::allows($this->workspace));
    }

    // 4. Subclasse do model configurado é um dono válido.

    #[Test]
    public function an_owner_that_is_a_subclass_of_the_configured_model_is_checked_normally(): void
    {
        $sub = new SubWorkspace();
        $sub->forceFill(['nome' => 'Filial'])->save();
        $this->configureAccess(owner: ManagedWorkspace::class);
        $this->addAnsweredRecord($sub, $this->answer(false), 'block_modules');

        $this->assertFalse(FinattoAccess::allows($sub));
        $this->assertFalse(FinattoAccess::allows($sub, 'tires'));
        $this->assertSame([], $this->logged('error'));
    }

    // 5. Chave trocada durante a consulta e 401 na chave antiga: nada de last_error.

    #[Test]
    public function a_401_for_the_old_key_after_the_key_was_changed_leaves_last_error_null(): void
    {
        $this->addAnsweredRecord(null, $this->answer(), 'block_modules', ['key' => 'chave-antiga']);
        $this->financeiroUses(function (Request $request): \GuzzleHttp\Promise\PromiseInterface {
            DB::table('finatto_access')->where('owner_id', '12')->update([
                'key' => Crypt::encryptString('chave-nova'),
                'revision' => DB::raw('revision + 1'),
            ]);

            return Http::response(['message' => 'Chave não aceita.'], 401);
        });

        FinattoAccess::sync();

        $row = $this->row();
        $this->assertNull($row['last_error'], 'O erro era da chave antiga, que já não vale.');
        $this->assertSame($this->answer(), $row['answer']);
    }

    #[Test]
    public function a_network_failure_for_the_old_key_after_the_key_was_changed_also_leaves_last_error_null(): void
    {
        $this->addAnsweredRecord(null, $this->answer(), 'block_modules', ['key' => 'chave-antiga']);
        $this->financeiroUses(function (Request $request): never {
            DB::table('finatto_access')->where('owner_id', '12')->update(['revision' => DB::raw('revision + 1')]);

            throw new \Illuminate\Http\Client\ConnectionException('fora do ar');
        });

        FinattoAccess::sync();

        $this->assertNull($this->row()['last_error']);
    }

    // 6. Emergência ilegível não impede o sync de consultar.

    #[Test]
    public function an_unreadable_emergency_does_not_stop_sync_from_querying(): void
    {
        $this->addAnsweredRecord(null, $this->answer(), 'block_modules');
        Schema::drop('finatto_access_releases');
        $this->financeiroReplies(['active' => true, 'modules' => ['tires' => true, 'fines' => true]]);

        FinattoAccess::sync();

        $this->assertSame(1, $this->requestCount());
        $this->assertSame(['active' => true, 'modules' => ['tires' => true, 'fines' => true]], $this->row()['answer']);
    }

    // 7. Atributo de nome ilegível: a consulta segue sem o nome.

    #[Test]
    public function a_name_attribute_that_cannot_be_read_does_not_stop_the_query(): void
    {
        $this->addAnsweredRecord(null, $this->answer(), 'observe');
        $this->configureAccess(name: 'atributo_que_nao_existe');
        $this->financeiroReplies(['active' => true, 'modules' => ['tires' => true, 'fines' => true]]);

        Model::preventAccessingMissingAttributes();
        try {
            FinattoAccess::sync();
        } finally {
            Model::preventAccessingMissingAttributes(false);
        }

        $this->assertSame(1, $this->requestCount(), 'A consulta saiu.');
        Http::assertSent(fn (Request $request): bool => data_get($request->data(), 'workspace.id') === 12
            && in_array(data_get($request->data(), 'workspace.name'), [null, ''], true));
        $this->assertSame(['active' => true, 'modules' => ['tires' => true, 'fines' => true]], $this->row()['answer']);
    }

    #[Test]
    public function a_name_attribute_that_cannot_be_read_does_not_stop_connect_either(): void
    {
        $this->configureAccess(name: 'atributo_que_nao_existe');
        $this->financeiroReplies($this->answer());

        Model::preventAccessingMissingAttributes();
        try {
            FinattoAccess::connect($this->workspace, self::KEY);
        } finally {
            Model::preventAccessingMissingAttributes(false);
        }

        $this->assertSame(1, $this->requestCount());
    }
}
