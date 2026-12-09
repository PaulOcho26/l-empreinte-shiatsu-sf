<?php

namespace App\Message;

use App\Enum\StripeMode;

final readonly class ProcessStripeWebhook
{
    public function __construct(
        public StripeMode $mode,
        public string $eventId,
        public int $generation,
    ) {
    }
}
