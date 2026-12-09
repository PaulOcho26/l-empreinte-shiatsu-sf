<?php

namespace App\Service\GiftCard\Stripe;

use App\Entity\Payment;
use App\Enum\GiftCardPaymentStatus as Status;
use App\Repository\PaymentRepository;
use App\Service\GiftCard\GiftCardService;
use App\Service\GiftCard\GiftCardDeliveryService;

final class GiftCardCheckout
{
    private const EVENTS = [
        'checkout.session.completed',
        'checkout.session.async_payment_succeeded',
        'checkout.session.async_payment_failed',
        'checkout.session.expired',
    ];

    public function __construct(
        private readonly PaymentRepository $payments,
        private readonly CheckoutClient $client,
        private readonly GiftCardService $giftCards,
        private readonly GiftCardDeliveryService $delivery,
        private readonly StripeConfiguration $configuration,
        private readonly ?GiftCardRefundService $refunds = null,
    ) {
    }

    public function start(string $key): ?string
    {
        $canStart = $this->payments->withLockedGiftCardPurchase($key, $this->configuration->mode, function (Payment $payment): bool {
            if ($payment->getGiftCardPaymentStatus() !== Status::PENDING || $payment->getStripeCheckoutSessionId() !== null) {
                return true;
            }

            $newAttempt = $payment->getCheckoutStartedAt() === null;
            if ($newAttempt && !$this->configuration->acceptsNewPurchases()) {
                return false;
            }
            if ($this->configuration->mode->isLive()) {
                $this->configuration->apiKey();
                $this->configuration->webhookSecret();
            }
            $this->configuration->returnBaseUrl();
            $payment->markCheckoutStarted(new \DateTimeImmutable());

            return true;
        });
        if ($canStart === false) {
            throw new \DomainException('Les nouveaux achats de cartes cadeaux sont temporairement indisponibles.');
        }
        if ($canStart === null) {
            return null;
        }

        return $this->payments->withLockedGiftCardPurchase($key, $this->configuration->mode, function (Payment $payment) use ($key): ?string {
            if ($payment->getGiftCardPaymentStatus() !== Status::PENDING) {
                return null;
            }

            if ($payment->getStripeCheckoutSessionId() !== null) {
                $session = $this->client->retrieve($payment->getStripeCheckoutSessionId());
                $this->checkSession($session, $payment);

                return $this->checkoutUrl($session);
            }

            // Keep retries within Stripe's guaranteed idempotency retention window.
            if ($payment->getCheckoutStartedAt() <= new \DateTimeImmutable('-22 hours')) {
                throw new \DomainException('La création du paiement ne peut plus être reprise.');
            }

            $returnUrl = $this->configuration->returnBaseUrl() . '/cartes-cadeaux/' . $key . '/retour';
            $parameters = [
                'mode' => 'payment',
                'allowed_payment_method_types' => ['card'],
                'client_reference_id' => (string) $payment->getId(),
                'metadata' => ['gift_card_purchase' => $key],
                'payment_intent_data' => ['metadata' => ['gift_card_purchase' => $key]],
                'customer_email' => $payment->getGiftCardDetails()['purchaserEmail'],
                'line_items' => [
                    [
                        'quantity' => 1,
                        'price_data' => [
                            'currency' => 'eur',
                            'unit_amount' => $payment->getExpectedAmountCents(),
                            'product_data' => ['name' => 'Carte cadeau L’Empreinte'],
                        ],
                    ]
                ],
                'success_url' => $returnUrl,
                'cancel_url' => $returnUrl . '?annulation=1',
            ];
            if ($this->configuration->mode->isLive()) {
                $parameters['adaptive_pricing'] = ['enabled' => false];
            }
            $session = $this->client->create($parameters, 'gift-card-checkout-' . $this->configuration->mode->value . '-' . $key);
            $this->checkSession($session, $payment);
            $payment->setStripeCheckoutSessionId($session['id']);

            return $this->checkoutUrl($session);
        });
    }

    public function cancel(string $key): void
    {
        $this->payments->withLockedGiftCardPurchase($key, $this->configuration->mode, function (Payment $payment): void {
            $sessionId = $payment->getStripeCheckoutSessionId();
            if ($payment->getGiftCardPaymentStatus() !== Status::PENDING || $sessionId === null) {
                return;
            }

            $session = $this->client->retrieve($sessionId);
            $this->checkSession($session, $payment);
            if (($session['status'] ?? null) !== 'open') {
                return;
            }

            $session = $this->client->expire($sessionId);
            $this->checkSession($session, $payment);
            if (($session['status'] ?? null) === 'expired' && ($session['payment_status'] ?? null) === 'unpaid') {
                $payment->setStatus(Status::CANCELLED->value);
            }
        });
    }

    public function receive(string $payload, string $signature): void
    {
        $event = $this->client->verifyEvent($payload, $signature);
        if (($event['livemode'] ?? null) !== $this->configuration->mode->isLive()) {
            throw new \InvalidArgumentException('Événement Stripe incompatible avec le mode configuré.');
        }

        $type = $event['type'] ?? null;
        if (in_array($type, ['refund.created', 'refund.updated', 'refund.failed'], true)) {
            $this->refunds?->observe($event);

            return;
        }
        if (!in_array($type, self::EVENTS, true)) {
            return;
        }

        $object = $event['data']['object'] ?? [];
        $key = $object['metadata']['gift_card_purchase'] ?? null;
        if ($key === null) {
            return;
        }
        $sessionId = $object['id'] ?? null;
        if (
            !is_string($key) || !preg_match('/\A[a-f0-9]{32}\z/', $key)
            || !$this->configuration->mode->matchesSessionId($sessionId) || ($object['livemode'] ?? null) !== $this->configuration->mode->isLive()
        ) {
            throw new \InvalidArgumentException('Références Checkout invalides pour ce mode.');
        }

        $this->payments->withLockedGiftCardPurchase($key, $this->configuration->mode, function (Payment $payment) use ($type, $object, $sessionId): void {
            $this->checkSession($object, $payment);
            if ($payment->getCheckoutStartedAt() === null) {
                throw new \InvalidArgumentException('Aucune tentative Checkout enregistrée pour cet achat.');
            }

            $status = $payment->getGiftCardPaymentStatus();
            if ($status === Status::CONFIRMED) {
                $this->delivery->schedule($payment);

                return;
            }
            if ($status === Status::REFUNDED) {
                return;
            }

            $session = $this->client->retrieve($sessionId);
            $this->checkSession($session, $payment);
            if ($session['id'] !== $sessionId) {
                throw new \InvalidArgumentException('Session Checkout différente de l’événement.');
            }
            $payment->setStripeCheckoutSessionId($sessionId);

            if (($session['payment_status'] ?? null) === 'paid') {
                $intent = $session['payment_intent'] ?? null;
                $intentId = is_array($intent) ? ($intent['id'] ?? null) : null;
                if (
                    !is_string($intentId) || !preg_match('/\Api_[A-Za-z0-9]+\z/', $intentId)
                    || ($session['status'] ?? null) !== 'complete'
                    || ($intent['status'] ?? null) !== 'succeeded'
                    || ($intent['livemode'] ?? null) !== $this->configuration->mode->isLive()
                    || ($intent['currency'] ?? null) !== 'eur'
                    || ($intent['amount_received'] ?? null) !== $payment->getExpectedAmountCents()
                    || ($intent['metadata']['gift_card_purchase'] ?? null) !== $payment->getGiftCardRequestKey()
                    || ($payment->getStripePaymentIntentId() !== null && $payment->getStripePaymentIntentId() !== $intentId)
                ) {
                    throw new \InvalidArgumentException('PaymentIntent différent du paiement attendu.');
                }

                $payment->setStripePaymentIntentId($intentId);
                $payment->setStatus(Status::CONFIRMED->value);
                $this->giftCards->issueForConfirmedPayment($payment);
                $this->delivery->schedule($payment);

                return;
            }

            if ($status !== Status::PENDING || ($session['payment_status'] ?? null) !== 'unpaid') {
                return;
            }

            if ($type === 'checkout.session.expired' && ($session['status'] ?? null) === 'expired') {
                $payment->setStatus(Status::EXPIRED->value);
            } elseif ($type === 'checkout.session.async_payment_failed' && ($session['status'] ?? null) === 'complete') {
                $payment->setStatus(Status::FAILED->value);
            }
        });
    }

    private function checkSession(array $session, Payment $payment): void
    {
        if (
            $payment->getStripeMode() !== $this->configuration->mode
            || !$this->configuration->mode->matchesSessionId($session['id'] ?? null)
            || ($session['livemode'] ?? null) !== $this->configuration->mode->isLive()
            || ($session['mode'] ?? null) !== 'payment'
            || ($session['currency'] ?? null) !== 'eur'
            || ($session['amount_total'] ?? null) !== $payment->getExpectedAmountCents()
            || ($session['client_reference_id'] ?? null) !== (string) $payment->getId()
            || ($session['metadata']['gift_card_purchase'] ?? null) !== $payment->getGiftCardRequestKey()
            || ($payment->getStripeCheckoutSessionId() !== null && $session['id'] !== $payment->getStripeCheckoutSessionId())
        ) {
            throw new \InvalidArgumentException('Session Stripe différente de l’achat attendu.');
        }
    }

    private function checkoutUrl(array $session): ?string
    {
        if (($session['status'] ?? null) !== 'open') {
            return null;
        }

        $url = $session['url'] ?? null;
        if (!is_string($url) || !str_starts_with($url, 'https://checkout.stripe.com/')) {
            throw new \InvalidArgumentException('URL de Checkout Stripe invalide.');
        }

        return $url;
    }
}
