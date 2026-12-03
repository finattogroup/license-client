<?php

declare(strict_types=1);

namespace Finatto\LicenseClient\Tests;

use Finatto\LicenseClient\Facades\FinattoAccess;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;

final class QueryTest extends TestCase
{
    private const MARK = 'CORPO-SECRETO-DO-FINANCEIRO';

    /**
     * @return array<string, mixed>
     */
    private function contractReport(): array
    {
        /** @var array{request: array{report: array<string, mixed>}} $contract */
        $contract = $this->contract();
        $report = $contract['request']['report'];
        unset($report['enforcing']);

        return $report;
    }

    /**
     * @return array<string, mixed>
     */
    private function sentBody(int $index = 0): array
    {
        $request = Http::recorded()->values()->get($index)[0] ?? null;
        $this->assertInstanceOf(Request::class, $request);

        /** @var array<string, mixed> $body */
        $body = json_decode($request->body(), true, 512, JSON_THROW_ON_ERROR);

        return $body;
    }

    private function answered(string $mode = 'observe'): void
    {
        $this->addAnsweredRecord(null, $this->answer(), $mode, ['last_error' => 'Erro antigo.']);
    }

    // -------------------------------------------------------------- contrato

    #[Test]
    public function the_request_follows_the_contract_exactly(): void
    {
        /** @var array{endpoint: string, headers: array<string, string>, request: array<string, mixed>, responses: array<string, array{body: array<string, mixed>}>} $contract */
        $contract = $this->contract();
        $this->configureAccess(report: fn (Model $owner): array => $this->contractReport());
        $this->addRecord(null, ['key' => self::KEY, 'mode' => 'observe']);
        $this->financeiroReplies($contract['responses']['active']['body']);

        FinattoAccess::sync();

        Http::assertSentCount(1);
        Http::assertSent(function (Request $request) use ($contract): bool {
            $expected = $contract['request'];
            $body = json_decode($request->body(), true, 512, JSON_THROW_ON_ERROR);

            $this->assertSame('POST', $request->method());
            $this->assertSame(self::URL.'/api/v1/access', $request->url());
            $this->assertSame(['Bearer '.self::KEY], $request->header('Authorization'));
            $this->assertStringContainsString('application/json', $request->hasHeader('Accept', 'application/json') ? 'application/json' : '');
            $this->assertTrue($request->isJson());
            $this->assertSame(['report', 'workspace'], $this->sorted(array_keys($request->data())));
            $this->assertSame(12, data_get($body, 'workspace.id'), 'O id mantém o tipo original.');
            $this->assertSame(data_get($expected, 'workspace'), data_get($body, 'workspace'));
            $this->assertSame($this->sorted(array_keys((array) data_get($expected, 'report'))), $this->sorted(array_keys((array) data_get($body, 'report'))));
            $this->assertEquals(data_get($expected, 'report'), data_get($body, 'report'));
            $this->assertSame(false, data_get($body, 'report.enforcing'));

            return true;
        });
    }

    /**
     * @param  array<array-key, mixed>  $keys
     * @return array<array-key, mixed>
     */
    private function sorted(array $keys): array
    {
        sort($keys);

        return $keys;
    }

    #[Test]
    public function a_trailing_slash_in_the_url_is_harmless(): void
    {
        $this->configureAccess(url: 'https://financeiro.test/');
        $this->answered();
        $this->financeiroReplies($this->answer());

        FinattoAccess::sync();

        Http::assertSent(fn (Request $request): bool => $request->url() === self::URL.'/api/v1/access');
    }

    #[Test]
    public function without_a_report_callback_only_enforcing_is_sent(): void
    {
        $this->answered();
        $this->financeiroReplies($this->answer());

        FinattoAccess::sync();

        $this->assertSame(['enforcing' => false], $this->sentBody()['report']);
    }

    #[Test]
    public function the_report_callback_gets_the_owner_and_the_package_enforcing_wins(): void
    {
        $seen = null;
        $this->configureAccess(report: function (Model $owner) use (&$seen): array {
            $seen = $owner;

            return ['vehicles_active' => 5, 'enforcing' => true];
        });
        $this->answered('observe');
        $this->financeiroReplies($this->answer());

        FinattoAccess::sync();

        $this->assertInstanceOf(Workspace::class, $seen);
        $this->assertSame(12, $seen->id);
        $this->assertSame(['vehicles_active' => 5, 'enforcing' => false], $this->sentBody()['report']);
    }

    /**
     * @return array<string, array{string, bool, bool}>
     */
    public static function enforcingCases(): array
    {
        return [
            'observe' => ['observe', false, false],
            'block_suspended' => ['block_suspended', false, true],
            'block_modules' => ['block_modules', false, true],
            'block_modules with emergency' => ['block_modules', true, false],
            'block_suspended with emergency' => ['block_suspended', true, false],
        ];
    }

    #[Test]
    #[DataProvider('enforcingCases')]
    public function enforcing_is_blocking_mode_with_no_emergency(string $mode, bool $emergency, bool $expected): void
    {
        $this->answered($mode);
        $emergency && FinattoAccess::release('Ana', 'Teste');
        $this->financeiroReplies($this->answer());

        FinattoAccess::sync();

        $this->assertSame($expected, data_get($this->sentBody(), 'report.enforcing'));
    }

    #[Test]
    public function a_string_key_owner_is_sent_with_its_original_type(): void
    {
        $tenant = new Tenant();
        $tenant->forceFill(['code' => 'acme-7', 'nome' => 'Acme Ltda'])->save();
        $this->configureAccess(owner: Tenant::class);
        $this->addAnsweredRecord('acme-7');
        $this->financeiroReplies($this->answer());

        FinattoAccess::sync();

        $this->assertSame(['id' => 'acme-7', 'name' => 'Acme Ltda'], $this->sentBody()['workspace']);
    }

    // ------------------------------------------------------- resposta válida

    #[Test]
    public function a_valid_answer_replaces_the_previous_one_and_clears_the_error(): void
    {
        $this->answered();
        $before = $this->row();
        $this->financeiroReplies(['active' => true, 'modules' => ['tires' => true, 'checklist' => false, 'extra' => true]]);

        FinattoAccess::sync();

        $row = $this->row();
        $this->assertSame(['active' => true, 'modules' => ['tires' => true, 'checklist' => false, 'extra' => true]], $row['answer']);
        $this->assertNull($row['last_error']);
        $this->assertToday($row['answered_at']);
        $this->assertToday($row['checked_at']);
        $this->assertGreaterThan($before['revision'], $row['revision']);
    }

    #[Test]
    public function unknown_fields_in_a_valid_answer_are_ignored_and_not_stored(): void
    {
        $this->answered();
        $this->financeiroReplies(['active' => true, 'modules' => ['tires' => true], 'note' => self::MARK]);

        FinattoAccess::sync();

        $this->assertSame(['active' => true, 'modules' => ['tires' => true]], $this->row()['answer']);
        $this->assertNull($this->row()['last_error']);
    }

    #[Test]
    public function an_inactive_answer_with_every_module_off_is_valid(): void
    {
        $this->answered();
        $this->financeiroReplies(['active' => false, 'modules' => ['tires' => false]]);

        FinattoAccess::sync();

        $this->assertSame(['active' => false, 'modules' => ['tires' => false]], $this->row()['answer']);
    }

    #[Test]
    public function the_contract_answers_active_and_inactive_are_both_accepted(): void
    {
        /** @var array{responses: array<string, array{body: array<string, mixed>}>} $contract */
        $contract = $this->contract();

        foreach (['inactive', 'active'] as $name) {
            DB::table('finatto_access')->delete();
            $this->addAnsweredRecord(null, $this->answer(! ($name === 'inactive')));
            $this->financeiroReplies($contract['responses'][$name]['body']);

            FinattoAccess::sync();

            $this->assertSame($contract['responses'][$name]['body'], $this->row()['answer'], $name);
        }
    }

    // ----------------------------------------------------- resposta inválida

    /**
     * @return array<string, array{int, array<array-key, mixed>|string, array<string, string>}>
     */
    public static function invalidReplies(): array
    {
        $json = ['Content-Type' => 'application/json'];
        $valid = ['active' => true, 'modules' => ['tires' => true]];
        $m = self::MARK;

        return [
            'html with 200' => [200, "<html><body>$m</body></html>", ['Content-Type' => 'text/html']],
            'empty body' => [200, '', []],
            'empty object' => [200, '{}', $json],
            'empty list' => [200, '[]', $json],
            'list instead of object' => [200, json_encode([$valid]) ?: '', $json],
            'list of booleans' => [200, '[true]', $json],
            'json scalar true' => [200, 'true', $json],
            'json text' => [200, json_encode($m) ?: '', $json],
            'json null' => [200, 'null', $json],
            'active as text false' => [200, json_encode(['active' => 'false', 'modules' => ['tires' => true], 'note' => $m]) ?: '', $json],
            'active as text true' => [200, json_encode(['active' => 'true', 'modules' => ['tires' => true]]) ?: '', $json],
            'active as number' => [200, json_encode(['active' => 1, 'modules' => ['tires' => true]]) ?: '', $json],
            'active null' => [200, json_encode(['active' => null, 'modules' => ['tires' => true]]) ?: '', $json],
            'active missing' => [200, json_encode(['modules' => ['tires' => true]]) ?: '', $json],
            'modules as text' => [200, json_encode(['active' => true, 'modules' => 'tires']) ?: '', $json],
            'modules as list of names' => [200, json_encode(['active' => true, 'modules' => ['tires']]) ?: '', $json],
            'module value as text' => [200, json_encode(['active' => true, 'modules' => ['tires' => 'true']]) ?: '', $json],
            'module value as number' => [200, json_encode(['active' => true, 'modules' => ['tires' => 1]]) ?: '', $json],
            'module value null' => [200, json_encode(['active' => true, 'modules' => ['tires' => true, 'fines' => null]]) ?: '', $json],
            'active without any module on' => [200, json_encode(['active' => true, 'modules' => ['tires' => false, 'fines' => false]]) ?: '', $json],
            'empty modules object' => [200, '{"active":true,"modules":{}}', $json],
            'empty modules list' => [200, '{"active":true,"modules":[]}', $json],
            'inactive with empty modules' => [200, '{"active":false,"modules":{}}', $json],
            'modules missing' => [200, '{"active":true}', $json],
            'status 201' => [201, json_encode($valid) ?: '', $json],
            'status 202' => [202, json_encode($valid) ?: '', $json],
            'status 204' => [204, '', []],
            'status 500' => [500, json_encode(['message' => $m]) ?: '', $json],
            'status 503' => [503, "<html>$m</html>", ['Content-Type' => 'text/html']],
            'status 302 with a valid body' => [302, json_encode($valid) ?: '', ['Location' => 'https://financeiro.example/api/v1/access']],
            'status 301' => [301, '', ['Location' => 'https://financeiro.example/api/v1/access']],
            'status 401' => [401, json_encode(['message' => $m]) ?: '', $json],
            'status 409' => [409, json_encode(['message' => $m]) ?: '', $json],
            'status 422' => [422, json_encode(['message' => $m]) ?: '', $json],
            'status 429' => [429, json_encode(['message' => $m]) ?: '', $json],
        ];
    }

    /**
     * @param  array<array-key, mixed>|string  $body
     * @param  array<string, string>  $headers
     */
    #[Test]
    #[DataProvider('invalidReplies')]
    public function an_invalid_reply_keeps_the_previous_answer_and_records_a_short_fixed_error(int $status, array|string $body, array $headers): void
    {
        $this->addAnsweredRecord(null, $this->answer(), 'block_modules', ['key' => self::KEY]);
        $before = $this->row();
        $this->financeiroReplies($body, $status, $headers);

        FinattoAccess::sync();

        $row = $this->row();
        $this->assertSame($before['answer'], $row['answer']);
        $this->assertSame($before['answered_at'], $row['answered_at']);
        $this->assertSame($before['held'], $row['held']);
        $this->assertSame($before['lost_at'], $row['lost_at']);
        $this->assertNotNull($row['last_error']);
        $this->assertToday($row['checked_at']);
        $this->assertLessThan(200, strlen($this->text($row['last_error'])));
        $this->assertStringNotContainsString(self::MARK, $this->text($row['last_error']), 'Nunca o corpo recebido.');
        $this->assertStringNotContainsString(self::KEY, $this->text($row['last_error']));
        $this->assertNoSecretLeaked();
        $this->assertTrue(FinattoAccess::allows($this->workspace, 'tires'), 'Resposta ruim nunca bloqueia nem libera por engano.');
    }

    #[Test]
    public function the_error_text_is_the_same_for_the_same_failure(): void
    {
        $this->addAnsweredRecord();
        $this->financeiroReplies('lixo', 200);

        FinattoAccess::sync();
        $first = $this->row()['last_error'];
        FinattoAccess::sync();

        $this->assertNotNull($first);
        $this->assertSame($first, $this->row()['last_error']);
    }

    #[Test]
    public function the_financeiro_being_down_keeps_the_answer_without_echoing_the_exception(): void
    {
        $this->addAnsweredRecord(null, $this->answer(), 'block_modules', ['key' => self::KEY]);
        $this->financeiroIsDown('cURL error 28: Operation timed out '.self::MARK.' Bearer '.self::KEY);

        FinattoAccess::sync();

        $row = $this->row();
        $this->assertSame($this->answer(), $row['answer']);
        $this->assertNotNull($row['last_error']);
        $this->assertToday($row['checked_at']);
        $this->assertStringNotContainsString(self::MARK, $this->text($row['last_error']));
        $this->assertNoSecretLeaked();
    }

    #[Test]
    public function the_next_valid_answer_after_failures_is_stored_and_clears_the_error(): void
    {
        $this->addAnsweredRecord();
        $this->financeiroReplies('lixo', 500);
        FinattoAccess::sync();
        $this->assertNotNull($this->row()['last_error']);

        $this->financeiroReplies(['active' => true, 'modules' => ['tires' => true]]);
        FinattoAccess::sync();

        $this->assertNull($this->row()['last_error']);
        $this->assertSame(['active' => true, 'modules' => ['tires' => true]], $this->row()['answer']);
    }

    #[Test]
    public function an_unanswered_row_stays_unanswered_after_a_bad_reply(): void
    {
        $this->addRecord();
        $this->financeiroReplies('<html>', 200);

        FinattoAccess::sync();

        $this->assertNull($this->row()['answer']);
        $this->assertNotNull($this->row()['last_error']);
        $this->assertTrue(FinattoAccess::allows($this->workspace));
    }

    // ------------------------------------------------ um erro não para os outros

    #[Test]
    public function a_network_error_does_not_stop_the_other_environments(): void
    {
        [$a, $b, $c] = $this->makeWorkspaces(3);
        foreach ([$a, $b, $c] as $workspace) {
            $this->addAnsweredRecord($workspace, $this->answer());
        }
        $this->financeiroRepliesPerWorkspace([
            $a->id => new ConnectionException('fora do ar'),
            $b->id => ['active' => true, 'modules' => ['tires' => true]],
            $c->id => ['active' => true, 'modules' => ['tires' => true, 'fines' => true]],
        ]);

        FinattoAccess::sync();

        $this->assertNotNull($this->row($a)['last_error']);
        $this->assertSame(['active' => true, 'modules' => ['tires' => true]], $this->row($b)['answer']);
        $this->assertSame(['active' => true, 'modules' => ['tires' => true, 'fines' => true]], $this->row($c)['answer']);
    }

    #[Test]
    public function a_key_that_cannot_be_decrypted_does_not_stop_the_other_environments(): void
    {
        [$a, $b] = $this->makeWorkspaces(2);
        $this->addAnsweredRecord($a, $this->answer(), 'observe', ['raw_key' => 'isto-nao-foi-cifrado-com-esta-app-key']);
        $this->addAnsweredRecord($b, $this->answer());
        $this->financeiroRepliesToAll([$a, $b], ['active' => true, 'modules' => ['tires' => true]]);

        FinattoAccess::sync();

        $this->assertNotNull($this->row($a)['last_error']);
        $this->assertSame($this->answer(), $this->row($a)['answer']);
        $this->assertSame(['active' => true, 'modules' => ['tires' => true]], $this->row($b)['answer']);
        $this->assertSame(1, $this->requestCount(), 'Sem chave não há requisição.');
    }

    #[Test]
    public function an_app_key_change_makes_every_key_unreadable_without_throwing(): void
    {
        $this->addAnsweredRecord(null, $this->answer(), 'block_modules');
        config(['app.key' => 'base64:'.base64_encode(random_bytes(32))]);
        $this->app?->forgetInstance('encrypter');
        Crypt::clearResolvedInstance('encrypter');
        $this->financeiroReplies(['active' => false, 'modules' => ['tires' => false]]);

        FinattoAccess::sync();

        Http::assertNothingSent();
        $this->assertSame($this->answer(), $this->row()['answer']);
        $this->assertNotNull($this->row()['last_error']);
    }

    #[Test]
    public function a_deleted_owner_does_not_stop_the_other_environments(): void
    {
        [$gone, $kept] = $this->makeWorkspaces(2);
        $this->addAnsweredRecord($gone);
        $this->addAnsweredRecord($kept);
        $gone->delete();
        $this->financeiroRepliesToAll([$kept], ['active' => true, 'modules' => ['tires' => true]]);

        FinattoAccess::sync();

        $this->assertSame($this->answer(), $this->row($gone)['answer']);
        $this->assertNotNull($this->row($gone)['last_error']);
        $this->assertSame(['active' => true, 'modules' => ['tires' => true]], $this->row($kept)['answer']);
    }

    #[Test]
    public function a_report_callback_that_throws_does_not_stop_anyone_and_the_query_still_goes_out(): void
    {
        [$a, $b] = $this->makeWorkspaces(2);
        $this->addAnsweredRecord($a, $this->answer(), 'observe', ['checked_at' => now()->toDateTimeString()]);
        $this->addAnsweredRecord($b, $this->answer(), 'observe', ['checked_at' => now()->toDateTimeString()]);
        $this->configureAccess(report: fn (): array => throw new RuntimeException('contagem quebrada '.self::MARK));
        $this->financeiroRepliesToAll([$a, $b], ['active' => true, 'modules' => ['tires' => true]]);

        FinattoAccess::sync();

        $this->assertSame(2, $this->requestCount());
        $this->assertSame(['enforcing' => false], $this->sentBody()['report']);
        $this->assertSame(['active' => true, 'modules' => ['tires' => true]], $this->row($a)['answer']);
        $this->assertSame(['active' => true, 'modules' => ['tires' => true]], $this->row($b)['answer']);
        $this->assertCount(1, $this->logged('warning'), 'Aviso no máximo uma vez por execução.');
    }

    /**
     * @return array<string, array{\Closure(): mixed}>
     */
    public static function uselessReports(): array
    {
        return [
            'resource' => [fn (): array => ['stream' => fopen('php://memory', 'r')]],
            'not an array' => [fn (): string => 'texto solto'],
            'null' => [fn (): null => null],
        ];
    }

    /**
     * @param  \Closure(): mixed  $report
     */
    #[Test]
    #[DataProvider('uselessReports')]
    public function a_useless_report_falls_back_to_enforcing_only(\Closure $report): void
    {
        $this->addAnsweredRecord(null, $this->answer(), 'observe', ['checked_at' => now()->toDateTimeString()]);
        $this->configureAccess(report: $report);
        $this->financeiroReplies(['active' => true, 'modules' => ['tires' => true]]);

        FinattoAccess::sync();

        $this->assertSame(['enforcing' => false], $this->sentBody()['report']);
        $this->assertSame(['active' => true, 'modules' => ['tires' => true]], $this->row()['answer']);
    }

    #[Test]
    public function sync_without_rows_sends_nothing(): void
    {
        FinattoAccess::sync();

        Http::assertNothingSent();
    }

    // -------------------------------------------------- resposta atrasada

    #[Test]
    public function an_answer_that_arrives_after_the_key_was_changed_is_discarded(): void
    {
        $this->addAnsweredRecord(null, $this->answer(), 'block_modules', ['key' => 'chave-antiga']);
        $this->financeiroUses(function (Request $request): \GuzzleHttp\Promise\PromiseInterface {
            // Enquanto a consulta está no ar, alguém troca a chave.
            DB::table('finatto_access')->where('owner_id', '12')->update([
                'key' => Crypt::encryptString('chave-nova'),
                'revision' => DB::raw('revision + 1'),
            ]);

            return Http::response(['active' => false, 'modules' => ['tires' => false]]);
        });

        FinattoAccess::sync();

        $row = $this->row();
        $this->assertSame($this->answer(), $row['answer'], 'A resposta da chave antiga não vale.');
        $this->assertNull($row['lost_at']);
        $this->assertSame('chave-nova', Crypt::decryptString($this->text($row['key'])));
        $this->assertTrue(FinattoAccess::allows($this->workspace, 'tires'));
    }

    #[Test]
    public function a_connect_that_finishes_during_a_sync_wins_over_the_sync(): void
    {
        $this->addAnsweredRecord(null, $this->answer(), 'block_modules', ['key' => 'chave-antiga']);
        $calls = 0;
        $this->financeiroUses(function (Request $request) use (&$calls): \GuzzleHttp\Promise\PromiseInterface {
            $calls++;

            if ($calls === 1) {
                FinattoAccess::connect($this->workspace, 'chave-nova-0123456789');
            }

            return Http::response($calls === 1 ? ['active' => false, 'modules' => ['tires' => false]] : ['active' => true, 'modules' => ['tires' => true, 'fines' => true]]);
        });

        FinattoAccess::sync();

        $this->assertSame(2, $calls);
        $this->assertSame(['active' => true, 'modules' => ['tires' => true, 'fines' => true]], $this->row()['answer']);
        $this->assertSame('chave-nova-0123456789', Crypt::decryptString($this->text($this->row()['key'])));
    }

    #[Test]
    public function every_stored_answer_bumps_the_revision(): void
    {
        $this->addAnsweredRecord();
        $this->financeiroReplies(['active' => true, 'modules' => ['tires' => true]]);

        FinattoAccess::sync();
        $first = (int) $this->text($this->row()['revision']);
        FinattoAccess::sync();

        $this->assertGreaterThan(0, $first);
        $this->assertGreaterThan($first, (int) $this->text($this->row()['revision']));
    }

    // ----------------------------------------------------------------- URL

    /**
     * @return array<string, array{string|null}>
     */
    public static function missingUrls(): array
    {
        return ['null' => [null], 'empty' => [''], 'blank' => ['   ']];
    }

    #[Test]
    #[DataProvider('missingUrls')]
    public function a_missing_url_does_not_throw_at_boot_and_never_blocks(?string $url): void
    {
        $this->configureAccess(url: $url);
        $this->addAnsweredRecord(null, $this->answer(), 'block_modules');

        FinattoAccess::sync();

        Http::assertNothingSent();
        $this->assertSame($this->answer(), $this->row()['answer']);
        $this->assertFalse(FinattoAccess::allows($this->workspace, 'maintenance'), 'A resposta guardada continua valendo.');
    }

    #[Test]
    #[DataProvider('missingUrls')]
    public function connect_without_a_url_is_refused_with_a_clear_message(?string $url): void
    {
        $this->configureAccess(url: $url);

        try {
            FinattoAccess::connect($this->workspace, self::KEY);
            $this->fail('Devia lançar AccessException.');
        } catch (\Finatto\LicenseClient\AccessException $e) {
            $this->assertNotSame('', $e->getMessage());
        }

        Http::assertNothingSent();
        $this->assertSame(0, DB::table('finatto_access')->count());
    }

    #[Test]
    public function an_http_url_is_refused_in_production_and_nothing_is_sent(): void
    {
        $this->app?->detectEnvironment(fn (): string => 'production');
        $this->configureAccess(url: 'http://financeiro.test');
        $this->addAnsweredRecord(null, $this->answer(), 'block_modules', ['key' => self::KEY]);
        $this->financeiroReplies(['active' => false, 'modules' => ['tires' => false]]);

        FinattoAccess::sync();

        Http::assertNothingSent();
        $this->assertSame($this->answer(), $this->row()['answer']);
        $this->assertNotNull($this->row()['last_error']);

        $this->expectException(\Finatto\LicenseClient\AccessException::class);
        FinattoAccess::connect($this->workspace, self::KEY);
    }

    #[Test]
    public function an_https_url_is_accepted_in_production(): void
    {
        $this->app?->detectEnvironment(fn (): string => 'production');
        $this->addAnsweredRecord();
        $this->financeiroReplies(['active' => true, 'modules' => ['tires' => true]]);

        FinattoAccess::sync();

        $this->assertSame(1, $this->requestCount());
        $this->assertNull($this->row()['last_error']);
    }
}
