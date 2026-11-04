<?php

declare(strict_types=1);

namespace Finatto\LicenseClient;

use Closure;
use Finatto\LicenseClient\Data\ActivatedKey;
use Finatto\LicenseClient\Data\KeyPayload;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\Client\Factory;
use InvalidArgumentException;

final class FinattoKey
{
    public const DEFAULT_URL = 'https://financeiro.steersync.com.br';

    public const ISSUER = 'finatto-financeiro';

    private ?KeyApi $api = null;

    /** @var class-string<Model>|null */
    private ?string $ownerModel = null;

    private ?Closure $reporter = null;

    /** @var array<string, OwnedKey> */
    private array $ownedKeys = [];

    public function __construct(private readonly Factory $http, private readonly TokenVerifier $verifier) {}

    /**
     * @param  class-string<Model>  $ownerModel
     */
    public function configure(string $token, string $ownerModel, string $url = self::DEFAULT_URL): void
    {
        $this->api = new KeyApi($this->http, rtrim($url, '/'), $token);
        $this->ownerModel = $ownerModel;
        $this->ownedKeys = [];
    }

    /**
     * O Closure recebe o dono da chave e devolve valores escalares, como active_users.
     */
    public function reportUsing(Closure $reporter): void
    {
        $this->reporter = $reporter;
        $this->ownedKeys = [];
    }

    public function for(Model $owner): OwnedKey
    {
        $ownerModel = $this->ownerModel ?? throw KeyException::notConfigured();

        if (! $owner instanceof $ownerModel) {
            throw new InvalidArgumentException('A chave pertence a '.$ownerModel.', não a '.$owner::class.'.');
        }

        $cacheKey = (string) json_encode($owner->getKey());

        return $this->ownedKeys[$cacheKey] ??= new OwnedKey(
            $owner,
            $this->api ?? throw KeyException::notConfigured(),
            $this->verifier,
            $this->reporter,
        );
    }

    public function forOwnerId(int|string $ownerId): OwnedKey
    {
        $ownerModel = $this->ownerModel ?? throw KeyException::notConfigured();

        return $this->for($ownerModel::query()->findOrFail($ownerId));
    }

    /**
     * @return array<string, KeyPayload|KeyException>
     */
    public function validateAll(): array
    {
        $results = [];

        foreach (ActivatedKey::query()->whereNotNull('token')->orderBy('id')->get() as $key) {
            try {
                $results[$key->owner_id] = $this->forOwnerId($key->owner_id)->validate();
            } catch (KeyException $exception) {
                $results[$key->owner_id] = $exception;
            } catch (ModelNotFoundException $exception) {
                $results[$key->owner_id] = new KeyException('owner_missing', 'O dono desta chave não existe mais.', 0, $exception);
            }
        }

        return $results;
    }
}
