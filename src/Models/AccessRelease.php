<?php

declare(strict_types=1);

namespace Finatto\LicenseClient\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * Uma emergência: enquanto existir uma linha sem `ended_at`, todo mundo passa.
 *
 * @property int $id
 * @property string $started_by
 * @property string $reason
 * @property Carbon $started_at
 * @property string|null $ended_by
 * @property Carbon|null $ended_at
 */
final class AccessRelease extends Model
{
    protected $table = 'finatto_access_releases';

    public $timestamps = false;

    protected $casts = ['started_at' => 'datetime', 'ended_at' => 'datetime'];
}
