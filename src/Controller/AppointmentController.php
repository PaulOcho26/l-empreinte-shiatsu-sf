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
    #[Route('/reserver/{id}', name: 'app_appointment_new', defaults: ['id' => null])]
    public function new(?Treatment $treatment, Request $request, EntityManagerInterface $entityManager): Response
    {
        $this->denyAccessUnlessGranted('ROLE_USER');

        $calendar = [];
        $today = new \DateTime('today');
        $now = new \DateTimeImmutable();
        $appointmentRepo = $entityManager->getRepository(Appointment::class);
        $duration = $treatment ? $treatment->getDuration() : 60;

        for ($i = 0; $i < 10; $i++) {
            $currentDate = (clone $today)->add(new \DateInterval("P{$i}D"));

            if ($currentDate->format('N') == 7) {
                continue;
            }

            $dayData = ['date' => $currentDate, 'slots' => []];
            $theoreticalSlots = ['09:00', '10:30', '14:00', '15:30', '17:00'];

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
            $submittedDuration = $selectedTreatment->getDuration();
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

            if (!$appointmentRepo->isSlotAvailable($requestedDate, $submittedDuration)) {
                $this->addFlash('error', 'Ce créneau est déjà habité.');

                return $this->redirectToRoute('app_appointment_new', [
                    'id' => $treatment?->getId(),
                ]);
            }

            $appointment
                ->setPatient($this->getUser())
                ->setStatus('EN ATTENTE');

            $entityManager->persist($appointment);
            $entityManager->flush();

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
