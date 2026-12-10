<?php

namespace App\Service\GiftCard;

use App\Message\NotifyGiftCardWithdrawal;
use App\Service\GiftCard\Stripe\StripeConfiguration;
use Doctrine\DBAL\Connection;
use Symfony\Component\Messenger\MessageBusInterface;

final class GiftCardWithdrawalService
{
    public function __construct(
        private readonly Connection $db,
        private readonly MessageBusInterface $bus,
        private readonly StripeConfiguration $stripe,
    ) {
    }

    public function record(
        string $id,
        string $name,
        string $email,
        string $reference,
    ): void {
        $name = trim($name);
        $email = trim($email);
        $reference = trim($reference);

        if (!preg_match('/\A[0-9a-f]{32}\z/', $id)
            || $name === '' || mb_strlen($name) > 120
            || !filter_var($email, FILTER_VALIDATE_EMAIL)
            || mb_strlen($email) > 254
            || $reference === '' || mb_strlen($reference) > 500) {
            throw new \DomainException('Les informations de rétractation sont invalides.');
        }

        $this->db->transactional(function () use ($id, $name, $email, $reference): void {
            $parameters = [
                'id' => $id,
                'mode' => $this->stripe->mode->value,
                'name' => $name,
                'email' => $email,
                'reference' => $reference,
            ];

            $inserted = $this->db->executeStatement(<<<'SQL'
                INSERT INTO gift_card_withdrawal
                    (id, mode, purchaser_name, purchaser_email, contract_reference)
                VALUES (:id, :mode, :name, :email, :reference)
                ON CONFLICT (id) DO NOTHING
                SQL, $parameters);

            if ($inserted === 1) {
                $this->bus->dispatch(new NotifyGiftCardWithdrawal($id));

                return;
            }

            $existing = $this->db->fetchOne(<<<'SQL'
                SELECT 1 FROM gift_card_withdrawal
                WHERE id = :id AND mode = :mode
                  AND purchaser_name = :name
                  AND purchaser_email = :email
                  AND contract_reference = :reference
                SQL, $parameters);

            if ($existing === false) {
                throw new \DomainException('Veuillez renouveler votre déclaration.');
            }
        });
    }
}
