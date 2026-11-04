<?php

declare(strict_types=1);

namespace Finatto\LicenseClient;

use Finatto\LicenseClient\Data\ActivatedKey;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;

final readonly class KeyApi
{
    private const TIMEOUT_SECONDS = 10;

    private const CONNECT_TIMEOUT_SECONDS = 5;

    public function __construct(private Factory $http, private string $url, private string $token) {}

    public function activate(ActivatedKey $key, ?string $instanceUrl): string
    {
        return $this->tokenFrom($this->post('/api/v1/keys/activate', $key, ['instance_url' => $instanceUrl]));
    }

    /**
     * @param  array<string, scalar|null>  $reported
     */
    public function validate(ActivatedKey $key, array $reported): string
    {
        return $this->tokenFrom($this->post('/api/v1/keys/validate', $key, [
            'reported' => $reported === [] ? null : $reported,
        ]));
    }

    /**
     * @return array<array-key, mixed>
     */
    public function jwks(): array
    {
        $response = $this->send(fn (PendingRequest $request): Response => $request->get($this->url.'/api/v1/jwks'));
        $jwks = $response->json();

        if (! $response->successful() || ! is_array($jwks) || ! is_array($jwks['keys'] ?? null)) {
            throw KeyException::fromResponse($response);
        }

        return $jwks;
    }

    /**
     * @param  array<string, mixed>  $extra
     */
    private function post(string $path, ActivatedKey $key, array $extra): Response
    {
        $body = array_filter([
            'key' => $key->serial,
            'document' => $key->document,
            'instance_id' => $key->instance_id,
            ...$extra,
        ], fn (mixed $value): bool => $value !== null);

        return $this->send(fn (PendingRequest $request): Response => $request
            ->withToken($this->token)
            ->post($this->url.$path, $body));
    }

    /**
     * @param  callable(PendingRequest): Response  $call
     */
    private function send(callable $call): Response
    {
        $request = $this->http->acceptJson()->asJson()
            ->timeout(self::TIMEOUT_SECONDS)
            ->connectTimeout(self::CONNECT_TIMEOUT_SECONDS);

        try {
            return $call($request);
        } catch (ConnectionException $exception) {
            throw KeyException::unreachable($exception);
        }
    }

    private function tokenFrom(Response $response): string
    {
        $token = $response->json('token');

        if (! $response->successful() || ! is_string($token) || $token === '') {
            throw KeyException::fromResponse($response);
        }

        return $token;
    }
}
