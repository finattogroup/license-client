<?php

declare(strict_types=1);

namespace Finatto\LicenseClient\Facades;

use Closure;
use Finatto\LicenseClient\Data\KeyPayload;
use Finatto\LicenseClient\FinattoKey as FinattoKeyManager;
use Finatto\LicenseClient\KeyException;
use Finatto\LicenseClient\OwnedKey;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Facade;

/**
 * @method static void configure(string $token, class-string<Model> $ownerModel, string $url = FinattoKeyManager::DEFAULT_URL)
 * @method static void reportUsing(Closure $reporter)
 * @method static OwnedKey for(Model $owner)
 * @method static OwnedKey forOwnerId(int|string $ownerId)
 * @method static array<string, KeyPayload|KeyException> validateAll()
 *
 * @see FinattoKeyManager
 */
final class FinattoKey extends Facade
{
    protected static function getFacadeAccessor(): string
    {
        return FinattoKeyManager::class;
    }
}
