<?php

namespace App\Controller;

use App\Entity\GiftCard;
use App\Entity\User;
use App\Form\GiftCardType;
use App\Service\GiftCard\GiftCardService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Form\FormError;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

final class GiftCardController extends AbstractController
{
    #[Route('/cartes-cadeaux', name: 'app_gift_card_new', methods: ['GET', 'POST'])]
    public function new(Request $request, GiftCardService $giftCards): Response
    {
        $card = new GiftCard();
        $user = $this->getUser();

        if ($user instanceof User) {
            $card->setPurchaser($user);
            $card->setPurchaserName(trim($user->getFirstName().' '.$user->getLastName()));
            $card->setPurchaserEmail($user->getEmail());
        }

        $form = $this->createForm(GiftCardType::class, $card, [
            'request_key' => $request->isMethod('GET') ? bin2hex(random_bytes(16)) : null,
        ]);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            try {
                $giftCards->registerPendingPurchase($card, (string) $form->get('requestKey')->getData());
                $this->addFlash('success', 'Votre demande est enregistrée. Votre carte sera envoyée après confirmation du paiement.');

                return $this->redirectToRoute('app_gift_card_new', status: Response::HTTP_SEE_OTHER);
            } catch (\DomainException $exception) {
                $form->addError(new FormError($exception->getMessage()));
            }
        }

        return $this->render('gift_card/new.html.twig', ['form' => $form]);
    }
}
