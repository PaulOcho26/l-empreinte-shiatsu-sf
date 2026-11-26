<?php

namespace App\Service\GiftCard;

use App\Entity\GiftCard;
use App\Enum\GiftCardStatus;
use App\Repository\PaymentRepository;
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
    ) {
        if ($minimumCents < 1 || $maximumCents < $minimumCents || $maximumCents > 9_999_999_999) {
            throw new \InvalidArgumentException('Les bornes des cartes cadeaux sont invalides.');
        }
    }

    public function registerPendingPurchase(GiftCard $draft, string $requestKey): void
    {
        if (!preg_match('/\A[0-9a-f]{32}\z/', $requestKey)) {
            throw new \DomainException('La référence du formulaire est invalide. Rechargez la page.');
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
            ],
        )) {
            throw new \DomainException('Ce formulaire a déjà servi pour un autre achat. Rechargez la page.');
        }
    }

    private static function formatEuros(int $cents, string $separator = '.'): string
    {
        return sprintf('%d%s%02d', intdiv($cents, 100), $separator, $cents % 100);
    }

    /** Returns the status observed under lock before any transition. */
    public function consume(GiftCard $card): GiftCardStatus
    {
        return $this->entityManager->wrapInTransaction(function () use ($card): GiftCardStatus {
            $this->entityManager->refresh($card, LockMode::PESSIMISTIC_WRITE);
            $status = $card->getEffectiveStatus();

            if ($status === GiftCardStatus::AVAILABLE) {
                $card->setStatus(GiftCardStatus::USED);
            } elseif ($status === GiftCardStatus::EXPIRED) {
                $card->setStatus(GiftCardStatus::EXPIRED);
            }

            return $status;
        });
    }
}
