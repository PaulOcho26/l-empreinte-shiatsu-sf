<?php

namespace App\Repository;

use App\Entity\Payment;
use App\Enum\GiftCardPaymentStatus;
use App\Enum\StripeMode;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\LockMode;
use Doctrine\DBAL\Types\Types;
use Doctrine\Persistence\ManagerRegistry;
use Symfony\Component\Uid\Uuid;

/** @extends ServiceEntityRepository<Payment> */
class PaymentRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Payment::class);
    }

    public function countGiftCardPurchases(StripeMode $mode): int
    {
        return (int) $this->createQueryBuilder('p')->select('COUNT(p.id)')
            ->where('p.stripeMode = :mode')->setParameter('mode', $mode->value)->getQuery()->getSingleScalarResult();
    }

    /** @return list<Payment> */
    public function listGiftCardPurchases(StripeMode $mode, int $limit, int $offset): array
    {
        return $this->createQueryBuilder('p')->where('p.stripeMode = :mode')->setParameter('mode', $mode->value)
            ->orderBy('p.createdAt', 'DESC')->addOrderBy('p.id', 'DESC')
            ->setMaxResults($limit)->setFirstResult($offset)->getQuery()->getResult();
    }

    /** @template T
     * @param callable(Payment): T $operation
     * @return T|null
     */
    public function withLockedGiftCardPurchase(string $requestKey, StripeMode $mode, callable $operation): mixed
    {
        $entityManager = $this->getEntityManager();

        return $entityManager->wrapInTransaction(function () use ($entityManager, $requestKey, $mode, $operation): mixed {
            $payment = $this->findOneBy(['giftCardRequestKey' => $requestKey, 'stripeMode' => $mode]);
            if ($payment === null) {
                return null;
            }

            $entityManager->refresh($payment, LockMode::PESSIMISTIC_WRITE);

            return $operation($payment);
        });
    }

    /**
     * A repeat with the same details succeeds without resetting the payment state.
     *
     * @param array{purchaserName: string, purchaserEmail: string, recipientName: string, message: ?string} $details
     */
    public function reserveGiftCardPurchase(
        string $requestKey,
        int $amountCents,
        string $amount,
        ?Uuid $payerId,
        array $details,
        StripeMode $mode,
        bool $acceptsNewPurchases,
    ): bool {
        $connection = $this->getEntityManager()->getConnection();

        return false !== $connection->fetchOne(<<<'SQL'
            INSERT INTO payment (
                amount, status, created_at, payer_id,
                gift_card_request_key, expected_amount_cents, gift_card_details, stripe_mode
            )
            SELECT :amount, :status, :createdAt, :payer, CAST(:requestKey AS VARCHAR), :cents, :details, CAST(:mode AS VARCHAR)
            WHERE :acceptsNewPurchases OR EXISTS (
                SELECT 1 FROM payment
                WHERE gift_card_request_key = CAST(:requestKey AS VARCHAR)
                    AND stripe_mode = CAST(:mode AS VARCHAR)
                    AND checkout_started_at IS NOT NULL
            )
            ON CONFLICT (gift_card_request_key) DO UPDATE
                SET gift_card_request_key = EXCLUDED.gift_card_request_key
                WHERE payment.expected_amount_cents = EXCLUDED.expected_amount_cents
                    AND payment.gift_card_details = EXCLUDED.gift_card_details
                    AND payment.payer_id IS NOT DISTINCT FROM EXCLUDED.payer_id
                    AND payment.stripe_mode = EXCLUDED.stripe_mode
            RETURNING id
            SQL, [
                'amount' => $amount,
                'status' => GiftCardPaymentStatus::PENDING->value,
                'createdAt' => new \DateTimeImmutable(),
                'payer' => $payerId?->toRfc4122(),
                'requestKey' => $requestKey,
                'cents' => $amountCents,
                'details' => $details,
                'mode' => $mode->value,
                'acceptsNewPurchases' => $acceptsNewPurchases,
            ], [
                'createdAt' => Types::DATETIME_IMMUTABLE,
                'cents' => Types::BIGINT,
                'details' => Types::JSONB,
                'acceptsNewPurchases' => Types::BOOLEAN,
            ]);
    }
}
