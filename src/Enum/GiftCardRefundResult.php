<?php

namespace App\Enum;

enum GiftCardRefundResult
{
    case CONFIRMED;
    case PENDING;
    case FAILED;
    case USED;
    case UNAVAILABLE;
    case ALREADY_REFUNDED;
}
