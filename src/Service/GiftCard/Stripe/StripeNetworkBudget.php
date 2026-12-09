<?php

namespace App\Service\GiftCard\Stripe;

use Stripe\Exception\ApiConnectionException;

final class StripeNetworkBudget
{
    private ?int $deadline = null;

    public function run(callable $operation): void
    {
        $previous = $this->deadline;
        $this->deadline = hrtime(true) + 35_000_000_000;
        try {
            $operation();
        } finally {
            $this->deadline = $previous;
        }
    }

    public function timeout(): int
    {
        if ($this->deadline === null) {
            return 8;
        }

        $remaining = intdiv($this->deadline - hrtime(true), 1_000_000_000);
        if ($remaining < 1) {
            throw new ApiConnectionException('Délai de traitement Stripe épuisé.');
        }

        return min(8, $remaining);
    }
}
