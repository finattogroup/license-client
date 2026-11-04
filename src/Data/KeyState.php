<?php

declare(strict_types=1);

namespace Finatto\LicenseClient\Data;

enum KeyState: string
{
    case AwaitingActivation = 'awaiting_activation';
    case Active = 'active';
    case Expiring = 'expiring';
    case BlockedExpired = 'blocked_expired';
    case BlockedManual = 'blocked_manual';

    public function isUsable(): bool
    {
        return $this === self::Active || $this === self::Expiring;
    }

    public function isBlocked(): bool
    {
        return $this === self::BlockedExpired || $this === self::BlockedManual;
    }
}
