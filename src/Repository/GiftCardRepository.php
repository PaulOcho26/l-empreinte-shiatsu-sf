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
