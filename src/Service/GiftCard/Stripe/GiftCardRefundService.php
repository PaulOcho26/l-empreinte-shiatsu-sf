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
    private const STATUSES = ['pending', 'requires_action', 'succeeded', 'failed', 'canceled'];

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly PaymentRepository $payments,
        private readonly RefundClient $client,
        private readonly StripeConfiguration $configuration,
    ) {
    }

    public function request(GiftCard $card, string $actor): Result
    {
        $mode = $this->configuration->mode;
        $key = $this->payments->findOneBy(['giftCard' => $card, 'stripeMode' => $mode])?->getGiftCardRequestKey();
        if ($key === null) {
            return Result::UNAVAILABLE;
        }

        // Commit the attempt before sending the POST. A missing response leaves the card blocked.
        $result = $this->payments->withLockedGiftCardPurchase($key, $mode, function (Payment $payment) use ($actor): Result {
            if ($payment->getGiftCardPaymentStatus() === PaymentStatus::REFUNDED) {
                return Result::ALREADY_REFUNDED;
            }

            $card = $payment->getGiftCard();
            if ($card === null || $payment->getStripePaymentIntentId() === null
                || $payment->getGiftCardPaymentStatus() !== PaymentStatus::CONFIRMED) {
                return Result::UNAVAILABLE;
            }

            $attemptFailed = $this->reconcile($payment);
            if ($payment->getGiftCardPaymentStatus() === PaymentStatus::REFUNDED) {
                return Result::ALREADY_REFUNDED;
            }
            if ($card->getStatus() === CardStatus::USED || $card->hasBeenDebited()) {
                $this->log($card, 'Remboursement refusé : carte utilisée', $actor);

                return Result::USED;
            }
            if ($attemptFailed) {
                return Result::FAILED;
            }
            if ($payment->getRefundAttemptKey() !== null) {
                return Result::PENDING;
            }
            if ($payment->hasRefundHold()) {
                return $payment->getPendingRefundCents() > 0 ? Result::PENDING : Result::UNAVAILABLE;
            }
            if (!in_array($card->getStatus(), [CardStatus::AVAILABLE, CardStatus::EXPIRED], true)) {
                return Result::UNAVAILABLE;
            }

            $payment->startRefund($card->getStatus());
            $card->setStatus(CardStatus::REFUNDING);
            $this->log($card, 'Remboursement demandé', $actor, $payment->getRefundAttemptKey());

            return Result::PENDING;
        });
        if ($result !== Result::PENDING) {
            return $result ?? Result::UNAVAILABLE;
        }

        return $this->payments->withLockedGiftCardPurchase($key, $mode, function (Payment $payment) use ($actor): Result {
            $card = $payment->getGiftCard();
            if ($payment->getGiftCardPaymentStatus() === PaymentStatus::REFUNDED) {
                return Result::ALREADY_REFUNDED;
            }
            if ($card === null || $card->getStatus() !== CardStatus::REFUNDING) {
                return Result::UNAVAILABLE;
            }

            try {
                if ($this->reconcile($payment)) {
                    return Result::FAILED;
                }
                if ($payment->getGiftCardPaymentStatus() === PaymentStatus::REFUNDED) {
                    return Result::CONFIRMED;
                }
                if ($card->getStatus() === CardStatus::USED || $card->hasBeenDebited()) {
                    $this->log($card, 'Remboursement refusé : carte débitée avant envoi Stripe', $actor);

                    return Result::USED;
                }

                $attempt = $payment->getRefundAttemptKey();
                if ($attempt === null || $payment->getStripeRefundId() !== null
                    || $payment->getSucceededRefundCents() > 0 || $payment->getPendingRefundCents() > 0
                    || $payment->hasUnresolvedHistoricalRefund()
                    || $payment->getRefundStartedAt() <= new \DateTimeImmutable('-22 hours')) {
                    return Result::PENDING;
                }

                $refund = $this->client->createRefund($payment->getStripePaymentIntentId(), $payment->getExpectedAmountCents(), $attempt);
                if (($refund['metadata']['gift_card_refund'] ?? null) !== $attempt
                    || ($refund['amount'] ?? null) !== $payment->getExpectedAmountCents()) {
                    throw new \LogicException('Réponse de création du remboursement incohérente.');
                }
                if ($this->reconcile($payment, immediate: $refund)) {
                    return Result::FAILED;
                }

                return $payment->getGiftCardPaymentStatus() === PaymentStatus::REFUNDED ? Result::CONFIRMED : Result::PENDING;
            } catch (ApiErrorException|\LogicException) {
                $this->log($card, 'Remboursement incertain : carte bloquée', $actor, $payment->getStripeRefundId() ?? $payment->getRefundAttemptKey());

                return Result::PENDING;
            }
        }) ?? Result::UNAVAILABLE;
    }

    public function purchaseKeyForIntent(string $intentId): ?string
    {
        $mode = $this->configuration->mode;
        $known = $this->payments->findOneBy(['stripePaymentIntentId' => $intentId, 'stripeMode' => $mode]);
        if ($known !== null) {
            return $known->getGiftCardRequestKey();
        }

        $intent = $this->client->retrievePaymentIntent($intentId);
        if (($intent['id'] ?? null) !== $intentId || ($intent['livemode'] ?? null) !== $mode->isLive()) {
            throw new \LogicException('PaymentIntent Stripe incohérent pour le remboursement.');
        }

        $key = $intent['metadata']['gift_card_purchase'] ?? null;

        return is_string($key) && preg_match('/\A[a-f0-9]{32}\z/', $key) === 1 ? $key : null;
    }

    /**
     * The caller holds the payment write lock. Take the card lock before any state changes.
     * Returns true when the current local attempt has definitively failed.
     */
    public function reconcile(Payment $payment, ?string $eventRefundId = null, ?array $immediate = null): bool
    {
        $intent = $payment->getStripePaymentIntentId();
        if ($intent === null || $payment->getStripeMode() !== $this->configuration->mode) {
            throw new \LogicException('Paiement non rapprochable dans ce mode Stripe.');
        }

        $card = $payment->getGiftCard();
        if ($card !== null) {
            $this->entityManager->refresh($card, LockMode::PESSIMISTIC_WRITE);
        }

        $previous = $payment->getStripeRefunds();
        $observed = [];
        foreach ($this->client->listRefunds($intent) as $refund) {
            $this->checkRefund($payment, $refund);
            if (isset($observed[$refund['id']]) && $observed[$refund['id']] !== $refund) {
                throw new \LogicException('Remboursement Stripe modifié pendant la pagination.');
            }
            $observed[$refund['id']] = $refund;
        }

        // A fresh object also covers the interval before the refund appears in the list.
        $knownReference = $payment->getStripeRefundId();
        $missing = array_diff(array_filter([...array_keys($previous), $knownReference]), array_keys($observed));
        if ($eventRefundId !== null) {
            $missing[] = $eventRefundId;
        }
        foreach (array_unique($missing) as $id) {
            $refund = $this->client->retrieveRefund($id);
            $this->checkRefund($payment, $refund);
            if ($refund['id'] !== $id) {
                throw new \LogicException('Référence de remboursement Stripe incohérente.');
            }
            $observed[$id] = $refund;
        }
        if ($immediate !== null) {
            $this->checkRefund($payment, $immediate);
            $observed[$immediate['id']] ??= $immediate;
        }
        ksort($observed);

        $snapshot = [];
        $attempt = $payment->getRefundAttemptKey();
        $attemptRefund = null;
        $succeeded = 0;
        $pending = 0;
        foreach ($observed as $id => $refund) {
            if (isset($previous[$id]) && $previous[$id]['amount'] !== $refund['amount']) {
                throw new \LogicException('Le montant d’un remboursement Stripe a changé.');
            }
            $snapshot[$id] = ['amount' => $refund['amount'], 'status' => $refund['status']];
            if ($refund['status'] === 'succeeded') {
                $succeeded += $refund['amount'];
            } elseif (in_array($refund['status'], ['pending', 'requires_action'], true)) {
                $pending += $refund['amount'];
            }
            if ($attempt !== null && ($id === $knownReference || ($refund['metadata']['gift_card_refund'] ?? null) === $attempt)) {
                if ($attemptRefund !== null) {
                    throw new \LogicException('Plusieurs remboursements Stripe correspondent à la même tentative.');
                }
                $attemptRefund = $refund;
            }
        }
        if ($succeeded + $pending > $payment->getExpectedAmountCents()) {
            throw new \LogicException('Le cumul des remboursements dépasse le montant encaissé.');
        }
        if ($payment->hasUnresolvedHistoricalRefund() && $succeeded === 0) {
            throw new \LogicException('Le remboursement partiel historique exige une vérification chez Stripe.');
        }

        $wasRefunded = $payment->getGiftCardPaymentStatus() === PaymentStatus::REFUNDED;
        $before = $payment->getSucceededRefundCents() + $payment->getPendingRefundCents();
        $payment->recordStripeRefunds($snapshot);
        if ($succeeded > 0 && $succeeded < $payment->getExpectedAmountCents()) {
            $payment->recordPartialRefund();
        }

        $restore = $payment->getPreviousCardStatus();
        $attemptFailed = $attemptRefund !== null && in_array($attemptRefund['status'], ['failed', 'canceled'], true);
        if ($attemptFailed && !$wasRefunded) {
            $payment->clearRefundAttempt();
        } elseif ($attemptRefund !== null) {
            $payment->setStripeRefundId($attemptRefund['id']);
        }

        $fullyRefunded = $succeeded === $payment->getExpectedAmountCents();
        if ($fullyRefunded) {
            $payment->setStatus(PaymentStatus::REFUNDED->value);
        }
        if ($card === null) {
            return $attemptFailed;
        }

        $held = $payment->hasRefundHold();
        if (($card->getStatus() === CardStatus::USED || $card->hasBeenDebited()) && ($succeeded + $pending > 0 || $fullyRefunded || $wasRefunded)) {
            if (($succeeded + $pending > 0 && $before === 0) || ($fullyRefunded && !$wasRefunded)) {
                $this->log($card, 'Conflit : remboursement Stripe après utilisation', null, $eventRefundId);
            }
            if ($card->getStatus() !== CardStatus::USED) {
                $card->setStatus($fullyRefunded || $wasRefunded ? CardStatus::REFUNDED : CardStatus::REFUNDING);
            }
        } elseif ($fullyRefunded || $wasRefunded) {
            if (!$wasRefunded) {
                $this->log($card, 'Remboursement confirmé', null, $eventRefundId ?? $attemptRefund['id'] ?? null);
            }
            $card->setStatus(CardStatus::REFUNDED);
        } elseif ($held) {
            if ($card->getStatus() !== CardStatus::REFUNDING) {
                $this->log($card, 'Carte bloquée : remboursement Stripe', null, $eventRefundId);
            }
            $card->setStatus(CardStatus::REFUNDING);
        } elseif ($card->getStatus() === CardStatus::REFUNDING) {
            $card->setStatus($restore ?? CardStatus::AVAILABLE);
            $this->log($card, 'Carte débloquée après rapprochement Stripe', null, $eventRefundId);
        }

        return $attemptFailed;
    }

    private function checkRefund(Payment $payment, array $refund): void
    {
        if (!is_string($refund['id'] ?? null)
            || !preg_match('/\Are_[A-Za-z0-9]+\z/', $refund['id'])
            || ($refund['payment_intent'] ?? null) !== $payment->getStripePaymentIntentId()
            || ($refund['currency'] ?? null) !== 'eur'
            || (array_key_exists('livemode', $refund) && $refund['livemode'] !== $this->configuration->mode->isLive())
            || !is_int($refund['amount'] ?? null) || $refund['amount'] < 1
            || $refund['amount'] > $payment->getExpectedAmountCents()
            || !in_array($refund['status'] ?? null, self::STATUSES, true)) {
            throw new \LogicException('Données de remboursement Stripe incohérentes.');
        }
    }

    private function log(GiftCard $card, string $action, ?string $actor, ?string $reference = null): void
    {
        $this->entityManager->persist(new GiftCardOperation($card, $action, $actor, $reference));
    }
}
