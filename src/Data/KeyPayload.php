<?php

declare(strict_types=1);

namespace Finatto\LicenseClient\Data;

use Carbon\CarbonImmutable;
use Finatto\LicenseClient\KeyException;

final readonly class KeyPayload
{
    /**
     * @param  array{id: int, legal_name: string, trade_name: ?string, document: string}|null  $client
     * @param  array<string, list<string>>  $modules
     * @param  array<string, mixed>  $features
     */
    public function __construct(
        public string $serial,
        public string $environment,
        public KeyState $state,
        public ?string $blockReason,
        public ?CarbonImmutable $validUntil,
        public ?int $accessLimit,
        public ?int $unitsLimit,
        public ?array $client,
        public array $modules,
        public array $features,
        public ?string $instanceId,
        public CarbonImmutable $issuedAt,
        public CarbonImmutable $expiresAt,
        public string $token,
    ) {}

    /**
     * @param  array<array-key, mixed>  $claims
     */
    public static function fromClaims(array $claims, string $token): self
    {
        $key = self::section($claims, 'key') ?? throw KeyException::invalidToken('sem o bloco key');
        $state = KeyState::tryFrom(self::string($key, 'state') ?? '') ?? throw KeyException::invalidToken('estado desconhecido');
        $validUntil = self::string($key, 'valid_until');

        return new self(
            serial: self::string($key, 'serial') ?? throw KeyException::invalidToken('sem serial'),
            environment: self::string($key, 'environment') ?? 'production',
            state: $state,
            blockReason: self::string($key, 'block_reason'),
            validUntil: $validUntil === null ? null : CarbonImmutable::parse($validUntil)->endOfDay(),
            accessLimit: self::limit($key, 'access_limit'),
            unitsLimit: self::limit($key, 'units_limit'),
            client: self::client($claims),
            modules: self::modules($claims),
            features: self::features($claims),
            instanceId: self::string(self::section($claims, 'activation') ?? [], 'instance_id'),
            issuedAt: CarbonImmutable::createFromTimestamp(self::timestamp($claims, 'iat')),
            expiresAt: CarbonImmutable::createFromTimestamp(self::timestamp($claims, 'exp')),
            token: $token,
        );
    }

    public function isUsable(): bool
    {
        return $this->state->isUsable();
    }

    public function isBlocked(): bool
    {
        return $this->state->isBlocked();
    }

    public function isDevelopment(): bool
    {
        return $this->environment === 'development';
    }

    public function allowsUsers(int $activeUsers): bool
    {
        return $this->accessLimit === null || $activeUsers <= $this->accessLimit;
    }

    public function allowsUnits(int $units): bool
    {
        return $this->unitsLimit === null || $units <= $this->unitsLimit;
    }

    public function hasProduct(string $product): bool
    {
        return array_key_exists($product, $this->modules);
    }

    public function hasModule(string $module, ?string $product = null): bool
    {
        $modules = $product === null ? array_merge([], ...array_values($this->modules)) : $this->modules[$product] ?? [];

        return in_array($module, $modules, true);
    }

    public function feature(string $feature, mixed $default = null): mixed
    {
        return $this->features[$feature] ?? $default;
    }

    public function featureEnabled(string $feature): bool
    {
        return $this->feature($feature) === true;
    }

    public function isOlderThan(int $hours): bool
    {
        return $this->issuedAt->addHours($hours)->isPast();
    }

    /**
     * @param  array<array-key, mixed>  $claims
     * @return array{id: int, legal_name: string, trade_name: ?string, document: string}|null
     */
    private static function client(array $claims): ?array
    {
        $client = self::section($claims, 'client');

        if ($client === null) {
            return null;
        }

        return [
            'id' => is_int($client['id'] ?? null) ? $client['id'] : 0,
            'legal_name' => self::string($client, 'legal_name') ?? '',
            'trade_name' => self::string($client, 'trade_name'),
            'document' => self::string($client, 'document') ?? '',
        ];
    }

    /**
     * @param  array<array-key, mixed>  $claims
     * @return array<string, list<string>>
     */
    private static function modules(array $claims): array
    {
        $modules = [];

        foreach (self::list($claims['products'] ?? null) as $product) {
            $productKey = self::string($product, 'key');

            if ($productKey !== null) {
                $moduleKeys = array_map(fn (array $module): ?string => self::string($module, 'key'), self::list($product['modules'] ?? null));
                $modules[$productKey] = array_values(array_filter($moduleKeys, 'is_string'));
            }
        }

        return $modules;
    }

    /**
     * @param  array<array-key, mixed>  $claims
     * @return array<string, mixed>
     */
    private static function features(array $claims): array
    {
        $features = self::section($claims, 'features') ?? [];

        return array_filter($features, 'is_string', ARRAY_FILTER_USE_KEY);
    }

    /**
     * @return list<array<array-key, mixed>>
     */
    private static function list(mixed $items): array
    {
        return is_array($items) ? array_values(array_filter($items, 'is_array')) : [];
    }

    /**
     * @param  array<array-key, mixed>  $source
     * @return array<array-key, mixed>|null
     */
    private static function section(array $source, string $name): ?array
    {
        return is_array($source[$name] ?? null) ? $source[$name] : null;
    }

    /**
     * @param  array<array-key, mixed>  $source
     */
    private static function string(array $source, string $name): ?string
    {
        return is_string($source[$name] ?? null) && $source[$name] !== '' ? $source[$name] : null;
    }

    /**
     * @param  array<array-key, mixed>  $key
     */
    private static function limit(array $key, string $name): ?int
    {
        return is_int($key[$name] ?? null) ? $key[$name] : null;
    }

    /**
     * @param  array<array-key, mixed>  $claims
     */
    private static function timestamp(array $claims, string $name): int
    {
        return is_int($claims[$name] ?? null) ? $claims[$name] : throw KeyException::invalidToken("sem {$name}");
    }
}
