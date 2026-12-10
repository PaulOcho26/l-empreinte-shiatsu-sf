<?php

namespace App\Service\GiftCard;

use App\Message\NotifyGiftCardWithdrawal;
use App\Service\GiftCard\Stripe\StripeConfiguration;
use Doctrine\DBAL\Connection;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Mailer\Transport\TransportInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;

#[AsMessageHandler]
final class GiftCardWithdrawalNotifier
{
    public function __construct(
        private readonly Connection $db,
        private readonly StripeConfiguration $stripe,
        #[Autowire(service: 'mailer.transports')]
        private readonly TransportInterface $transport,
        #[Autowire('%env(MAILER_DSN)%')]
        private readonly string $mailerDsn,
        #[Autowire('%env(GIFT_CARD_MAIL_FROM)%')]
        private readonly string $mailFrom,
        #[Autowire('%env(GIFT_CARD_WITHDRAWAL_NOTIFY_TO)%')]
        private readonly string $notifyTo,
    ) {
    }

    public function __invoke(NotifyGiftCardWithdrawal $message): void
    {
        try {
            $this->sendPhase($message->withdrawalId, false);
        } finally {
            $this->sendPhase($message->withdrawalId, true);
        }
    }

    private function sendPhase(string $id, bool $merchant): void
    {
        $this->db->transactional(function () use ($id, $merchant): void {
            $row = $this->db->fetchAssociative(
                'SELECT * FROM gift_card_withdrawal WHERE id = ? FOR UPDATE',
                [$id],
            );

            if ($row === false || $row['mode'] !== $this->stripe->mode->value) {
                throw new \LogicException('Déclaration absente ou mode incompatible.');
            }

            $column = $merchant ? 'merchant_notified_at' : 'acknowledged_at';

            if ($row[$column] !== null) {
                return;
            }

            if (strtolower((string) parse_url($this->mailerDsn, PHP_URL_SCHEME)) === 'null') {
                throw new \RuntimeException('Le transport e-mail est désactivé.');
            }

            $received = (new \DateTimeImmutable($row['received_at']))
                ->setTimezone(new \DateTimeZone('Europe/Paris'))
                ->format('d/m/Y à H:i:s T');

            $details = sprintf(
                "Référence de déclaration : %s\nDate et heure : %s\nNom : %s\nAdresse e-mail : %s\nAchat concerné : %s\n",
                $id,
                $received,
                $row['purchaser_name'],
                $row['purchaser_email'],
                $row['contract_reference'],
            );

            $subject = $merchant
                ? 'Nouvelle déclaration de rétractation'
                : 'Accusé de réception de votre rétractation';

            $body = $merchant
                ? "Une déclaration de rétractation a été enregistrée.\n\n".$details
                    ."\nConsultez votre administration des cartes cadeaux."
                : "Nous accusons réception de votre déclaration de rétractation.\n\n"
                    .$details."\nSandrine Tribhou — Shiatsu traditionnel";

            $recipient = $merchant ? $this->notifyTo : $row['purchaser_email'];

            if (!filter_var($recipient, FILTER_VALIDATE_EMAIL)) {
                throw new \RuntimeException('Destinataire de notification non configuré.');
            }

            $email = (new Email())
                ->from(new Address($this->mailFrom, 'L’Empreinte – Sandrine Tribhou'))
                ->to($recipient)
                ->subject($subject)
                ->text($body);

            $domain = substr($this->mailFrom, strrpos($this->mailFrom, '@') + 1);
            $phase = $merchant ? 'merchant' : 'receipt';

            $email->getHeaders()->addIdHeader(
                'Message-ID',
                sprintf('withdrawal-%s-%s@%s', $id, $phase, $domain),
            );

            if ($this->transport->send($email) === null) {
                throw new \RuntimeException('Le transport n’a pas accepté le courriel.');
            }

            $this->db->executeStatement(
                "UPDATE gift_card_withdrawal SET $column = CURRENT_TIMESTAMP WHERE id = ?",
                [$id],
            );
        });
    }
}
