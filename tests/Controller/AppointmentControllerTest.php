<?php

namespace App\Tests\Controller;

use App\Entity\User;
use App\Entity\Treatment;
use Doctrine\DBAL\DriverManager;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

final class AppointmentControllerTest extends WebTestCase
{
    public function testBookingWorkflow(): void
    {
        $client = static::createClient();
        $em = static::getContainer()->get(EntityManagerInterface::class);
        $db = DriverManager::getConnection($em->getConnection()->getParams());

        self::assertSame(
            'l_empreinte_test',
            $db->fetchOne('SELECT current_database()')
        );

        $suffix = bin2hex(random_bytes(6));

        $user = (new User())
            ->setEmail('booking-'.$suffix.'@example.invalid')
            ->setPassword('test')
            ->setFirstName('Test')
            ->setLastName('Reservation')
            ->setRoles(['ROLE_USER'])
            ->setWallet('0.00');

        $treatment = (new Treatment())
            ->setTitle('Soin test '.$suffix)
            ->setSlug('booking-'.$suffix)
            ->setDuration(60)
            ->setPrice('60.00')
            ->setProtocolBenefits('Test')
            ->setType('Soin Individuel')
            ->setIsActive(true);

        $em->persist($user);
        $em->persist($treatment);
        $em->flush();

        $userId = (string) $user->getId();
        $treatmentId = (string) $treatment->getId();
        $url = '/reserver/'.$treatmentId;

        try {
            $client->loginUser($user);
            $crawler = $client->request('GET', $url);

            self::assertResponseIsSuccessful();
            self::assertGreaterThan(
                0,
                $crawler->filter('.slot-btn')->count()
            );

            $slot = $crawler->filter('.slot-btn')
                ->first()->attr('data-full-date');

            self::assertNotNull($slot);

            $submit = function (string $date, ?string $chosenTreatment = null) use (
                $client, $url, $treatmentId
            ): void {
                $crawler = $client->request('GET', $url);
                self::assertResponseIsSuccessful();

                $data = $crawler->filter('#form-appointment')
                    ->form()->getPhpValues();

                $data['appointment']['treatment'] = $chosenTreatment ?? $treatmentId;
                $data['appointment']['date_time'] = $date;

                $client->request('POST', $url, $data);
            };

            $count = fn (): int => (int) $db->fetchOne(
                'SELECT COUNT(*) FROM appointment WHERE patient_id = ?',
                [$userId]
            );

            // Horaire absent du calendrier.
            $submit(substr($slot, 0, 10).'T12:34');
            self::assertResponseRedirects($url);
            self::assertSame(0, $count());

            // Au-delà de l'horizon autorisé.
            $outside = new \DateTimeImmutable('+12 days');
            if ($outside->format('N') === '7') {
                $outside = $outside->modify('+1 day');
            }

            $submit($outside->format('Y-m-d').'T09:00');
            self::assertResponseRedirects($url);
            self::assertSame(0, $count());

            // Dimanche.
            $submit((new \DateTimeImmutable('next sunday'))
                ->format('Y-m-d').'T09:00');
            self::assertResponseRedirects($url);
            self::assertSame(0, $count());

            // Soin non selectionne.
            $submit($slot, '');
            self::assertResponseStatusCodeSame(422);
            self::assertSame(0, $count());

            // Date passee.
            $submit('2000-01-03T09:00');
            self::assertResponseRedirects($url);
            self::assertSame(0, $count());

            // Reservation valide.
            $submit($slot);
            self::assertResponseRedirects('/');
            self::assertSame(1, $count());

            self::assertSame('EN ATTENTE', $db->fetchOne(
                'SELECT status FROM appointment WHERE patient_id = ?',
                [$userId]
            ));

            // Tentative de double reservation.
            $submit($slot);
            self::assertResponseRedirects($url);
            self::assertSame(1, $count());
            // Soin devenu inactif.
            $db->executeStatement(
                'UPDATE treatment SET is_active = FALSE WHERE id = ?',
                [$treatmentId]
            );

            $submit($slot);
            self::assertResponseStatusCodeSame(422);
            self::assertSame(1, $count());
        } finally {
            $db->executeStatement(
                'DELETE FROM appointment WHERE patient_id = ?',
                [$userId]
            );
            $db->delete('treatment', ['id' => $treatmentId]);
            $db->delete('"user"', ['id' => $userId]);
            $db->close();
        }
    }
}
