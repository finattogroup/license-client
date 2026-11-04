<?php

declare(strict_types=1);

namespace Finatto\LicenseClient;

use Illuminate\Http\Client\Response;
use RuntimeException;
use Throwable;

final class KeyException extends RuntimeException
{
    public function __construct(
        public readonly string $error,
        string $message,
        public readonly int $status = 0,
        ?Throwable $previous = null,
    ) {
        parent::__construct($message, $status, $previous);
    }

    public static function notConfigured(): self
    {
        return new self('not_configured', 'Chame FinattoKey::configure() com o token do software no AppServiceProvider.');
    }

    public static function expired(): self
    {
        return new self('token_expired', 'O token da chave venceu e a API de chaves não respondeu na última tentativa.');
    }

    public static function notActivated(): self
    {
        return new self('not_activated', 'Esta instalação ainda não foi ativada. Rode php artisan finatto-key:activate.');
    }

    public static function unreachable(Throwable $previous): self
    {
        return new self('unreachable', 'A API de chaves não respondeu.', 0, $previous);
    }

    public static function invalidToken(string $reason, ?Throwable $previous = null): self
    {
        return new self('invalid_token', "O token da chave é inválido: {$reason}.", 0, $previous);
    }

    public static function fromResponse(Response $response): self
    {
        $error = $response->json('error');
        $message = $response->json('message');

        return new self(
            is_string($error) && $error !== '' ? $error : 'unexpected_response',
            is_string($message) && $message !== '' ? $message : "A API de chaves respondeu {$response->status()}.",
            $response->status(),
        );
    }

    public function isTransient(): bool
    {
        return $this->error === 'unreachable' || $this->status === 429 || $this->status >= 500;
    }

    public function revokesLocalToken(): bool
    {
        return in_array($this->error, ['key_not_found', 'instance_conflict', 'not_activated'], true);
    }
}
