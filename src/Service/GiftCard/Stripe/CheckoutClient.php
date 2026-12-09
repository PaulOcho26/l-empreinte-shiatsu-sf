<?php

namespace App\Service\GiftCard\Stripe;

interface CheckoutClient
{
    public function create(array $parameters, string $idempotencyKey): array;

    public function retrieve(string $sessionId): array;

    public function findSessionForPaymentIntent(string $paymentIntent): ?string;

    public function expire(string $sessionId): array;

    /** @throws \InvalidArgumentException if the webhook cannot be authenticated */
    public function verifyEvent(string $payload, string $signature): array;
}
