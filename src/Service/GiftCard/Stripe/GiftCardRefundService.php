<?php

namespace App\Service\GiftCard\Stripe;

use App\Entity\GiftCard;
use App\Entity\GiftCardOperation;
use App\Entity\Payment;
use App\Enum\GiftCardPaymentStatus as PaymentStatus;
use App\Enum\GiftCardRefundResult as Result;
use App\Enum\GiftCardStatus as CardStatus;
use App\Repository\PaymentRepository;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Stripe\Exception\ApiErrorException;

final class GiftCardRefundService
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly PaymentRepository $payments,
        private readonly RefundClient $client,
        private readonly StripeConfiguration $configuration,
    ) {
    }

    public function request(GiftCard $card, string $actor): Result
    {
        $key = $this->payments->findOneBy(['giftCard' => $card, 'stripeMode' => $this->configuration->mode])?->getGiftCardRequestKey();
        if ($key === null) {
            return Result::UNAVAILABLE;
        }

        // Commit the reservation before talking to Stripe. A lost response leaves the card blocked.
        $result = $this->payments->withLockedGiftCardPurchase($key, $this->configuration->mode, function (Payment $payment) use ($actor): Result {
            $card = $this->lockCard($payment);
            if ($card === null || $payment->getStripePaymentIntentId() === null) {
                return Result::UNAVAILABLE;
            }
            if ($payment->getGiftCardPaymentStatus() === PaymentStatus::REFUNDED) {
                return Result::ALREADY_REFUNDED;
            }
            if ($payment->getGiftCardPaymentStatus() !== PaymentStatus::CONFIRMED || $payment->getPartialRefundObservedAt() !== null) {
                return Result::UNAVAILABLE;
            }
            if ($card->getStatus() === CardStatus::USED) {
                $this->log($card, 'Remboursement refusé : carte utilisée', $actor);

                return Result::USED;
            }
            if (!in_array($card->getStatus(), [CardStatus::AVAILABLE, CardStatus::EXPIRED, CardStatus::REFUNDING], true)) {
                return Result::UNAVAILABLE;
            }
            if ($card->getStatus() !== CardStatus::REFUNDING) {
                $payment->startRefund($card->getStatus());
                $card->setStatus(CardStatus::REFUNDING);
                $this->log($card, 'Remboursement demandé', $actor, $payment->getRefundAttemptKey());
            }

            return Result::PENDING;
        });
        if ($result !== Result::PENDING) {
            return $result ?? Result::UNAVAILABLE;
        }

        return $this->payments->withLockedGiftCardPurchase($key, $this->configuration->mode, function (Payment $payment) use ($actor): Result {
            $card = $this->lockCard($payment);
            if ($payment->getGiftCardPaymentStatus() === PaymentStatus::REFUNDED) {
                return Result::ALREADY_REFUNDED;
            }
            if ($card?->getStatus() !== CardStatus::REFUNDING || $payment->getPartialRefundObservedAt() !== null) {
                return Result::UNAVAILABLE;
            }

            try {
                $reference = $payment->getStripeRefundId();
                $attempt = $payment->getRefundAttemptKey();
                if ($reference !== null) {
                    $refund = $this->client->retrieveRefund($reference);
                } elseif ($payment->getRefundStartedAt() > new \DateTimeImmutable('-22 hours')) {
                    $refund = $this->client->createRefund($payment->getStripePaymentIntentId(), $payment->getExpectedAmountCents(), $attempt);
                } else {
                    // Never issue a new request after Stripe's idempotency retention window.
                    $refund = $this->client->findRefund($payment->getStripePaymentIntentId(), $attempt);
                }
                if ($refund === null || !$this->matchesPayment($payment, $refund)
                    || ($reference !== null && $reference !== $refund['id'])
                    || ($reference === null && ($refund['metadata']['gift_card_refund'] ?? null) !== $attempt)) {
                    $this->log($card, 'Remboursement à vérifier', $actor, $reference ?? $attempt);

                    return Result::PENDING;
                }
            } catch (ApiErrorException|\LogicException) {
                $this->log($card, 'Réponse Stripe indisponible : carte bloquée', $actor, $payment->getStripeRefundId() ?? $payment->getRefundAttemptKey());

                return Result::PENDING;
            }

            return $this->apply($payment, $card, $refund, $actor);
        }) ?? Result::UNAVAILABLE;
    }

    /** Invoked only after the shared Stripe webhook has verified the signature. */
    public function observe(array $event): void
    {
        if (($event['livemode'] ?? null) !== $this->configuration->mode->isLive()) {
            throw new \InvalidArgumentException('Événement de remboursement Stripe incompatible avec le mode configuré.');
        }

        $object = $event['data']['object'] ?? [];
        $intent = $object['payment_intent'] ?? null;
        $reference = $object['id'] ?? null;
        if (!is_string($intent) || !is_string($reference) || !preg_match('/\Are_[A-Za-z0-9]+\z/', $reference)) {
            return;
        }
        $key = $this->payments->findOneBy(['stripePaymentIntentId' => $intent, 'stripeMode' => $this->configuration->mode])?->getGiftCardRequestKey();
        if ($key === null) {
            return;
        }

        $this->payments->withLockedGiftCardPurchase($key, $this->configuration->mode, function (Payment $payment) use ($reference): void {
            if ($payment->getGiftCardPaymentStatus() !== PaymentStatus::CONFIRMED) {
                return;
            }
            $card = $this->lockCard($payment);
            if ($card === null) {
                return;
            }
            $refund = $this->client->retrieveRefund($reference);
            if (($refund['id'] ?? null) !== $reference || !$this->matchesReference($payment, $refund)) {
                return;
            }
            $amount = $refund['amount'] ?? null;
            if (is_int($amount) && $amount > 0 && $amount < $payment->getExpectedAmountCents()
                && ($refund['status'] ?? null) === 'succeeded' && $payment->getPartialRefundObservedAt() === null) {
                // A partial refund performed outside this application requires manual review.
                $payment->recordPartialRefund();
                if ($card->getStatus() !== CardStatus::USED) {
                    $card->setStatus(CardStatus::REFUNDING);
                }
                $this->log($card, 'Remboursement partiel externe : vérification requise', null, $reference);

                return;
            }
            if ($amount !== $payment->getExpectedAmountCents()) {
                return;
            }

            $knownReference = $payment->getStripeRefundId();
            $sameAttempt = $knownReference === $reference
                || ($payment->getRefundAttemptKey() !== null
                    && ($refund['metadata']['gift_card_refund'] ?? null) === $payment->getRefundAttemptKey());
            if (($refund['status'] ?? null) !== 'succeeded' && !$sameAttempt) {
                if ($card->getStatus() === CardStatus::REFUNDING
                    || !in_array($refund['status'] ?? null, ['pending', 'requires_action'], true)
                    || $card->getStatus() === CardStatus::USED) {
                    return;
                }
                $payment->startRefund($card->getStatus());
                $card->setStatus(CardStatus::REFUNDING);
                $this->log($card, 'Remboursement Stripe externe en cours', null, $reference);
            }
            $this->apply($payment, $card, $refund, null);
        });
    }

    private function matchesPayment(Payment $payment, array $refund): bool
    {
        return $this->matchesReference($payment, $refund)
            && ($refund['amount'] ?? null) === $payment->getExpectedAmountCents();
    }

    private function matchesReference(Payment $payment, array $refund): bool
    {
        return is_string($refund['id'] ?? null)
            && preg_match('/\Are_[A-Za-z0-9]+\z/', $refund['id']) === 1
            && ($refund['payment_intent'] ?? null) === $payment->getStripePaymentIntentId()
            && ($refund['currency'] ?? null) === 'eur'
            && $payment->getStripeMode() === $this->configuration->mode
            && (!array_key_exists('livemode', $refund) || $refund['livemode'] === $this->configuration->mode->isLive());
    }

    private function apply(Payment $payment, GiftCard $card, array $refund, ?string $actor): Result
    {
        $reference = $refund['id'];
        $status = $refund['status'] ?? null;
        if ($status === 'succeeded') {
            if ($payment->getRefundAttemptKey() === null) {
                $payment->startRefund($card->getStatus());
            }
            $payment->setStripeRefundId($reference);
            $payment->setStatus(PaymentStatus::REFUNDED->value);
            if ($card->getStatus() === CardStatus::USED) {
                $this->log($card, 'Conflit : remboursement Stripe après utilisation', $actor, $reference);
            } else {
                $card->setStatus(CardStatus::REFUNDED);
                $this->log($card, 'Remboursement confirmé', $actor, $reference);
            }

            return Result::CONFIRMED;
        }

        if ($card->getStatus() !== CardStatus::REFUNDING) {
            return Result::UNAVAILABLE;
        }
        $firstObservation = $payment->getStripeRefundId() !== $reference;
        $payment->setStripeRefundId($reference);
        if (in_array($status, ['failed', 'canceled'], true)) {
            if ($payment->getPartialRefundObservedAt() === null) {
                $card->setStatus($payment->getPreviousCardStatus());
            }
            $this->log($card, 'Remboursement échoué ou annulé par Stripe', $actor, $reference);

            return Result::FAILED;
        }
        if ($firstObservation) {
            $this->log($card, 'Remboursement en cours chez Stripe', $actor, $reference);
        }

        return Result::PENDING;
    }

    private function lockCard(Payment $payment): ?GiftCard
    {
        $card = $payment->getGiftCard();
        if ($card !== null) {
            $this->entityManager->refresh($card, LockMode::PESSIMISTIC_WRITE);
        }

        return $card;
    }

    private function log(GiftCard $card, string $action, ?string $actor, ?string $reference = null): void
    {
        $this->entityManager->persist(new GiftCardOperation($card, $action, $actor, $reference));
    }
}
