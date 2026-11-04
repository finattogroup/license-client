<?php

declare(strict_types=1);

namespace Finatto\LicenseClient\Data;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;

/**
 * @property int $id
 * @property string $owner_id
 * @property string $serial
 * @property string|null $document
 * @property string $instance_id
 * @property string|null $token
 * @property array<array-key, mixed>|null $jwks
 * @property CarbonImmutable|null $validated_at
 * @property CarbonImmutable|null $checked_at
 */
final class ActivatedKey extends Model
{
    protected $table = 'finatto_keys';

    protected $fillable = ['owner_id', 'serial', 'document', 'instance_id', 'token', 'jwks', 'validated_at', 'checked_at'];

    public static function ownedBy(string $ownerId): ?self
    {
        return self::query()->where('owner_id', $ownerId)->first();
    }

    public function wasCheckedWithin(int $minutes): bool
    {
        return $this->checked_at !== null && $this->checked_at->addMinutes($minutes)->isFuture();
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'jwks' => 'array',
            'validated_at' => 'immutable_datetime',
            'checked_at' => 'immutable_datetime',
        ];
    }
}
