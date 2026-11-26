<?php

namespace App\Service\GiftCard\Stripe;

use Stripe\Exception\SignatureVerificationException;
use Stripe\StripeClient;
use Stripe\Webhook;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

final class StripeTestCheckoutClient implements CheckoutClient, RefundClient
{
    public function __construct(
        #[\SensitiveParameter]
        #[Autowire('%env(STRIPE_TEST_SECRET_KEY)%')]
        private readonly string $apiKey,
        #[\SensitiveParameter]
        #[Autowire('%env(STRIPE_TEST_WEBHOOK_SECRET)%')]
        private readonly string $webhookSecret,
    ) {
    }

    public function create(array $parameters, string $idempotencyKey): array
    {
        return $this->client()->checkout->sessions->create($parameters, [
            'idempotency_key' => $idempotencyKey,
        ])->toArray();
    }

    public function retrieve(string $sessionId): array
    {
        return $this->client()->checkout->sessions->retrieve($sessionId, [
            'expand' => ['payment_intent'],
        ])->toArray();
    }

    public function expire(string $sessionId): array
    {
        return $this->client()->checkout->sessions->expire($sessionId)->toArray();
    }

    public function verifyEvent(string $payload, string $signature): array
    {
        if (!preg_match('/\Awhsec_[A-Za-z0-9]+\z/', $this->webhookSecret)) {
            throw new \LogicException('Le secret du webhook Stripe de test est absent ou invalide.');
        }

        if (!class_exists(Webhook::class)) {
            throw new \LogicException('Le SDK Stripe est indisponible.');
        }

        try {
            return Webhook::constructEvent($payload, $signature, $this->webhookSecret)->toArray();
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
        ], ['idempotency_key' => 'gift-card-refund-test-'.$attempt])->toArray();
    }

    public function retrieveRefund(string $id): array
    {
        return $this->client()->refunds->retrieve($id)->toArray();
    }

    public function findRefund(string $paymentIntent, string $attempt): ?array
    {
        foreach ($this->client()->refunds->all(['payment_intent' => $paymentIntent])->autoPagingIterator() as $refund) {
            if (($refund->metadata->gift_card_refund ?? null) === $attempt) {
                return $refund->toArray();
            }
        }

        return null;
    }

    private function client(): StripeClient
    {
        if (!preg_match('/\A(?:sk|rk)_test_[A-Za-z0-9]+\z/', $this->apiKey)) {
            throw new \LogicException('Une clé Stripe de test est requise.');
        }

        if (!class_exists(StripeClient::class)) {
            throw new \LogicException('Le SDK Stripe est indisponible.');
        }

        return new StripeClient($this->apiKey);
    }
}
