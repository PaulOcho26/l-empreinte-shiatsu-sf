<?php

namespace App\Service\GiftCard;

use App\Entity\GiftCard;
use App\Enum\GiftCardStatus;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bridge\Twig\Mime\TemplatedEmail;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Mime\Address;
use Symfony\Component\Validator\Exception\ValidationFailedException;
use Symfony\Component\Validator\Validator\ValidatorInterface;

final class GiftCardService
{
    private readonly \DateInterval $validity;

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly ValidatorInterface $validator,
        private readonly GiftCardPdf $pdf,
        private readonly MailerInterface $mailer,
        #[Autowire('%env(int:GIFT_CARD_VALIDITY_DAYS)%')]
        int $validityDays,
    ) {
        if ($validityDays < 1) {
            throw new \InvalidArgumentException('GIFT_CARD_VALIDITY_DAYS doit être strictement positif.');
        }

        $this->validity = new \DateInterval("P{$validityDays}D");
    }

    public function issue(GiftCard $card): void
    {
        if ($card->getId() !== null) {
            throw new \LogicException('Cette carte cadeau a déjà été émise.');
        }

        $violations = $this->validator->validate($card);
        if (count($violations) > 0) {
            throw new ValidationFailedException($card, $violations);
        }

        $now = new \DateTimeImmutable();
        [$euros, $cents] = array_pad(explode('.', str_replace(',', '.', $card->getAmount())), 2, '');

        $card
            ->setAmount((string) (int) $euros.'.'.str_pad($cents, 2, '0'))
            ->setCode(strtoupper(bin2hex(random_bytes(16))))
            ->setCreatedAt($now)
            ->setExpiresAt($now->add($this->validity));
        $card->setStatus(GiftCardStatus::AVAILABLE);

        $email = (new TemplatedEmail())
            ->from(new Address('contact@l-empreinte.fr', 'L’Empreinte – Sandrine Tribhou'))
            ->to($card->getPurchaserEmail())
            ->subject('Votre carte cadeau L’Empreinte')
            ->htmlTemplate('emails/gift_card.html.twig')
            ->context([
                'purchaserName' => $card->getPurchaserName(),
                'recipientName' => $card->getRecipientName(),
            ])
            ->attach($this->pdf->render($card), 'carte-cadeau-l-empreinte.pdf', 'application/pdf');

        $this->entityManager->wrapInTransaction(function () use ($card, $email): void {
            $this->entityManager->persist($card);
            $this->entityManager->flush();

            // The existing Doctrine Messenger transport enqueues on the same database connection.
            $this->mailer->send($email);
        });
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
