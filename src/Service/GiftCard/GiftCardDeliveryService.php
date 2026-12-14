<?php

namespace App\Service\GiftCard;

use App\Entity\GiftCard;
use App\Entity\GiftCardDelivery;
use App\Entity\GiftCardOperation;
use App\Entity\Payment;
use App\Enum\GiftCardDeliveryStatus as DeliveryStatus;
use App\Enum\GiftCardPaymentStatus;
use App\Enum\GiftCardStatus;
use App\Message\DeliverGiftCard;
use App\Repository\PaymentRepository;
use App\Service\GiftCard\Stripe\StripeConfiguration;
use App\Service\GiftCard\Stripe\GiftCardRefundService;
use Stripe\Exception\ApiErrorException;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bridge\Twig\Mime\TemplatedEmail;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Mailer\Transport\TransportInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Mime\Address;

final class GiftCardDeliveryService
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly PaymentRepository $payments,
        private readonly MessageBusInterface $bus,
        private readonly GiftCardPdf $pdf,
        #[Autowire(service: 'mailer.transports')]
        private readonly TransportInterface $transport,
        #[Autowire('%env(MAILER_DSN)%')]
        private readonly string $mailerDsn,
        #[Autowire('%env(GIFT_CARD_MAIL_FROM)%')]
        private readonly string $mailFrom,
        private readonly StripeConfiguration $stripe,
        private readonly GiftCardRefundService $refunds,
    ) {
    }

    /** The caller holds the payment lock and commits the Doctrine queue entry with the purchase. */
    public function schedule(Payment $payment, bool $resumeSuspended = false): void
    {
        $card = $payment->getGiftCard();
        if (!$this->canDeliver($payment) || $payment->hasRefundHold()) {
            throw new \LogicException('La livraison exige une carte liée à un paiement confirmé.');
        }
        $delivery = $card->getId() === null ? null : $this->findDelivery($card);
        if ($delivery !== null) {
            if ($resumeSuspended) {
                $this->entityManager->refresh($delivery);
                $this->queueFailed($payment, $delivery, null);
            }

            return;
        }

        $this->entityManager->persist(new GiftCardDelivery($card));
        $this->bus->dispatch(new DeliverGiftCard($payment->getGiftCardRequestKey()));
    }

    public function retryFailed(GiftCard $card, string $actor): bool
    {
        $key = $this->payments->findOneBy(['giftCard' => $card, 'stripeMode' => $this->stripe->mode])?->getGiftCardRequestKey();
        if ($key === null) {
            return false;
        }

        return $this->payments->withLockedGiftCardPurchase($key, $this->stripe->mode, function (Payment $payment) use ($actor): bool {
            $card = $payment->getGiftCard();
            if (!$this->canDeliver($payment)) {
                return false;
            }
            $this->entityManager->refresh($card);
            if (in_array($card->getStatus(), [GiftCardStatus::REFUNDING, GiftCardStatus::REFUNDED], true)) {
                return false;
            }

            $delivery = $this->findDelivery($card);
            if ($delivery === null) {
                return false;
            }
            $this->entityManager->refresh($delivery);
            return $this->queueFailed($payment, $delivery, $actor);
        }) ?? false;
    }

    private function queueFailed(Payment $payment, GiftCardDelivery $delivery, ?string $actor): bool
    {
        if ($delivery->getRetryQueuedAt() !== null
            || ($delivery->getGenerationStatus() !== DeliveryStatus::FAILED && $delivery->getSendStatus() !== DeliveryStatus::FAILED)) {
            return false;
        }

        $delivery->markRetryQueued();
        $this->entityManager->persist(new GiftCardOperation($payment->getGiftCard(), 'Reprise de la livraison mise en file', $actor));
        $this->bus->dispatch(new DeliverGiftCard($payment->getGiftCardRequestKey()));

        return true;
    }

    #[AsMessageHandler]
    public function __invoke(DeliverGiftCard $message): void
    {
        $payment = $this->payments->findOneBy(['giftCardRequestKey' => $message->purchaseKey]);
        if ($payment !== null && $payment->getStripeMode() !== $this->stripe->mode) {
            throw new \RuntimeException('La livraison appartient à un achat de l’autre mode Stripe.');
        }

        // Each phase commits independently so an SMTP retry always reuses the saved PDF.
        $this->process($message, function (GiftCard $card, GiftCardDelivery $delivery): ?\Throwable {
            if ($delivery->getGenerationStatus() === DeliveryStatus::COMPLETED) {
                return null;
            }

            try {
                $delivery->clearRetryQueued();
                $delivery->recordPdf($this->pdf->render($card, true));
            } catch (\Throwable $failure) {
                $delivery->recordGenerationFailure();

                return $failure;
            }

            return null;
        });

        $this->process($message, function (GiftCard $card, GiftCardDelivery $delivery, Payment $payment): ?\Throwable {
            if ($delivery->getSendStatus() === DeliveryStatus::COMPLETED) {
                return null;
            }

            try {
                $delivery->clearRetryQueued();
                $this->send($card, $delivery, $payment);
                $delivery->recordSent();
            } catch (\Throwable $failure) {
                $delivery->recordSendFailure();

                return $failure;
            }

            return null;
        }, beforeSend: true);
    }

    private function process(DeliverGiftCard $message, callable $phase, bool $beforeSend = false): void
    {
        $failure = $this->payments->withLockedGiftCardPurchase($message->purchaseKey, $this->stripe->mode, function (Payment $payment) use ($phase, $beforeSend): ?\Throwable {
            $card = $payment->getGiftCard();
            if (!$this->canDeliver($payment)) {
                return null;
            }
            $delivery = $this->findDelivery($card);
            if ($delivery === null) {
                throw new \LogicException('Le suivi de livraison de la carte est introuvable.');
            }
            $this->entityManager->refresh($delivery);
            $this->entityManager->refresh($card);
            if ($delivery->getSendStatus() === DeliveryStatus::COMPLETED) {
                return null;
            }

            try {
                if ($beforeSend || $payment->hasRefundHold() || $card->getStatus() === GiftCardStatus::REFUNDING) {
                    $this->refunds->reconcile($payment);
                }
            } catch (ApiErrorException|\LogicException $exception) {
                $this->recordBlockedDelivery($delivery);

                return $exception;
            }
            if ($card->getStatus() === GiftCardStatus::REFUNDED) {
                $delivery->clearRetryQueued();

                return null;
            }
            if ($payment->hasRefundHold() || $card->getStatus() === GiftCardStatus::REFUNDING) {
                $this->recordBlockedDelivery($delivery);

                return new \RuntimeException('Livraison suspendue pendant le remboursement.');
            }

            return $phase($card, $delivery, $payment);
        });

        if ($failure !== null) {
            throw $failure;
        }
    }

    private function recordBlockedDelivery(GiftCardDelivery $delivery): void
    {
        $delivery->clearRetryQueued();
        if ($delivery->getGenerationStatus() === DeliveryStatus::COMPLETED) {
            $delivery->recordSendFailure();
        } else {
            $delivery->recordGenerationFailure();
        }
    }

    private function canDeliver(Payment $payment): bool
    {
        return $payment->getStripeMode() === $this->stripe->mode
            && $payment->getGiftCardPaymentStatus() === GiftCardPaymentStatus::CONFIRMED
            && $payment->getStripePaymentIntentId() !== null
            && $payment->getGiftCard() !== null;
    }

    private function findDelivery(GiftCard $card): ?GiftCardDelivery
    {
        return $this->entityManager->find(GiftCardDelivery::class, ['card' => $card->getId()]);
    }

    private function send(GiftCard $card, GiftCardDelivery $delivery, Payment $payment): void
    {
        if (strtolower((string) parse_url($this->mailerDsn, PHP_URL_SCHEME)) === 'null') {
            throw new \RuntimeException('Le transport e-mail des cartes cadeaux est désactivé.');
        }
        $pdf = $delivery->getPdf() ?? throw new \LogicException('Le PDF de référence doit être généré avant l’envoi.');
        $from = new Address($this->mailFrom, 'L’Empreinte – Sandrine Tribhou');
        $address = $from->getAddress();
        $domain = substr($address, strrpos($address, '@') + 1);
        $timezone = new \DateTimeZone('Europe/Paris');
        $baseUrl = $this->stripe->returnBaseUrl();
        $terms = $payment->getGiftCardDetails()['termsText'] ?? null;

        $email = (new TemplatedEmail())
            ->from($from)
            ->to($card->getPurchaserEmail())
            ->subject('Votre carte cadeau L’Empreinte')
            ->htmlTemplate('emails/gift_card.html.twig')
            ->context([
                'purchaserName' => $card->getPurchaserName(),
                'recipientName' => $card->getRecipientName(),
                'amount' => str_replace('.', ',', (string) $card->getAmount()),
                'purchaseReference' => $payment->getId(),
                'cardReference' => $card->getCode(),
                'issuedAt' => $card->getCreatedAt()?->setTimezone($timezone)->format('d/m/Y à H:i'),
                'expiresAt' => $card->getExpiresAt()?->setTimezone($timezone)->format('d/m/Y à H:i'),
                'withdrawalUrl' => $baseUrl.'/cartes-cadeaux/retractation',
                'privacyUrl' => $baseUrl.'/cartes-cadeaux/confidentialite',
                'hasTerms' => is_string($terms) && $terms !== '',
                'testMode' => !$this->stripe->mode->isLive(),
            ])
            ->attach($pdf, 'carte-cadeau-l-empreinte.pdf', 'application/pdf');
        if (is_string($terms) && $terms !== '') {
            $email->attach($terms, 'conditions-generales-de-vente.txt', 'text/plain; charset=UTF-8');
        }

        $email->getHeaders()->addIdHeader('Message-ID', sprintf('gift-card-%d@%s', $card->getId(), $domain));

        // The Messenger worker sends synchronously so we record transport acceptance.
        if ($this->transport->send($email) === null) {
            throw new \RuntimeException('Le transport e-mail n’a pas accepté le message.');
        }
    }
}
