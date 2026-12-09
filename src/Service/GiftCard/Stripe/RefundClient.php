<?php

namespace App\Service\GiftCard\Stripe;

interface RefundClient
{
    public function createRefund(string $paymentIntent, int $amountCents, string $attempt): array;

    public function retrieveRefund(string $id): array;

    public function retrievePaymentIntent(string $id): array;

    /** @return iterable<array> All refunds, including subsequent pages. */
    public function listRefunds(string $paymentIntent): iterable;
}
