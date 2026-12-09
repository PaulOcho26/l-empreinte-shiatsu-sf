<?php

namespace App\Service\GiftCard\Stripe;

use Stripe\ApiRequestor;
use Stripe\Exception\SignatureVerificationException;
use Stripe\HttpClient\CurlClient;
use Stripe\StripeClient;
use Stripe\Webhook;

final class StripeCheckoutClient implements CheckoutClient, RefundClient
{
    public function __construct(
        private readonly StripeConfiguration $configuration,
        private readonly StripeNetworkBudget $budget = new StripeNetworkBudget(),
    )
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
        $parameters = ['payment_intent' => $paymentIntent, 'limit' => 100];
        do {
            $page = $this->client()->refunds->all($parameters);
            foreach ($page->data as $refund) {
                yield $refund->toArray();
            }
            if ($page->has_more) {
                $parameters['starting_after'] = $this->nextCursor($page->data, $parameters['starting_after'] ?? null);
            }
        } while ($page->has_more);
    }

    /** @return iterable<array> */
    public function listWebhookEvents(int $from, int $until): iterable
    {
        $parameters = [
            'created' => ['gte' => $from, 'lt' => $until],
            'types' => [...StripeWebhookIngress::CHECKOUT_EVENTS, ...StripeWebhookIngress::REFUND_EVENTS],
            'limit' => 100,
        ];
        do {
            $page = $this->client()->events->all($parameters);
            foreach ($page->data as $event) {
                yield $event->toArray();
            }
            if ($page->has_more) {
                $parameters['starting_after'] = $this->nextCursor($page->data, $parameters['starting_after'] ?? null);
            }
        } while ($page->has_more);
    }

    private function nextCursor(array $objects, ?string $previous): string
    {
        $cursor = $objects[array_key_last($objects)]->id ?? null;
        if (!is_string($cursor) || $cursor === $previous) {
            throw new \LogicException('Pagination Stripe incohérente.');
        }

        return $cursor;
    }

    private function client(): StripeClient
    {
        if (!class_exists(StripeClient::class)) {
            throw new \LogicException('Le SDK Stripe est indisponible.');
        }

        $key = $this->configuration->apiKey();
        $timeout = $this->budget->timeout();
        $http = ApiRequestor::httpClient();
        if ($http instanceof CurlClient) {
            $http->setConnectTimeout(min(3, $timeout));
            $http->setTimeout($timeout);
        }

        return new StripeClient(['api_key' => $key, 'max_network_retries' => 0]);
    }

    private function requireSessionMode(string $sessionId): void
    {
        if (!$this->configuration->mode->matchesSessionId($sessionId)) {
            throw new \InvalidArgumentException('La session Checkout appartient à un autre mode ou sa référence est invalide.');
        }
    }
}
