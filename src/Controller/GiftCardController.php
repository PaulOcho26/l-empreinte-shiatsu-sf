<?php

namespace App\Controller;

use App\Entity\GiftCard;
use App\Entity\User;
use App\Form\GiftCardType;
use App\Service\GiftCard\GiftCardService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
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

        $form = $this->createForm(GiftCardType::class, $card);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $giftCards->issue($card);
            $this->addFlash('success', 'Votre carte cadeau a été créée. Vous la recevrez en PDF à l’adresse indiquée.');

            return $this->redirectToRoute('app_gift_card_new', status: Response::HTTP_SEE_OTHER);
        }

        return $this->render('gift_card/new.html.twig', ['form' => $form]);
    }
}
