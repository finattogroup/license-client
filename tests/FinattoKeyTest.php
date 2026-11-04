<?php

declare(strict_types=1);

namespace Finatto\LicenseClient\Tests;

use Finatto\LicenseClient\Data\ActivatedKey;
use Finatto\LicenseClient\Data\KeyState;
use Finatto\LicenseClient\FinattoKey;
use Finatto\LicenseClient\KeyException;
use Finatto\LicenseClient\Tests\Fixtures\Workspace;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\Test;

final class FinattoKeyTest extends TestCase
{
    #[Test]
    public function it_activates_and_stores_the_key_for_the_workspace(): void
    {
        $this->respondWithToken('activate', $this->signedToken());

        $payload = $this->key()->activate('fntch-7k2mq-9xhtd', '66.419.483/0001-71');

        $this->assertSame(KeyState::Active, $payload->state);
        $this->assertTrue($payload->hasModule('vehicles', 'frota'));
        $this->assertSame(20, $payload->feature('max-upload-mb'));
        $this->assertSame(self::SERIAL, ActivatedKey::ownedBy((string) $this->workspace->id)?->serial);
        Http::assertSent(fn (Request $request): bool => $request->url() === 'https://financeiro.test/api/v1/keys/activate'
            && $request->hasHeader('Authorization', 'Bearer '.self::API_TOKEN)
            && $request['key'] === self::SERIAL
            && $request['document'] === self::DOCUMENT
            && $request['instance_id'] === 'memphislab.steersync.test/workspace-1'
            && $request['instance_url'] === 'https://memphislab.steersync.test');
    }

    #[Test]
    public function it_keeps_each_workspace_with_its_own_key(): void
    {
        $other = Workspace::query()->create(['nome' => 'Wicka']);
        $this->activate();

        $this->assertTrue($this->key()->isUsable());
        $this->assertFalse($this->key($other)->isActivated());
        $this->assertFalse($this->key($other)->isUsable());
        $this->assertFalse($this->key($other)->hasModule('vehicles'));
    }

    #[Test]
    public function it_answers_the_units_and_users_limits(): void
    {
        $this->activate();

        $this->assertTrue($this->key()->allowsUnits(5));
        $this->assertFalse($this->key()->allowsUnits(6));
        $this->assertTrue($this->key()->allowsUsers(10));
        $this->assertFalse($this->key()->allowsUsers(11));
    }

    #[Test]
    public function it_reads_a_fresh_token_from_the_database_without_calling_the_api(): void
    {
        $this->activate();
        $this->reconfigure();

        $this->assertTrue($this->key()->isUsable());
        $this->assertTrue($this->key()->feature('policy-password'));
        Http::assertSentCount(2);
    }

    #[Test]
    public function it_revalidates_a_stale_token_and_sends_the_reported_usage(): void
    {
        $this->activate();
        $this->travel(25)->hours();
        $this->reconfigure();
        $this->respondWithToken('validate', $this->signedToken(['access_limit' => 25]));
        $this->finattoKey()->reportUsing(fn (Workspace $workspace): array => ['workspace' => $workspace->nome]);

        $this->assertSame(25, $this->key()->payload()->accessLimit);
        Http::assertSent(fn (Request $request): bool => str_ends_with($request->url(), '/validate')
            && $request['reported'] === ['workspace' => 'MemphisLab']);
    }

    #[Test]
    public function it_keeps_the_stale_token_while_the_api_is_down_and_retries_once_per_hour(): void
    {
        $this->activate();
        $this->travel(25)->hours();
        $this->respond('validate', ['error' => 'down'], 503);

        $this->reconfigure();
        $this->assertTrue($this->key()->isUsable());
        $this->reconfigure();
        $this->assertTrue($this->key()->isUsable());

        Http::assertSentCount(3);
    }

    #[Test]
    public function it_fails_closed_when_the_token_expired_and_the_api_is_down(): void
    {
        $this->activate();
        $this->travel(49)->hours();
        $this->respond('validate', ['error' => 'down'], 503);
        $this->reconfigure();

        $this->assertFalse($this->key()->isUsable());
        $this->assertFalse($this->key()->allowsUnits(1));
        $this->assertSame('fallback', $this->key()->feature('policy-password', 'fallback'));
    }

    #[Test]
    public function it_forgets_the_token_when_the_api_revokes_the_activation(): void
    {
        $this->activate();
        $this->respond('validate', ['error' => 'instance_conflict', 'message' => 'Outra instância.'], 409);

        try {
            $this->key()->validate();
            $this->fail('A validação deveria ter sido recusada.');
        } catch (KeyException $exception) {
            $this->assertSame('instance_conflict', $exception->error);
        }

        $this->assertFalse($this->key()->isActivated());
        $this->assertNull($this->key()->tryPayload());
        Http::assertSentCount(3);
    }

    #[Test]
    public function it_returns_a_blocked_key_as_blocked_and_denies_modules(): void
    {
        $this->activate(['state' => 'blocked_manual', 'block_reason' => 'Contrato suspenso']);

        $payload = $this->key()->payload();

        $this->assertTrue($payload->isBlocked());
        $this->assertSame('Contrato suspenso', $payload->blockReason);
        $this->assertFalse($this->key()->isUsable());
        $this->assertFalse($this->key()->hasModule('vehicles'));
    }

    #[Test]
    public function it_refetches_the_jwks_when_the_signing_key_rotates(): void
    {
        $this->activate();
        $this->respond('validate', ['token' => $this->signedToken(kid: 'k2')]);
        $this->respond('jwks', $this->jwks('k2', 'k1'));

        $this->assertTrue($this->key()->validate()->isUsable());
        $this->assertSame('k2', data_get(ActivatedKey::ownedBy('1')?->jwks, 'keys.0.kid'));
    }

    #[Test]
    public function it_keeps_the_previous_activation_when_a_new_one_is_refused(): void
    {
        $this->activate();
        $this->respond('activate', ['error' => 'key_not_found', 'message' => 'Chave não encontrada.'], 404);

        try {
            $this->key()->activate('FNTCH-00000-00000', self::DOCUMENT);
        } catch (KeyException) {
        }

        $this->reconfigure();
        $this->assertSame(self::SERIAL, $this->key()->payload()->serial);
    }

    #[Test]
    public function it_rejects_a_token_issued_for_another_key(): void
    {
        $this->respondWithToken('activate', $this->signedToken(claims: ['sub' => 'FNTCH-00000-00000']));

        $this->expectExceptionObject(KeyException::invalidToken('o token pertence a outra chave'));

        $this->key()->activate(self::SERIAL, self::DOCUMENT);
    }

    #[Test]
    public function it_requires_the_configuration_in_code(): void
    {
        $this->app?->forgetInstance(FinattoKey::class);

        $this->expectExceptionObject(KeyException::notConfigured());

        $this->key();
    }

    #[Test]
    public function it_refuses_an_owner_of_another_model(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->finattoKey()->for(new ActivatedKey());
    }

    #[Test]
    public function it_accepts_a_development_key_without_document(): void
    {
        $this->respondWithToken('activate', $this->signedToken(['environment' => 'development'], ['client' => null]));

        $payload = $this->key()->activate(self::SERIAL, instanceId: 'dev-box');

        $this->assertTrue($payload->isDevelopment());
        $this->assertNull($payload->client);
        Http::assertSent(fn (Request $request): bool => str_ends_with($request->url(), '/activate')
            && ! isset($request['document'])
            && $request['instance_id'] === 'dev-box');
    }

    /**
     * @param  array<string, mixed>  $key
     */
    private function activate(array $key = []): void
    {
        $this->respondWithToken('activate', $this->signedToken($key));
        $this->key()->activate(self::SERIAL, self::DOCUMENT);
    }
}
