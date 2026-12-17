<?php

namespace App\Repository;

use App\Entity\Appointment;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<Appointment>
 */
class AppointmentRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Appointment::class);
    }

    /**
     * LOGIQUE MÉTIER : Vérifie si un créneau est libre
     * Prend en compte la durée du soin + 15 min de "respiration"
     */
    public function lockForBooking(): void
    {
        $this->getEntityManager()->getConnection()->executeStatement(
            'LOCK TABLE appointment IN SHARE ROW EXCLUSIVE MODE'
        );
    }

    public function isSlotAvailable(\DateTimeInterface $requestedDate, int $duration): bool
    {
        $bufferMinutes = 15;

        $requestedStart = \DateTimeImmutable::createFromInterface($requestedDate);
        $requestedEnd = $requestedStart->modify("+{$duration} minutes");
        $requestedEndWithBuffer = $requestedEnd->modify("+{$bufferMinutes} minutes");

        return false === $this->getEntityManager()->getConnection()->fetchOne(
            "SELECT 1 FROM appointment
             WHERE date_time < :requestedEnd
               AND date_time + (duration_minutes + 15) * INTERVAL '1 minute' > :requestedStart
             LIMIT 1",
            [
                'requestedStart' => $requestedStart,
                'requestedEnd' => $requestedEndWithBuffer,
            ],
            [
                'requestedStart' => 'datetime_immutable',
                'requestedEnd' => 'datetime_immutable',
            ]
        );
    }

}
