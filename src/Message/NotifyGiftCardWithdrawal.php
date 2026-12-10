<?php

namespace App\Message;

final readonly class NotifyGiftCardWithdrawal
{
    public function __construct(public string $withdrawalId)
    {
    }
}
