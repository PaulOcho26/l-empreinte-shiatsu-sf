<?php

namespace App\Message;

final readonly class DeliverGiftCard
{
    public function __construct(public string $purchaseKey)
    {
    }
}
