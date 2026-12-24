<?php

namespace App\Enum;

enum GiftCardConsumptionResult
{
    case DEBITED;
    case SETTLED;
    case ALREADY_RECORDED;
    case STALE_FORM;
    case INSUFFICIENT_BALANCE;
    case UNAVAILABLE;
}
