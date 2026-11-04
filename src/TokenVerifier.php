<?php

declare(strict_types=1);

namespace Finatto\LicenseClient;

use Finatto\LicenseClient\Data\KeyPayload;
use Firebase\JWT\BeforeValidException;
use Firebase\JWT\ExpiredException;
use Firebase\JWT\JWK;
use Firebase\JWT\JWT;
use Firebase\JWT\SignatureInvalidException;
use Illuminate\Support\Carbon;
use Throwable;
use UnexpectedValueException;

final readonly class TokenVerifier
{
    public const UNKNOWN_SIGNING_KEY = 'unknown_signing_key';

    public const EXPIRED = 'token_expired';

    private const CLOCK_LEEWAY_SECONDS = 60;

    public function __construct(private string $issuer) {}

    /**
     * @param  array<array-key, mixed>  $jwks
     */
    public function verify(string $token, array $jwks, string $serial): KeyPayload
    {
        $claims = $this->decode($token, $jwks);

        if (($claims['iss'] ?? null) !== $this->issuer) {
            throw KeyException::invalidToken('emissor diferente de '.$this->issuer);
        }

        if (($claims['sub'] ?? null) !== $serial) {
            throw KeyException::invalidToken('o token pertence a outra chave');
        }

        return KeyPayload::fromClaims($claims, $token);
    }

    /**
     * @param  array<array-key, mixed>  $jwks
     * @return array<array-key, mixed>
     */
    private function decode(string $token, array $jwks): array
    {
        [$timestamp, $leeway] = [JWT::$timestamp, JWT::$leeway];
        [JWT::$timestamp, JWT::$leeway] = [Carbon::now()->getTimestamp(), self::CLOCK_LEEWAY_SECONDS];

        try {
            $decoded = JWT::decode($token, JWK::parseKeySet($jwks));
            $claims = json_decode(json_encode($decoded, JSON_THROW_ON_ERROR), true, 32, JSON_THROW_ON_ERROR);
        } catch (ExpiredException $exception) {
            throw new KeyException(self::EXPIRED, 'O token da chave venceu.', 0, $exception);
        } catch (BeforeValidException $exception) {
            throw KeyException::invalidToken('emitido no futuro', $exception);
        } catch (SignatureInvalidException $exception) {
            throw new KeyException(self::UNKNOWN_SIGNING_KEY, 'Assinatura não confere com o JWKS local.', 0, $exception);
        } catch (UnexpectedValueException $exception) {
            throw $this->lookupFailure($exception);
        } catch (Throwable $exception) {
            throw KeyException::invalidToken($exception->getMessage(), $exception);
        } finally {
            [JWT::$timestamp, JWT::$leeway] = [$timestamp, $leeway];
        }

        return is_array($claims) ? $claims : throw KeyException::invalidToken('payload vazio');
    }

    private function lookupFailure(UnexpectedValueException $exception): KeyException
    {
        return str_contains($exception->getMessage(), '"kid"')
            ? new KeyException(self::UNKNOWN_SIGNING_KEY, 'Chave de assinatura desconhecida.', 0, $exception)
            : KeyException::invalidToken($exception->getMessage(), $exception);
    }
}
