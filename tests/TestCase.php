<?php

declare(strict_types=1);

namespace Finatto\LicenseClient\Tests;

use Finatto\LicenseClient\FinattoKey;
use Finatto\LicenseClient\FinattoKeyServiceProvider;
use Finatto\LicenseClient\OwnedKey;
use Finatto\LicenseClient\Tests\Fixtures\Workspace;
use Firebase\JWT\JWT;
use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use LogicException;
use Orchestra\Testbench\TestCase as Orchestra;

abstract class TestCase extends Orchestra
{
    use RefreshDatabase;

    protected const SERIAL = 'FNTCH-7K2MQ-9XHTD';

    protected const DOCUMENT = '66419483000171';

    protected const API_TOKEN = 'fnt_test_token';

    protected Workspace $workspace;

    /** @var array<string, PromiseInterface> */
    private array $routes = [];

    /** @var array<string, string> */
    private array $secretKeys = [];

    /** @var array<string, string> */
    private array $publicKeys = [];

    protected function setUp(): void
    {
        parent::setUp();

        Http::fake(fn (Request $request): PromiseInterface => $this->routeFor($request));
        $this->workspace = Workspace::query()->create(['nome' => 'MemphisLab']);
        $this->reconfigure();
    }

    protected function defineDatabaseMigrations(): void
    {
        Schema::create('workspaces', function (Blueprint $table): void {
            $table->id();
            $table->string('nome');
            $table->timestamps();
        });
    }

    protected function key(?Workspace $workspace = null): OwnedKey
    {
        return $this->finattoKey()->for($workspace ?? $this->workspace);
    }

    protected function reconfigure(): void
    {
        $this->app?->forgetInstance(FinattoKey::class);
        $this->finattoKey()->configure(self::API_TOKEN, Workspace::class, 'https://financeiro.test');
    }

    /**
     * @param  array<array-key, mixed>  $body
     */
    protected function respond(string $endpoint, array $body, int $status = 200): void
    {
        $this->routes[$endpoint] = Http::response($body, $status);
    }

    protected function respondWithToken(string $endpoint, string $token): void
    {
        $this->respond($endpoint, ['token' => $token]);
        $this->routes['jwks'] ??= Http::response($this->jwks());
    }

    /**
     * @return list<class-string>
     */
    protected function getPackageProviders($app): array
    {
        return [FinattoKeyServiceProvider::class];
    }

    protected function defineEnvironment($app): void
    {
        $app->make('config')->set('app.url', 'https://memphislab.steersync.test');
    }

    protected function finattoKey(): FinattoKey
    {
        return $this->app?->make(FinattoKey::class) ?? throw new LogicException('Aplicação não iniciada.');
    }

    private function routeFor(Request $request): PromiseInterface
    {
        $endpoint = basename((string) parse_url($request->url(), PHP_URL_PATH));

        return $this->routes[$endpoint] ?? throw new LogicException("Requisição inesperada: {$request->url()}");
    }

    /**
     * @param  array<string, mixed>  $key
     * @param  array<string, mixed>  $claims
     */
    protected function signedToken(array $key = [], array $claims = [], string $kid = 'k1'): string
    {
        $issuedAt = Carbon::now()->getTimestamp();

        $payload = array_replace([
            'iss' => FinattoKey::ISSUER,
            'sub' => self::SERIAL,
            'aud' => 'steersync',
            'iat' => $issuedAt,
            'exp' => $issuedAt + 48 * 3600,
            'key' => array_replace([
                'serial' => self::SERIAL,
                'environment' => 'production',
                'state' => 'active',
                'block_reason' => null,
                'valid_until' => '2026-12-31',
                'access_limit' => 10,
                'units_limit' => 5,
            ], $key),
            'client' => ['id' => 42, 'legal_name' => 'MemphisLab', 'trade_name' => null, 'document' => self::DOCUMENT],
            'products' => [['key' => 'frota', 'name' => 'Finatto Frota', 'modules' => [['key' => 'vehicles', 'name' => 'Veículos']]]],
            'features' => ['policy-password' => true, 'max-upload-mb' => 20],
            'activation' => ['instance_id' => 'memphislab.steersync.test/workspace-1', 'activated_at' => '2026-11-04T10:00:00Z'],
        ], $claims);

        return JWT::encode($payload, base64_encode($this->secretKey($kid)), 'EdDSA', $kid);
    }

    /**
     * @return array{keys: list<array<string, string>>}
     */
    protected function jwks(string ...$kids): array
    {
        $kids = $kids === [] ? ['k1'] : array_values($kids);

        return ['keys' => array_map(fn (string $kid): array => [
            'kty' => 'OKP',
            'crv' => 'Ed25519',
            'alg' => 'EdDSA',
            'use' => 'sig',
            'kid' => $kid,
            'x' => JWT::urlsafeB64Encode($this->publicKey($kid)),
        ], $kids)];
    }

    private function secretKey(string $kid): string
    {
        $this->generate($kid);

        return $this->secretKeys[$kid];
    }

    private function publicKey(string $kid): string
    {
        $this->generate($kid);

        return $this->publicKeys[$kid];
    }

    private function generate(string $kid): void
    {
        if (isset($this->secretKeys[$kid])) {
            return;
        }

        $pair = sodium_crypto_sign_keypair();
        $this->secretKeys[$kid] = sodium_crypto_sign_secretkey($pair);
        $this->publicKeys[$kid] = sodium_crypto_sign_publickey($pair);
    }
}
