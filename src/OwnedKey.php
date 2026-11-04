<?php

declare(strict_types=1);

namespace Finatto\LicenseClient;

use Closure;
use Finatto\LicenseClient\Data\ActivatedKey;
use Finatto\LicenseClient\Data\KeyPayload;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Throwable;

final class OwnedKey
{
    public const REFRESH_AFTER_HOURS = 24;

    public const RETRY_AFTER_MINUTES = 60;

    private ?KeyPayload $current = null;

    public function __construct(
        private readonly Model $owner,
        private readonly KeyApi $api,
        private readonly TokenVerifier $verifier,
        private readonly ?Closure $reporter,
    ) {}

    public function activate(string $serial, ?string $document = null, ?string $instanceId = null): KeyPayload
    {
        $key = ActivatedKey::ownedBy($this->ownerId()) ?? new ActivatedKey(['owner_id' => $this->ownerId()]);

        $key->fill([
            'serial' => strtoupper(trim($serial)),
            'document' => self::digits($document),
            'instance_id' => $instanceId ?? $this->defaultInstanceId(),
            'jwks' => $key->serial === strtoupper(trim($serial)) ? $key->jwks : null,
        ]);

        return $this->remember($key, $this->api->activate($key, self::instanceUrl()));
    }

    public function validate(): KeyPayload
    {
        $key = ActivatedKey::ownedBy($this->ownerId()) ?? throw KeyException::notActivated();
        $reported = $this->reported();
        $key->forceFill(['checked_at' => Carbon::now()])->save();

        try {
            return $this->remember($key, $this->api->validate($key, $reported));
        } catch (KeyException $exception) {
            if ($exception->revokesLocalToken()) {
                $this->forget();
            }

            throw $exception;
        }
    }

    public function payload(): KeyPayload
    {
        if ($this->current !== null && ! $this->current->isOlderThan(self::REFRESH_AFTER_HOURS)) {
            return $this->current;
        }

        $key = ActivatedKey::ownedBy($this->ownerId());

        if ($key?->token === null) {
            throw KeyException::notActivated();
        }

        $stored = $this->verifiedToken($key);

        if ($stored !== null && ! $stored->isOlderThan(self::REFRESH_AFTER_HOURS)) {
            return $this->current = $stored;
        }

        if ($key->wasCheckedWithin(self::RETRY_AFTER_MINUTES)) {
            return $this->current = $stored ?? throw KeyException::expired();
        }

        return $stored === null ? $this->validate() : $this->refreshOrKeep($stored);
    }

    public function stored(): ?KeyPayload
    {
        $key = ActivatedKey::ownedBy($this->ownerId());

        return $key === null ? null : $this->verifiedToken($key);
    }

    public function tryPayload(): ?KeyPayload
    {
        try {
            return $this->payload();
        } catch (KeyException) {
            return null;
        } catch (Throwable $exception) {
            report($exception);

            return null;
        }
    }

    public function isActivated(): bool
    {
        return ActivatedKey::ownedBy($this->ownerId())?->token !== null;
    }

    public function isUsable(): bool
    {
        return $this->tryPayload()?->isUsable() ?? false;
    }

    public function hasModule(string $module, ?string $product = null): bool
    {
        $payload = $this->tryPayload();

        return $payload !== null && $payload->isUsable() && $payload->hasModule($module, $product);
    }

    public function feature(string $feature, mixed $default = null): mixed
    {
        return $this->tryPayload()?->feature($feature, $default) ?? $default;
    }

    public function allowsUsers(int $activeUsers): bool
    {
        $payload = $this->tryPayload();

        return $payload !== null && $payload->isUsable() && $payload->allowsUsers($activeUsers);
    }

    public function allowsUnits(int $units): bool
    {
        $payload = $this->tryPayload();

        return $payload !== null && $payload->isUsable() && $payload->allowsUnits($units);
    }

    public function forget(): void
    {
        ActivatedKey::query()->where('owner_id', $this->ownerId())->update(['token' => null]);
        $this->current = null;
    }

    /**
     * @return array<string, scalar|null>
     */
    private function reported(): array
    {
        $reported = $this->reporter === null ? [] : ($this->reporter)($this->owner);
        $values = [];

        foreach (is_array($reported) ? $reported : [] as $name => $value) {
            if (is_string($name) && (is_scalar($value) || $value === null)) {
                $values[$name] = $value;
            }
        }

        return $values;
    }

    private function refreshOrKeep(KeyPayload $stored): KeyPayload
    {
        try {
            return $this->validate();
        } catch (KeyException $exception) {
            if (! $exception->isTransient()) {
                throw $exception;
            }

            report($exception);

            return $this->current = $stored;
        }
    }

    private function verifiedToken(ActivatedKey $key): ?KeyPayload
    {
        if ($key->token === null || $key->jwks === null) {
            return null;
        }

        try {
            return $this->verifier->verify($key->token, $key->jwks, $key->serial);
        } catch (KeyException) {
            return null;
        }
    }

    private function remember(ActivatedKey $key, string $token): KeyPayload
    {
        $jwks = $key->jwks ?? $this->api->jwks();

        try {
            $payload = $this->verifier->verify($token, $jwks, $key->serial);
        } catch (KeyException $exception) {
            if ($exception->error !== TokenVerifier::UNKNOWN_SIGNING_KEY) {
                throw $exception;
            }

            $jwks = $this->api->jwks();
            $payload = $this->verifier->verify($token, $jwks, $key->serial);
        }

        $key->fill(['token' => $token, 'jwks' => $jwks, 'validated_at' => Carbon::now()])->save();

        return $this->current = $payload;
    }

    private function ownerId(): string
    {
        $ownerId = $this->owner->getKey();

        return is_int($ownerId) || is_string($ownerId) ? (string) $ownerId : throw new KeyException(
            'invalid_owner',
            'O dono da chave precisa estar salvo no banco.',
        );
    }

    private function defaultInstanceId(): string
    {
        $host = parse_url(self::instanceUrl() ?? '', PHP_URL_HOST);
        $host = is_string($host) && $host !== '' ? $host : (gethostname() ?: 'unknown-host');

        return $host.'/'.strtolower(class_basename($this->owner)).'-'.$this->ownerId();
    }

    private static function instanceUrl(): ?string
    {
        $url = config('app.url');

        return is_string($url) && $url !== '' ? $url : null;
    }

    private static function digits(?string $document): ?string
    {
        $digits = preg_replace('/\D/', '', $document ?? '');

        return $digits === '' || $digits === null ? null : $digits;
    }
}
