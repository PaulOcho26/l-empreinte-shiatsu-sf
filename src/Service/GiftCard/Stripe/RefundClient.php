<?php

namespace App\Service\GiftCard\Stripe;

interface RefundClient
{
    public function createRefund(string $paymentIntent, int $amountCents, string $attempt): array;

    public function retrieveRefund(string $id): array;

    public function findRefund(string $paymentIntent, string $attempt): ?array;
}
