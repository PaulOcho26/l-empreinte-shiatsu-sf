<?php

namespace App\Service\GiftCard\Stripe;

final class StripeWebhookIngress
{
    public const CHECKOUT_EVENTS = [
        'checkout.session.completed',
        'checkout.session.async_payment_succeeded',
        'checkout.session.async_payment_failed',
        'checkout.session.expired',
    ];

    public const REFUND_EVENTS = ['refund.created', 'refund.updated', 'refund.failed'];

    public function __construct(
        private readonly CheckoutClient $client,
        private readonly StripeConfiguration $configuration,
        private readonly StripeWebhookInbox $inbox,
    ) {
    }

    public function receive(#[\SensitiveParameter] string $body, #[\SensitiveParameter] string $signature): bool
    {
        return $this->recordAuthenticated($this->client->verifyEvent($body, $signature));
    }

    /** Accepts an event authenticated by the Stripe signature or read via this account's API. */
    public function recordAuthenticated(#[\SensitiveParameter] array $event): bool
    {
        $mode = $this->configuration->mode;
        if (($event['livemode'] ?? null) !== $mode->isLive()) {
            throw new \InvalidArgumentException('Événement Stripe incompatible avec le mode configuré.');
        }

        $id = $event['id'] ?? null;
        $type = $event['type'] ?? null;
        if (!is_string($id) || !preg_match('/\Aevt_[A-Za-z0-9]{1,251}\z/', $id)
            || !is_string($type) || !preg_match('/\A[a-z][a-z0-9_.]{0,254}\z/', $type)) {
            throw new \InvalidArgumentException('Identifiant ou type d’événement Stripe invalide.');
        }

        $object = $event['data']['object'] ?? null;
        $projection = null;
        if (in_array($type, self::CHECKOUT_EVENTS, true)) {
            $key = $object['metadata']['gift_card_purchase'] ?? null;
            if ($key !== null) {
                $projection = [
                    'id' => $object['id'] ?? null,
                    'livemode' => $object['livemode'] ?? null,
                    'mode' => $object['mode'] ?? null,
                    'currency' => $object['currency'] ?? null,
                    'amount_total' => $object['amount_total'] ?? null,
                    'client_reference_id' => $object['client_reference_id'] ?? null,
                ];
                if (!is_string($key) || !preg_match('/\A[a-f0-9]{32}\z/', $key)
                    || !$mode->matchesSessionId($projection['id']) || strlen($projection['id']) > 255
                    || $projection['livemode'] !== $mode->isLive()
                    || $projection['mode'] !== 'payment' || $projection['currency'] !== 'eur'
                    || !is_int($projection['amount_total']) || $projection['amount_total'] < 1
                    || !is_string($projection['client_reference_id']) || !preg_match('/\A[0-9]{1,20}\z/', $projection['client_reference_id'])) {
                    throw new \InvalidArgumentException('Session Stripe incompatible avec le parcours cartes cadeaux.');
                }
                $projection['metadata'] = ['gift_card_purchase' => $key];
            }
        } elseif (in_array($type, self::REFUND_EVENTS, true) && isset($object['payment_intent'])) {
            $intent = $object['payment_intent'];
            $refund = $object['id'] ?? null;
            if (!is_string($intent) || !preg_match('/\Api_[A-Za-z0-9]{1,252}\z/', $intent)
                || !is_string($refund) || !preg_match('/\Are_[A-Za-z0-9]{1,252}\z/', $refund)) {
                throw new \InvalidArgumentException('Références de remboursement Stripe invalides.');
            }
            $projection = ['id' => $refund, 'payment_intent' => $intent];
        }

        return $this->inbox->store($mode, $id, $type, $projection);
    }
}
