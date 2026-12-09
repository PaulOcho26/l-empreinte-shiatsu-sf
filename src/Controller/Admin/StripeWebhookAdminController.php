<?php

namespace App\Controller\Admin;

use App\Entity\User;
use App\Service\GiftCard\Stripe\StripeConfiguration;
use App\Service\GiftCard\Stripe\StripeWebhookInbox;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[Route('/admin/cartes-cadeaux/evenements-stripe', name: 'app_admin_stripe_webhook_')]
#[IsGranted('ROLE_ADMIN')]
final class StripeWebhookAdminController extends AbstractController
{
    #[Route('', name: 'index', methods: ['GET'])]
    public function index(Request $request, StripeWebhookInbox $inbox, StripeConfiguration $stripe): Response
    {
        $eventId = trim($request->query->getString('event'));
        if ($eventId !== '' && !preg_match('/\Aevt_[A-Za-z0-9]{1,251}\z/', $eventId)) {
            $this->addFlash('error', 'L’identifiant Stripe doit commencer par evt_.');

            return $this->redirectToRoute('app_admin_stripe_webhook_index');
        }

        return $this->render('admin/gift_card/stripe_webhooks.html.twig', [
            'events' => $inbox->monitor($stripe->mode, $eventId === '' ? null : $eventId),
            'eventId' => $eventId,
            'mode' => $stripe->mode->value,
        ]);
    }

    #[Route('/{eventId}/relancer', name: 'replay', requirements: ['eventId' => 'evt_[A-Za-z0-9]{1,251}'], methods: ['POST'])]
    public function replay(string $eventId, Request $request, StripeWebhookInbox $inbox, StripeConfiguration $stripe): Response
    {
        $user = $this->getUser();
        if (!$user instanceof User || $user->getId() === null
            || !$this->isCsrfTokenValid('stripe_webhook_'.$stripe->mode->value.'_'.$eventId, $request->request->getString('_token'))) {
            throw $this->createAccessDeniedException('Jeton CSRF invalide.');
        }

        $queued = $inbox->replay($stripe->mode, $eventId, $user->getId()->toRfc4122());
        $this->addFlash('info', $queued ? 'Événement Stripe remis en file.' : 'Aucun événement relançable avec cet identifiant.');

        return $this->redirectToRoute('app_admin_stripe_webhook_index', status: Response::HTTP_SEE_OTHER);
    }
}
