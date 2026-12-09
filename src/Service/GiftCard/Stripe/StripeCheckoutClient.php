<?php

namespace App\Service\GiftCard\Stripe;

use Stripe\Exception\SignatureVerificationException;
use Stripe\StripeClient;
use Stripe\Webhook;

final class StripeCheckoutClient implements CheckoutClient, RefundClient
{
    public function __construct(private readonly StripeConfiguration $configuration)
    {
    }

    public function create(array $parameters, string $idempotencyKey): array
    {
        return $this->client()->checkout->sessions->create($parameters, [
            'idempotency_key' => $idempotencyKey,
        ])->toArray();
    }

    public function retrieve(string $sessionId): array
    {
        $this->requireSessionMode($sessionId);

        return $this->client()->checkout->sessions->retrieve($sessionId, [
            'expand' => ['payment_intent'],
        ])->toArray();
    }

    public function findSessionForPaymentIntent(string $paymentIntent): ?string
    {
        $sessions = $this->client()->checkout->sessions->all(['payment_intent' => $paymentIntent, 'limit' => 2]);
        if (count($sessions->data) > 1 || $sessions->has_more) {
            throw new \LogicException('Plusieurs sessions Stripe correspondent au même paiement.');
        }

        return $sessions->data[0]->id ?? null;
    }

    public function expire(string $sessionId): array
    {
        $this->requireSessionMode($sessionId);

        return $this->client()->checkout->sessions->expire($sessionId)->toArray();
    }

    public function verifyEvent(string $payload, string $signature): array
    {
        if (!class_exists(Webhook::class)) {
            throw new \LogicException('Le SDK Stripe est indisponible.');
        }

        try {
            return Webhook::constructEvent($payload, $signature, $this->configuration->webhookSecret())->toArray();
        } catch (SignatureVerificationException|\UnexpectedValueException $exception) {
            throw new \InvalidArgumentException('Webhook Stripe invalide.', previous: $exception);
        }
    }

    public function createRefund(string $paymentIntent, int $amountCents, string $attempt): array
    {
        return $this->client()->refunds->create([
            'payment_intent' => $paymentIntent,
            'amount' => $amountCents,
            'metadata' => ['gift_card_refund' => $attempt],
        ], ['idempotency_key' => 'gift-card-refund-'.$this->configuration->mode->value.'-'.$attempt])->toArray();
    }

    public function retrieveRefund(string $id): array
    {
        return $this->client()->refunds->retrieve($id)->toArray();
    }

    public function retrievePaymentIntent(string $id): array
    {
        return $this->client()->paymentIntents->retrieve($id)->toArray();
    }

    public function listRefunds(string $paymentIntent): iterable
    {
        foreach ($this->client()->refunds->all(['payment_intent' => $paymentIntent, 'limit' => 100])->autoPagingIterator() as $refund) {
            yield $refund->toArray();
        }
    }

    private function client(): StripeClient
    {
        if (!class_exists(StripeClient::class)) {
            throw new \LogicException('Le SDK Stripe est indisponible.');
        }

        return new StripeClient($this->configuration->apiKey());
    }

    private function requireSessionMode(string $sessionId): void
    {
        if (!$this->configuration->mode->matchesSessionId($sessionId)) {
            throw new \InvalidArgumentException('La session Checkout appartient à un autre mode ou sa référence est invalide.');
        }
    }
}
