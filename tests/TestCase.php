<?php

declare(strict_types=1);

namespace Finatto\LicenseClient\Tests;

use Closure;
use Finatto\LicenseClient\Facades\FinattoAccess;
use Finatto\LicenseClient\FinattoAccessServiceProvider;
use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Monolog\Handler\NullHandler;
use Orchestra\Testbench\TestCase as Orchestra;
use Symfony\Component\Console\Tester\CommandTester;
use Throwable;

abstract class TestCase extends Orchestra
{
    use RefreshDatabase;

    protected const URL = 'https://financeiro.test';

    /** Chave com marca única: qualquer vazamento aparece nas buscas por texto. */
    protected const KEY = 'fnt_live_KEYSECRET0123456789abcdef';

    /** Falso para os testes que falam com um servidor HTTP real. */
    protected bool $fakeHttp = true;

    protected Workspace $workspace;

    /** @var list<MessageLogged> */
    protected array $logs = [];

    private ?Closure $financeiro = null;

    protected function setUp(): void
    {
        parent::setUp();

        // Meio-dia fixo: nenhum teste depende da hora em que a suíte roda (viradas de dia com travel()).
        $this->travelTo(Carbon::parse('2026-12-03 12:00:00'));

        Event::listen(MessageLogged::class, function (MessageLogged $event): void {
            $this->logs[] = $event;
        });

        if ($this->fakeHttp) {
            $this->financeiro = fn (Request $request): PromiseInterface => Http::response('sem resposta combinada', 500);
            Http::preventStrayRequests();
            Http::fake(fn (Request $request) => ($this->financeiro)($request));
        }

        $this->createOwnerTables();

        // Mesmo id e nome do contrato.
        $this->workspace = $this->makeWorkspace(12, 'Transportes Silva - Matriz');
        $this->configureAccess();
    }

    /**
     * Padrão: SQLite em memória. Com `FINATTO_TEST_DB=mysql`, usa o MySQL descartável em 127.0.0.1:33307.
     * Nunca a porta 3306: o teste apaga tabelas.
     *
     * @param  \Illuminate\Contracts\Config\Repository  $config
     */
    private function useMysqlWhenAsked($config): void
    {
        if (getenv('FINATTO_TEST_DB') !== 'mysql') {
            return;
        }

        $config->set('database.default', 'testing_mysql');
        $config->set('database.connections.testing_mysql', [
            'driver' => 'mysql',
            'host' => '127.0.0.1',
            'port' => 33307,
            'database' => 'testing',
            'username' => 'root',
            'password' => 'test',
            'charset' => 'utf8mb4',
            'collation' => 'utf8mb4_unicode_ci',
        ]);
    }

    /**
     * Tabelas dos donos de teste. Criadas aqui, e só se faltarem: no MySQL o DDL confirma a transação,
     * então as tabelas sobram de um teste para o outro.
     */
    private function createOwnerTables(): void
    {
        if (! Schema::hasTable('workspaces')) {
            Schema::create('workspaces', function (Blueprint $table): void {
                $table->id();
                $table->string('nome');
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('tenants')) {
            Schema::create('tenants', function (Blueprint $table): void {
                $table->string('code')->primary();
                $table->string('nome');
                $table->timestamps();
            });
        }
    }

    /**
     * Os testes com Schema::drop apagam tabelas do pacote; no MySQL isso não é desfeito pelo rollback.
     */
    private function restorePackageTables(): void
    {
        if (DB::connection()->getDriverName() === 'sqlite') {
            return; // O rollback da transação já desfaz.
        }

        if (! Schema::hasTable('finatto_access') || ! Schema::hasTable('finatto_access_releases')) {
            $this->artisan('migrate:fresh');
        }
    }

    protected function tearDown(): void
    {
        $this->restorePackageTables();

        parent::tearDown();
    }

    /**
     * @return list<class-string>
     */
    protected function getPackageProviders($app): array
    {
        return [FinattoAccessServiceProvider::class];
    }

    protected function defineEnvironment($app): void
    {
        $app['config']->set('app.key', 'base64:'.base64_encode(str_repeat('k', 32)));
        $app['config']->set('app.cipher', 'AES-256-CBC');
        $this->useMysqlWhenAsked($app['config']);
        $app['config']->set('app.url', 'https://app.exemplo.test');
        $app['config']->set('logging.default', 'testlog');
        $app['config']->set('logging.channels.testlog', ['driver' => 'monolog', 'handler' => NullHandler::class]);
    }

    // ---------------------------------------------------------------- dados

    protected function makeWorkspace(?int $id = null, string $name = 'Ambiente'): Workspace
    {
        $workspace = new Workspace();
        $workspace->forceFill(array_filter(['id' => $id, 'nome' => $name], fn (mixed $value): bool => $value !== null))->save();

        return $workspace;
    }

    /**
     * @return list<Workspace>
     */
    protected function makeWorkspaces(int $count): array
    {
        $workspaces = [];

        for ($i = 1; $i <= $count; $i++) {
            $workspaces[] = $this->makeWorkspace(null, "Ambiente $i");
        }

        return $workspaces;
    }

    /**
     * @param  Closure|null  $report
     * @param  Closure|null  $passes
     * @param  class-string<Model>  $owner
     */
    protected function configureAccess(?string $url = self::URL, string $owner = Workspace::class, string $name = 'nome', ?Closure $report = null, ?Closure $passes = null): void
    {
        FinattoAccess::configure($url, $owner, $name, $report, $passes);
    }

    /**
     * @return array<string, mixed>
     */
    protected function contract(): array
    {
        /** @var array<string, mixed> $contract */
        $contract = json_decode((string) file_get_contents(__DIR__.'/fixtures/access-contract.json'), true, 512, JSON_THROW_ON_ERROR);

        return $contract;
    }

    /**
     * @return array{active: bool, modules: array<string, bool>}
     */
    protected function answer(bool $active = true): array
    {
        return ['active' => $active, 'modules' => ['tires' => true, 'checklist' => true, 'maintenance' => false, 'fines' => false]];
    }

    /**
     * Grava uma linha direto na tabela, sem passar pelo model nem pela API do pacote.
     *
     * @param  array<string, mixed>  $attributes  `key` aqui é a chave em claro; `raw_key` grava o valor como está.
     */
    protected function addRecord(Model|int|string|null $owner = null, array $attributes = []): string
    {
        $id = $this->text($owner instanceof Model ? $owner->getKey() : ($owner ?? $this->workspace->getKey()));
        $now = now()->toDateTimeString();

        $row = array_merge([
            'owner_id' => $id,
            'key' => 'key-for-'.$id,
            'mode' => 'observe',
            'answer' => null,
            'answered_at' => null,
            'held' => null,
            'lost_at' => null,
            'last_error' => null,
            'checked_at' => null,
            'revision' => 0,
            'created_at' => $now,
            'updated_at' => $now,
        ], $attributes);

        $row['key'] = array_key_exists('raw_key', $row) ? $row['raw_key'] : Crypt::encryptString($this->text($row['key']));
        unset($row['raw_key']);

        foreach (['answer', 'held'] as $json) {
            if (is_array($row[$json])) {
                $row[$json] = json_encode($row[$json], JSON_THROW_ON_ERROR);
            }
        }

        DB::table('finatto_access')->insert($row);

        return $id;
    }

    /**
     * Linha que já guarda uma resposta válida.
     *
     * @param  array<string, mixed>|null  $answer
     * @param  array<string, mixed>  $attributes
     */
    protected function addAnsweredRecord(Model|int|string|null $owner = null, ?array $answer = null, string $mode = 'observe', array $attributes = []): string
    {
        return $this->addRecord($owner, array_merge([
            'answer' => $answer ?? $this->answer(),
            'answered_at' => now()->subHour()->toDateTimeString(),
            'mode' => $mode,
        ], $attributes));
    }

    /**
     * Linha lida direto do banco, com `answer` e `held` já em array.
     *
     * @return array<string, mixed>
     */
    protected function row(Model|int|string|null $owner = null): array
    {
        $id = $this->text($owner instanceof Model ? $owner->getKey() : ($owner ?? $this->workspace->getKey()));
        $row = DB::table('finatto_access')->where('owner_id', $id)->first();
        $this->assertNotNull($row, "Sem linha para $id.");

        /** @var array<string, mixed> $row */
        $row = (array) $row;

        foreach (['answer', 'held'] as $json) {
            $row[$json] = is_string($row[$json] ?? null) ? json_decode($row[$json], true) : null;
        }

        return $row;
    }

    protected function text(mixed $value): string
    {
        return is_scalar($value) || $value instanceof \Stringable ? (string) $value : '';
    }

    protected function assertToday(mixed $timestamp): void
    {
        $this->assertNotNull($timestamp);
        $this->assertTrue(now()->parse($this->text($timestamp))->isSameDay(now()), 'Esperava hoje, veio '.$this->text($timestamp).'.');
    }

    // ---------------------------------------------------------- financeiro

    /**
     * @param  array<array-key, mixed>|string  $body
     * @param  array<string, string>  $headers
     */
    protected function financeiroReplies(array|string $body, int $status = 200, array $headers = []): void
    {
        $this->financeiro = fn (): PromiseInterface => Http::response($body, $status, $headers);
    }

    protected function financeiroIsDown(string $message = 'cURL error 7: connection refused'): void
    {
        $this->financeiro = fn (): never => throw new ConnectionException($message);
    }

    /**
     * @param  Closure(Request): PromiseInterface  $handler
     */
    protected function financeiroUses(Closure $handler): void
    {
        $this->financeiro = $handler;
    }

    /**
     * Uma resposta por ambiente, pelo `workspace.id` do corpo. Um Throwable é lançado como falha de rede.
     *
     * @param  array<int|string, array<array-key, mixed>|Throwable>  $replies
     */
    protected function financeiroRepliesPerWorkspace(array $replies): void
    {
        $this->financeiro = function (Request $request) use ($replies): PromiseInterface {
            /** @var array{workspace: array{id: int|string}} $body */
            $body = json_decode($request->body(), true, 512, JSON_THROW_ON_ERROR);
            $reply = $replies[$body['workspace']['id']] ?? throw new ConnectionException('ambiente sem resposta combinada');

            if ($reply instanceof Throwable) {
                throw $reply;
            }

            return Http::response($reply);
        };
    }

    /**
     * @param  list<Workspace>  $workspaces
     * @param  array<array-key, mixed>  $body
     */
    protected function financeiroRepliesToAll(array $workspaces, array $body): void
    {
        $this->financeiroRepliesPerWorkspace(array_fill_keys(array_map(fn (Workspace $w): int => $w->id, $workspaces), $body));
    }

    protected function requestCount(): int
    {
        return Http::recorded()->count();
    }

    // ----------------------------------------------------------------- log

    /**
     * Texto de cada registro do nível, com a mensagem e o contexto.
     *
     * @return list<string>
     */
    protected function logged(string $level): array
    {
        $texts = [];

        foreach ($this->logs as $event) {
            if ($event->level === $level) {
                $texts[] = $event->message.' '.json_encode($event->context, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR);
            }
        }

        return $texts;
    }

    protected function everythingLogged(): string
    {
        return implode("\n", array_merge(...array_map(fn (string $level): array => $this->logged($level), ['debug', 'info', 'notice', 'warning', 'error', 'critical', 'alert', 'emergency'])));
    }

    protected function assertNoSecretLeaked(string $secret = self::KEY): void
    {
        $this->assertStringNotContainsString($secret, $this->everythingLogged(), 'A chave apareceu no log.');
    }

    /**
     * Começa uma nova requisição: o que é scoped some, o que é singleton fica.
     */
    protected function newRequest(): void
    {
        $this->app?->forgetScopedInstances();
    }

    /**
     * Roda um comando. Com `$interactive`, `$answers` respondem às perguntas, na ordem.
     *
     * @param  array<string, mixed>  $input
     * @param  list<string>  $answers
     */
    protected function runCommand(string $name, array $input = [], array $answers = [], bool $interactive = false): CommandTester
    {
        $command = $this->app?->make(Kernel::class)->all()[$name] ?? null;
        $this->assertNotNull($command, "Comando $name não registrado.");

        $tester = new CommandTester($command);
        $tester->setInputs($answers);
        $tester->execute($input, ['interactive' => $interactive]);

        return $tester;
    }
}
