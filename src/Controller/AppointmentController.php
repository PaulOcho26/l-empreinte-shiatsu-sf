<?php

namespace App\Controller;

use App\Entity\Appointment;
use App\Entity\Treatment;
use App\Form\AppointmentType;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

final class AppointmentController extends AbstractController
{
    private const BOOKING_DAYS = 10;
    private const BOOKING_TIMES = ['09:00', '10:30', '14:00', '15:30', '17:00'];

    #[Route('/reserver/{id}', name: 'app_appointment_new', defaults: ['id' => null])]
    public function new(?Treatment $treatment, Request $request, EntityManagerInterface $entityManager): Response
    {
        $this->denyAccessUnlessGranted('ROLE_USER');

        $calendar = [];
        $today = new \DateTime('today');
        $now = new \DateTimeImmutable();
        $appointmentRepo = $entityManager->getRepository(Appointment::class);
        $duration = $treatment ? $treatment->getDuration() : 60;

        for ($i = 0; $i < self::BOOKING_DAYS; $i++) {
            $currentDate = (clone $today)->add(new \DateInterval("P{$i}D"));

            if ($currentDate->format('N') == 7) {
                continue;
            }

            $dayData = ['date' => $currentDate, 'slots' => []];
            $theoreticalSlots = self::BOOKING_TIMES;

            foreach ($theoreticalSlots as $time) {
                $slotDateTime = clone $currentDate;
                $slotDateTime->modify($time);
                $available = $slotDateTime > $now
                    && $appointmentRepo->isSlotAvailable($slotDateTime, $duration);

                $dayData['slots'][] = [
                    'time' => $time,
                    'full' => $slotDateTime,
                    'available' => $available,
                ];
            }

            $calendar[] = $dayData;
        }

        $appointment = new Appointment();

        if ($treatment) {
            $appointment->setTreatment($treatment);
        }

        $form = $this->createForm(AppointmentType::class, $appointment);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $requestedDate = $appointment->getDateTime();
            $selectedTreatment = $appointment->getTreatment();
            $submittedDuration = $selectedTreatment?->getDuration();

            if (!$selectedTreatment || !$selectedTreatment->isActive()
                || $submittedDuration === null || $submittedDuration <= 0) {
                $this->addFlash('error', 'Veuillez sélectionner un soin disponible.');

                return $this->redirectToRoute('app_appointment_new');
            }
            if ($requestedDate <= $now) {
                $this->addFlash('error', 'Ce créneau est déjà passé.');

                return $this->redirectToRoute('app_appointment_new', [
                    'id' => $selectedTreatment?->getId(),
                ]);
            }

            if ($requestedDate->format('N') == 7) {
                $this->addFlash('error', 'Le Sanctuaire est clos le dimanche.');

                return $this->redirectToRoute('app_appointment_new', [
                    'id' => $treatment?->getId(),
                ]);
            }

            if ($requestedDate >= (clone $today)->modify('+' . self::BOOKING_DAYS . ' days')
                || !in_array($requestedDate->format('H:i'), self::BOOKING_TIMES, true)
                || $requestedDate->format('s.u') !== '00.000000') {
                $this->addFlash('error', 'Ce créneau ne figure pas dans le calendrier de réservation.');

                return $this->redirectToRoute('app_appointment_new', [
                    'id' => $selectedTreatment->getId(),
                ]);
            }

            $reserved = $entityManager->wrapInTransaction(
                function (EntityManagerInterface $em) use (
                    $appointment,
                    $appointmentRepo,
                    $requestedDate,
                    $submittedDuration
                ): bool {
                    $appointmentRepo->lockForBooking();

                    if (!$appointmentRepo->isSlotAvailable($requestedDate, $submittedDuration)) {
                        return false;
                    }

                    $appointment
                        ->setPatient($this->getUser())
                        ->setDurationMinutes($submittedDuration)
                        ->setStatus('EN ATTENTE');

                    $em->persist($appointment);

                    return true;
                }
            );

            if (!$reserved) {
                $this->addFlash('error', 'Ce créneau est déjà habité.');

                return $this->redirectToRoute('app_appointment_new', [
                    'id' => $selectedTreatment->getId(),
                ]);
            }

            $this->addFlash('success', 'Votre demande de rendez-vous a bien été transmise à Sandrine.');

            return $this->redirectToRoute('app_home');
        }

        return $this->render('appointment/new.html.twig', [
            'form' => $form,
            'calendar' => $calendar,
            'selectedTreatment' => $treatment,
        ]);
    }
}
