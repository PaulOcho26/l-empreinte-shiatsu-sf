<?php

namespace App\Tests\Repository;

use App\Entity\Appointment;
use App\Entity\Treatment;
use App\Entity\User;
use App\Repository\AppointmentRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

final class AppointmentRepositoryTest extends KernelTestCase
{
    private EntityManagerInterface $entityManager;

    protected function setUp(): void
    {
        self::bootKernel();

        $this->entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $this->entityManager->getConnection()->beginTransaction();
    }

    protected function tearDown(): void
    {
        if ($this->entityManager->getConnection()->isTransactionActive()) {
            $this->entityManager->getConnection()->rollBack();
        }

        parent::tearDown();
    }

    public function testSlotAvailabilityRespectsTreatmentDurationAndFifteenMinuteBuffer(): void
    {
        $user = (new User())
            ->setEmail('test@example.com')
            ->setPassword('test')
            ->setFirstName('Test')
            ->setLastName('Patient')
            ->setRoles([])
            ->setWallet('0.00');

        $treatment = (new Treatment())
            ->setTitle('Test 70 min')
            ->setSlug('test-70')
            ->setDuration(70)
            ->setPrice('85.00')
            ->setProtocolBenefits('Test')
            ->setType('Soin Individuel')
            ->setIsActive(true);

        $appointment = (new Appointment())
            ->setDateTime(new \DateTimeImmutable('2026-10-20 10:30'))
            ->setStatus('CONFIRMÉ')
            ->setPatient($user)
            ->setTreatment($treatment)
            ->setDurationMinutes(70);

        $this->entityManager->persist($user);
        $this->entityManager->persist($treatment);
        $this->entityManager->persist($appointment);
        $this->entityManager->flush();

        /** @var AppointmentRepository $repository */
        $repository = $this->entityManager->getRepository(Appointment::class);

        self::assertTrue($repository->isSlotAvailable(new \DateTimeImmutable('2026-10-20 09:15'), 60));
        self::assertFalse($repository->isSlotAvailable(new \DateTimeImmutable('2026-10-20 09:16'), 60));
        self::assertFalse($repository->isSlotAvailable(new \DateTimeImmutable('2026-10-20 11:54'), 60));
        self::assertTrue($repository->isSlotAvailable(new \DateTimeImmutable('2026-10-20 11:55'), 60));

        // Une modification du soin ne change pas la duree reservee.
        $treatment->setDuration(90);
        $this->entityManager->flush();

        self::assertFalse($repository->isSlotAvailable(new \DateTimeImmutable('2026-10-20 11:54'), 60));
        self::assertTrue($repository->isSlotAvailable(new \DateTimeImmutable('2026-10-20 11:55'), 60));

        // Chevauchement avec la journee suivante.
        $appointment->setDateTime(new \DateTimeImmutable('2026-10-20 23:30'));
        $this->entityManager->flush();

        self::assertFalse($repository->isSlotAvailable(new \DateTimeImmutable('2026-10-21 00:54'), 60));
        self::assertTrue($repository->isSlotAvailable(new \DateTimeImmutable('2026-10-21 00:55'), 60));

        // Chevauchement avec la journee precedente.
        $appointment->setDateTime(new \DateTimeImmutable('2026-10-21 00:30'));
        $this->entityManager->flush();

        self::assertTrue($repository->isSlotAvailable(new \DateTimeImmutable('2026-10-20 23:15'), 60));
        self::assertFalse($repository->isSlotAvailable(new \DateTimeImmutable('2026-10-20 23:16'), 60));

    }

    public function testBookingLockPreventsConcurrentReservation(): void
    {
        $db = $this->entityManager->getConnection();
        $other = \Doctrine\DBAL\DriverManager::getConnection($db->getParams());
        $repository = $this->entityManager->getRepository(Appointment::class);

        try {
            $repository->lockForBooking();

            self::assertNotSame(
                $db->fetchOne('SELECT pg_backend_pid()'),
                $other->fetchOne('SELECT pg_backend_pid()')
            );

            self::assertIsNumeric(
                $other->fetchOne('SELECT COUNT(*) FROM appointment')
            );

            $other->beginTransaction();

            try {
                $other->executeStatement(
                    'LOCK TABLE appointment IN SHARE ROW EXCLUSIVE MODE NOWAIT'
                );
                self::fail('Le verrou concurrent aurait dû être refusé.');
            } catch (\Doctrine\DBAL\Exception\DriverException $e) {
                self::assertSame('55P03', $e->getSQLState());
            } finally {
                $other->rollBack();
            }

            $db->rollBack();

            $other->beginTransaction();
            $other->executeStatement(
                'LOCK TABLE appointment IN SHARE ROW EXCLUSIVE MODE NOWAIT'
            );

            self::assertTrue($other->isTransactionActive());
        } finally {
            if ($other->isTransactionActive()) {
                $other->rollBack();
            }
            $other->close();
        }
    }
}
