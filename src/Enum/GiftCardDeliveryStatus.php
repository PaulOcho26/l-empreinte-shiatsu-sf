<?php

namespace App\Enum;

enum GiftCardDeliveryStatus: string
{
    case PENDING = 'PENDING';
    case FAILED = 'FAILED';
    case COMPLETED = 'COMPLETED';
}
