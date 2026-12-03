<?php

declare(strict_types=1);

namespace Finatto\LicenseClient\Facades;

use Closure;
use Finatto\LicenseClient\AccessMode;
use Finatto\LicenseClient\Models\AccessRecord;
use Finatto\LicenseClient\Models\AccessRelease;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Facade;

/**
 * @method static void configure(?string $url, string $owner, string $name = 'name', ?Closure $report = null, ?Closure $passes = null)
 * @method static bool allows(Model|int|string|null $owner, ?string $module = null)
 * @method static AccessRecord connect(Model $owner, string $key)
 * @method static AccessRecord|null for(Model|int|string $owner)
 * @method static void setMode(Model|int|string $owner, AccessMode $mode)
 * @method static Collection<int, AccessRecord> held()
 * @method static void applyHeld(Model|int|string $owner, array<array-key, mixed> $seen)
 * @method static void release(string $by, string $reason)
 * @method static void endRelease(string $by)
 * @method static AccessRelease|null currentRelease()
 * @method static void sync()
 *
 * @see \Finatto\LicenseClient\FinattoAccess
 */
final class FinattoAccess extends Facade
{
    protected static function getFacadeAccessor(): string
    {
        return \Finatto\LicenseClient\FinattoAccess::class;
    }
}
