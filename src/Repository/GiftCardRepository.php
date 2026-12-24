<?php

namespace App\Repository;

use App\Entity\GiftCard;
use App\Entity\Payment;
use App\Enum\StripeMode;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\ORM\QueryBuilder;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<GiftCard>
 */
class GiftCardRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, GiftCard::class);
    }

    public function findForMode(StripeMode $mode, string $code): ?GiftCard
    {
        return $this->createQueryBuilder('card')
            ->leftJoin(Payment::class, 'payment', 'WITH', 'payment.giftCard = card')
            ->where('card.code = :code')
            ->andWhere('payment.id IS NULL OR payment.stripeMode = :mode')
            ->setParameter('code', $code)
            ->setParameter('mode', $mode->value)
            ->getQuery()
            ->getOneOrNullResult();
    }

    public function adminQuery(StripeMode $mode, string $code): QueryBuilder
    {
        $query = $this->createQueryBuilder('card')
            ->leftJoin(Payment::class, 'payment', 'WITH', 'payment.giftCard = card')
            ->where('payment.id IS NULL OR payment.stripeMode = :mode')
            ->setParameter('mode', $mode->value);
        if ($code !== '') {
            $query->andWhere('card.code = :code')->setParameter('code', $code);
        }

        return $query;
    }
}
