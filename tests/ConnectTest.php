<?php

declare(strict_types=1);

namespace Finatto\LicenseClient\Tests;

use Finatto\LicenseClient\AccessException;
use Finatto\LicenseClient\Facades\FinattoAccess;
use Finatto\LicenseClient\Models\AccessRecord;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;

final class ConnectTest extends TestCase
{
    private function failsWith(string $key): AccessException
    {
        try {
            FinattoAccess::connect($this->workspace, $key);
        } catch (AccessException $e) {
            return $e;
        }

        $this->fail('Devia lançar AccessException.');
    }

    #[Test]
    public function a_valid_key_creates_the_row_in_observe_mode_without_counting_as_a_loss(): void
    {
        $this->financeiroReplies($this->answer(false));

        $record = FinattoAccess::connect($this->workspace, self::KEY);

        $this->assertInstanceOf(AccessRecord::class, $record);
        $row = $this->row();
        $this->assertSame('12', $row['owner_id']);
        $this->assertSame('observe', $row['mode']);
        $this->assertSame($this->answer(false), $row['answer']);
        $this->assertToday($row['answered_at']);
        $this->assertToday($row['checked_at']);
        $this->assertNull($row['last_error']);
        $this->assertNull($row['lost_at'], 'Ambiente novo não conta como perda.');
        $this->assertNull($row['held']);
        $this->assertGreaterThan(0, $row['revision']);
        $this->assertSame(self::KEY, Crypt::decryptString($this->text($row['key'])));
        $this->assertEquals($record->getKey(), FinattoAccess::for($this->workspace)?->getKey());
        $this->assertTrue(FinattoAccess::allows($this->workspace), 'Observar não bloqueia.');
    }

    #[Test]
    public function a_new_row_is_not_held_even_when_three_losses_already_happened_today(): void
    {
        foreach ($this->makeWorkspaces(3) as $other) {
            $this->addAnsweredRecord($other, $this->answer(), 'observe', ['lost_at' => now()->toDateTimeString()]);
        }
        $this->financeiroReplies($this->answer(false));

        FinattoAccess::connect($this->workspace, self::KEY);

        $this->assertSame($this->answer(false), $this->row()['answer']);
        $this->assertNull($this->row()['held']);
    }

    #[Test]
    public function the_request_carries_the_key_and_the_owner(): void
    {
        $this->financeiroReplies($this->answer());

        FinattoAccess::connect($this->workspace, self::KEY);

        Http::assertSent(fn (Request $request): bool => $request->url() === self::URL.'/api/v1/access'
            && $request->header('Authorization') === ['Bearer '.self::KEY]
            && data_get($request->data(), 'workspace') === ['id' => 12, 'name' => 'Transportes Silva - Matriz']);
    }

    #[Test]
    public function connect_tells_the_enforcement_state_of_the_row(): void
    {
        $this->addAnsweredRecord(null, $this->answer(), 'block_modules');
        $this->financeiroReplies($this->answer());

        FinattoAccess::connect($this->workspace, self::KEY);

        Http::assertSent(fn (Request $request): bool => data_get($request->data(), 'report.enforcing') === true);
    }

    #[Test]
    public function a_new_key_on_an_existing_row_swaps_the_key_and_keeps_the_mode(): void
    {
        $this->addAnsweredRecord(null, $this->answer(), 'block_modules', ['key' => 'chave-antiga-123456']);
        $before = $this->row();
        $this->financeiroReplies(['active' => true, 'modules' => ['tires' => true, 'fines' => true]]);

        FinattoAccess::connect($this->workspace, self::KEY);

        $row = $this->row();
        $this->assertSame(self::KEY, Crypt::decryptString($this->text($row['key'])));
        $this->assertSame('block_modules', $row['mode']);
        $this->assertSame(['active' => true, 'modules' => ['tires' => true, 'fines' => true]], $row['answer']);
        $this->assertGreaterThan($before['revision'], $row['revision']);
        $this->assertSame(1, DB::table('finatto_access')->count());
    }

    #[Test]
    public function a_new_key_whose_answer_loses_access_goes_through_the_hold_when_over_the_limit(): void
    {
        foreach ($this->makeWorkspaces(3) as $other) {
            $this->addAnsweredRecord($other, $this->answer(), 'observe', ['lost_at' => now()->toDateTimeString()]);
        }
        $this->addAnsweredRecord(null, $this->answer(), 'block_modules');
        $this->financeiroReplies($this->answer(false));

        FinattoAccess::connect($this->workspace, self::KEY);

        $row = $this->row();
        $this->assertSame($this->answer(false), $row['held']);
        $this->assertSame($this->answer(), $row['answer']);
        $this->assertNull($row['lost_at']);
        $this->assertTrue(FinattoAccess::allows($this->workspace, 'tires'));
    }

    #[Test]
    public function a_new_key_whose_answer_loses_access_applies_it_under_the_limit(): void
    {
        $this->addAnsweredRecord(null, $this->answer(), 'block_modules');
        $this->financeiroReplies($this->answer(false));

        FinattoAccess::connect($this->workspace, self::KEY);

        $this->assertSame($this->answer(false), $this->row()['answer']);
        $this->assertToday($this->row()['lost_at']);
        $this->assertFalse(FinattoAccess::allows($this->workspace));
    }

    /**
     * @return array<string, array{int, array<array-key, mixed>|string}>
     */
    public static function refusals(): array
    {
        return [
            'unknown or replaced key' => [401, ['message' => 'Chave não aceita.']],
            'key bound to another workspace' => [409, ['message' => 'Chave em uso em outro ambiente.']],
            'server error' => [500, 'erro'],
            'html with 200' => [200, '<html>ok</html>'],
            'invalid answer' => [200, ['active' => 'true', 'modules' => ['tires' => true]]],
            'active without module' => [200, ['active' => true, 'modules' => ['tires' => false]]],
            'redirect' => [302, ''],
            'created' => [201, ['active' => true, 'modules' => ['tires' => true]]],
        ];
    }

    /**
     * @param  array<array-key, mixed>|string  $body
     */
    #[Test]
    #[DataProvider('refusals')]
    public function a_refused_key_throws_and_leaves_the_existing_row_untouched(int $status, array|string $body): void
    {
        $this->addAnsweredRecord(null, $this->answer(), 'block_modules', ['key' => 'chave-antiga-123456', 'last_error' => 'x', 'checked_at' => now()->subDay()->toDateTimeString()]);
        $before = (array) DB::table('finatto_access')->first();
        $this->financeiroReplies($body, $status);

        $exception = $this->failsWith(self::KEY);

        $this->assertNotSame('', $exception->getMessage());
        $this->assertEquals($before, (array) DB::table('finatto_access')->first(), 'A chave antiga continua e nada muda.');
        $this->assertStringNotContainsString(self::KEY, (string) $exception);
    }

    #[Test]
    public function a_refused_key_creates_no_row(): void
    {
        $this->financeiroReplies(['message' => 'Chave não aceita.'], 401);

        $this->failsWith(self::KEY);

        $this->assertSame(0, DB::table('finatto_access')->count());
    }

    #[Test]
    public function the_financeiro_being_down_throws_a_clear_error_and_keeps_the_old_key(): void
    {
        $this->addAnsweredRecord(null, $this->answer(), 'block_modules', ['key' => 'chave-antiga-123456']);
        $before = (array) DB::table('finatto_access')->first();
        $this->financeiroIsDown('cURL error 7 '.self::KEY);

        $exception = $this->failsWith(self::KEY);

        $this->assertNotSame('', $exception->getMessage());
        $this->assertStringNotContainsString(self::KEY, (string) $exception);
        $this->assertEquals($before, (array) DB::table('finatto_access')->first());
        $this->assertNoSecretLeaked();
    }

    // -------------------------------------------------- formato da chave

    #[Test]
    public function spaces_and_line_breaks_around_the_key_are_trimmed(): void
    {
        $this->financeiroReplies($this->answer());

        FinattoAccess::connect($this->workspace, "  \n".self::KEY." \r\n");

        Http::assertSent(fn (Request $request): bool => $request->header('Authorization') === ['Bearer '.self::KEY]);
        $this->assertSame(self::KEY, Crypt::decryptString($this->text($this->row()['key'])));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function badKeys(): array
    {
        return [
            'empty' => [''],
            'only spaces' => ["  \n "],
            'inner space' => ['fnt live KEYSECRET1234'],
            'inner line break' => ["fnt_live_KEYSECRET\nX-Evil: 1"],
            'inner carriage return' => ["fnt_live_KEYSECRET\rX-Evil: 1"],
            'inner tab' => ["fnt_live\tKEYSECRET"],
            'null byte' => ["fnt_live_KEY\0SECRET"],
            'control character' => ["fnt_live_KEY\x07SECRET"],
            'delete character' => ["fnt_live_KEY\x7fSECRET"],
            'accented letter' => ['fnt_live_KEYSECRÉT'],
            'emoji' => ['fnt_live_KEYSECRET🔑'],
            'non breaking space' => ["fnt_live_KEY\u{00A0}SECRET"],
        ];
    }

    #[Test]
    #[DataProvider('badKeys')]
    public function an_invalid_key_is_refused_before_any_request(string $key): void
    {
        $this->addAnsweredRecord(null, $this->answer(), 'block_modules', ['key' => 'chave-antiga-123456']);
        $before = (array) DB::table('finatto_access')->first();

        $exception = $this->failsWith($key);

        Http::assertNothingSent();
        $this->assertNotSame('', $exception->getMessage());
        $this->assertEquals($before, (array) DB::table('finatto_access')->first());
        $this->assertStringNotContainsString('KEYSECR', (string) $exception, 'A chave inválida também não vai para a exceção.');
        $this->assertStringNotContainsString('KEYSECR', $this->everythingLogged());
    }

    // ------------------------------------------------- a chave não vaza

    #[Test]
    public function the_key_is_nowhere_in_clear_text(): void
    {
        $this->financeiroReplies($this->answer());

        $record = FinattoAccess::connect($this->workspace, self::KEY);

        $this->assertStringNotContainsString(self::KEY, json_encode($record->toArray(), JSON_THROW_ON_ERROR));
        $this->assertStringNotContainsString(self::KEY, $record->toJson());
        $this->assertStringNotContainsString(self::KEY, (string) json_encode($record));
        $this->assertArrayNotHasKey('key', $record->toArray());
        $this->assertStringNotContainsString(self::KEY, (string) json_encode((array) DB::table('finatto_access')->first()));
        $this->assertStringNotContainsString(self::KEY, (string) json_encode(FinattoAccess::for($this->workspace)?->toArray()));
        $this->assertNoSecretLeaked();
    }

    #[Test]
    public function the_key_is_nowhere_after_failures_in_connect_and_sync(): void
    {
        $this->financeiroReplies(['message' => self::KEY], 401);
        $this->failsWith(self::KEY);

        $this->financeiroReplies($this->answer());
        FinattoAccess::connect($this->workspace, self::KEY);
        $this->financeiroIsDown('cURL error 7: '.self::KEY);
        FinattoAccess::sync();
        $this->financeiroReplies(self::KEY, 200);
        FinattoAccess::sync();

        $this->assertStringNotContainsString(self::KEY, (string) json_encode((array) DB::table('finatto_access')->first()));
        $this->assertNoSecretLeaked();
    }

    // ------------------------------------------------------------ setMode, for, held

    #[Test]
    public function set_mode_without_a_row_throws(): void
    {
        $this->expectException(AccessException::class);

        FinattoAccess::setMode($this->workspace, \Finatto\LicenseClient\AccessMode::BlockModules);
    }

    #[Test]
    public function for_returns_the_row_or_null_by_model_int_or_string(): void
    {
        $this->assertNull(FinattoAccess::for($this->workspace));

        $this->addRecord();

        $this->assertNotNull(FinattoAccess::for($this->workspace));
        $this->assertNotNull(FinattoAccess::for(12));
        $this->assertNotNull(FinattoAccess::for('12'));
        $this->assertNull(FinattoAccess::for(13));
    }

    #[Test]
    public function set_mode_changes_only_the_mode(): void
    {
        $this->addAnsweredRecord();
        $before = $this->row();

        FinattoAccess::setMode(12, \Finatto\LicenseClient\AccessMode::BlockSuspended);

        $row = $this->row();
        $this->assertSame('block_suspended', $row['mode']);
        $this->assertSame($before['answer'], $row['answer']);
        $this->assertSame($before['key'], $row['key']);
    }
}
