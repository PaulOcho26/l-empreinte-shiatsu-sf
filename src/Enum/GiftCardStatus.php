<?php

namespace App\Enum;

enum GiftCardStatus: string
{
    case AVAILABLE = 'AVAILABLE';
    case USED = 'USED';
    case REFUNDING = 'REFUNDING';
    case REFUNDED = 'REFUNDED';
    case EXPIRED = 'EXPIRED';

    public function label(): string
    {
        return match ($this) {
            self::AVAILABLE => 'À utiliser',
            self::USED => 'Utilisée',
            self::REFUNDING => 'Remboursement en cours',
            self::REFUNDED => 'Remboursée',
            self::EXPIRED => 'Expirée',
        };
    }
}
