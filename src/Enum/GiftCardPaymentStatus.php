<?php

namespace App\Enum;

enum GiftCardPaymentStatus: string
{
    case PENDING = 'PENDING';
    case CONFIRMED = 'CONFIRMED';
    case FAILED = 'FAILED';
    case EXPIRED = 'EXPIRED';
    case CANCELLED = 'CANCELLED';
    case REFUND_HOLD = 'REFUND_HOLD';
    case REFUNDED = 'REFUNDED';

    public function label(): string
    {
        return match ($this) {
            self::PENDING => 'En attente',
            self::CONFIRMED => 'Confirmé',
            self::FAILED => 'Échoué',
            self::EXPIRED => 'Expiré',
            self::CANCELLED => 'Annulé',
            self::REFUND_HOLD => 'Émission bloquée — remboursement',
            self::REFUNDED => 'Remboursé',
        };
    }
}
