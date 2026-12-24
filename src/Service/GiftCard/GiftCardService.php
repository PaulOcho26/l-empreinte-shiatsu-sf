<?php

namespace App\Service\GiftCard;

use App\Entity\GiftCard;
use App\Entity\GiftCardOperation;
use App\Entity\Payment;
use App\Enum\GiftCardPaymentStatus;
use App\Enum\GiftCardConsumptionResult;
use App\Enum\GiftCardStatus;
use App\Repository\PaymentRepository;
use App\Service\GiftCard\Stripe\StripeConfiguration;
use App\Service\GiftCard\Stripe\GiftCardRefundService;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Validator\Exception\ValidationFailedException;
use Symfony\Component\Validator\Validator\ValidatorInterface;

final class GiftCardService
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly ValidatorInterface $validator,
        private readonly PaymentRepository $payments,
        #[Autowire('%env(int:GIFT_CARD_MIN_AMOUNT_CENTS)%')]
        private readonly int $minimumCents,
        #[Autowire('%env(int:GIFT_CARD_MAX_AMOUNT_CENTS)%')]
        private readonly int $maximumCents,
        private readonly StripeConfiguration $stripe,
        private readonly GiftCardRefundService $refunds,
        #[Autowire('%env(int:GIFT_CARD_VALIDITY_MONTHS)%')]
        private readonly int $validityMonths = 6,
    ) {
        if ($minimumCents < 1 || $maximumCents < $minimumCents || $maximumCents > 9_999_999_999) {
            throw new \InvalidArgumentException('Les bornes des cartes cadeaux sont invalides.');
        }
        if ($validityMonths < 1) {
            throw new \InvalidArgumentException('La durée de validité doit être strictement positive.');
        }
    }

    public function registerPendingPurchase(GiftCard $draft, string $requestKey, string $terms): void
    {
        if (!preg_match('/\A[0-9a-f]{32}\z/', $requestKey)) {
            throw new \DomainException('La référence du formulaire est invalide. Rechargez la page.');
        }

        if (trim($terms) === '') {
            throw new \DomainException('Les conditions de vente sont indisponibles.');
        }

        $violations = $this->validator->validate($draft);
        if (count($violations) > 0) {
            throw new ValidationFailedException($draft, $violations);
        }

        [$euros, $fraction] = array_pad(explode('.', str_replace(',', '.', $draft->getAmount())), 2, '');
        $cents = (int) $euros * 100 + (int) str_pad($fraction, 2, '0');

        if ($cents < $this->minimumCents || $cents > $this->maximumCents) {
            throw new \DomainException(sprintf(
                'Saisissez un montant entre %s € et %s €.',
                self::formatEuros($this->minimumCents, ','),
                self::formatEuros($this->maximumCents, ','),
            ));
        }

        $acceptsNewPurchases = $this->stripe->acceptsNewPurchases();
        if (!$this->payments->reserveGiftCardPurchase(
            $requestKey,
            $cents,
            self::formatEuros($cents),
            $draft->getPurchaser()?->getId(),
            [
                'purchaserName' => $draft->getPurchaserName(),
                'purchaserEmail' => $draft->getPurchaserEmail(),
                'recipientName' => $draft->getRecipientName(),
                'message' => $draft->getMessage(),
                'termsText' => $terms,
                'termsVersion' => hash('sha256', $terms),
            ],
            $this->stripe->mode,
            $acceptsNewPurchases,
        )) {
            if (!$acceptsNewPurchases) {
                throw new \DomainException('Les nouveaux achats de cartes cadeaux sont temporairement indisponibles.');
            }

            throw new \DomainException('Ce formulaire a déjà servi pour un autre achat. Rechargez la page.');
        }
    }

    private static function formatEuros(int $cents, string $separator = '.'): string
    {
        return sprintf('%d%s%02d', intdiv($cents, 100), $separator, $cents % 100);
    }

    public function calculateExpirationDate(\DateTimeImmutable $now): \DateTimeImmutable
    {
        $targetMonth = $now->modify('first day of this month')
            ->add(new \DateInterval("P{$this->validityMonths}M"));
        $expiresAt = $targetMonth->setDate(
            (int) $targetMonth->format('Y'),
            (int) $targetMonth->format('n'),
            min((int) $now->format('j'), (int) $targetMonth->format('t')),
        );
        return $expiresAt;
    }

    /** Call inside the transaction that locks the payment and records its confirmation. */
    public function issueForConfirmedPayment(Payment $payment): void
    {
        if ($payment->getStripeMode() !== $this->stripe->mode
            || $payment->hasRefundHold()
            || $payment->getGiftCardPaymentStatus() !== GiftCardPaymentStatus::CONFIRMED
            || $payment->getStripePaymentIntentId() === null) {
            throw new \LogicException('L’émission exige un paiement confirmé.');
        }
        if ($payment->getGiftCard() !== null) {
            return;
        }

        $details = $payment->getGiftCardDetails();
        $now = new \DateTimeImmutable();
        $expiresAt = $this->calculateExpirationDate($now);
        $card = (new GiftCard())
            ->setAmount($payment->getAmount())
            ->setRecipientName($details['recipientName'])
            ->setMessage($details['message'])
            ->setPurchaser($payment->getPayer())
            ->setCode(strtoupper(bin2hex(random_bytes(16))))
            ->setCreatedAt($now)
            ->setExpiresAt($expiresAt);
        $initialBalance = $card->getAmountCents();
        if ($initialBalance === null || $initialBalance <= 0) {
            throw new \LogicException('Le montant initial de la carte cadeau est invalide.');
        }
        $card->setRemainingAmountCents($initialBalance);
        $card->setPurchaserName($details['purchaserName']);
        $card->setPurchaserEmail($details['purchaserEmail']);
        $card->setStatus(GiftCardStatus::AVAILABLE);

        $this->entityManager->persist($card);
        $payment->setGiftCard($card);
    }

    /**
     * Débite une carte sous verrou, avec protection contre les relectures
     * et les formulaires dont le solde affiché est devenu obsolète.
     */
    public function consume(
        GiftCard $card,
        int $amountCents,
        int $expectedBalanceCents,
        string $requestKey,
        ?string $actor = null,
    ): GiftCardConsumptionResult {
        if ($amountCents <= 0
            || $expectedBalanceCents < 0
            || !preg_match('/\A[a-f0-9]{32}\z/', $requestKey)) {
            return GiftCardConsumptionResult::UNAVAILABLE;
        }

        $purchase = $this->payments->findOneBy(['giftCard' => $card]);

        if ($purchase === null) {
            return $this->entityManager->wrapInTransaction(function () use (
                $card, $amountCents, $expectedBalanceCents, $requestKey, $actor
            ): GiftCardConsumptionResult {
                $this->entityManager->refresh($card, LockMode::PESSIMISTIC_WRITE);

                return $this->consumeLocked(
                    $card, $amountCents, $expectedBalanceCents, $requestKey, $actor
                );
            });
        }

        if ($purchase->getStripeMode() !== $this->stripe->mode) {
            return GiftCardConsumptionResult::UNAVAILABLE;
        }

        $result = $this->payments->withLockedGiftCardPurchase(
            $purchase->getGiftCardRequestKey(),
            $this->stripe->mode,
            function (Payment $payment) use (
                $amountCents, $expectedBalanceCents, $requestKey, $actor
            ): GiftCardConsumptionResult {
                $card = $payment->getGiftCard();
                if ($card === null) {
                    return GiftCardConsumptionResult::UNAVAILABLE;
                }

                // Cette réconciliation verrouille et rafraîchit déjà la carte.
                $this->refunds->reconcile($payment);

                return $this->consumeLocked(
                    $card, $amountCents, $expectedBalanceCents, $requestKey, $actor
                );
            },
        );

        return $result ?? GiftCardConsumptionResult::UNAVAILABLE;
    }

    private function consumeLocked(
        GiftCard $card,
        int $amountCents,
        int $expectedBalanceCents,
        string $requestKey,
        ?string $actor,
    ): GiftCardConsumptionResult {
        $operations = $this->entityManager->getRepository(GiftCardOperation::class);

        // Le verrou sur la carte sérialise les demandes concurrentes.
        if ($operations->findOneBy(['card' => $card, 'requestKey' => $requestKey]) !== null) {
            return GiftCardConsumptionResult::ALREADY_RECORDED;
        }

        $status = $card->getEffectiveStatus();
        if ($status === GiftCardStatus::EXPIRED) {
            $card->setStatus(GiftCardStatus::EXPIRED);

            return GiftCardConsumptionResult::UNAVAILABLE;
        }
        if ($status !== GiftCardStatus::AVAILABLE) {
            return GiftCardConsumptionResult::UNAVAILABLE;
        }

        $balance = $card->getRemainingAmountCents();
        if ($balance === null || $balance <= 0) {
            return GiftCardConsumptionResult::UNAVAILABLE;
        }

        if ($balance !== $expectedBalanceCents) {
            return GiftCardConsumptionResult::STALE_FORM;
        }

        if ($amountCents > $balance) {
            return GiftCardConsumptionResult::INSUFFICIENT_BALANCE;
        }

        $newBalance = $balance - $amountCents;
        $card->setRemainingAmountCents($newBalance);

        $settled = $newBalance === 0;
        if ($settled) {
            $card->setStatus(GiftCardStatus::USED);
        }

        $this->entityManager->persist(new GiftCardOperation(
            $card,
            $settled ? 'Carte utilisée' : 'Utilisation partielle',
            $actor,
            null,
            $amountCents,
            $newBalance,
            $requestKey,
        ));

        return $settled
            ? GiftCardConsumptionResult::SETTLED
            : GiftCardConsumptionResult::DEBITED;
    }

}
