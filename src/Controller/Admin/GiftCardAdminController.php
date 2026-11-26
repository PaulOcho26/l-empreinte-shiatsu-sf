<?php

namespace App\Controller\Admin;

use App\Entity\GiftCard;
use App\Enum\GiftCardStatus;
use App\Repository\GiftCardRepository;
use App\Service\GiftCard\GiftCardService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[Route('/admin/cartes-cadeaux', name: 'app_admin_gift_card_')]
#[IsGranted('ROLE_ADMIN')]
final class GiftCardAdminController extends AbstractController
{
    #[Route('', name: 'index', methods: ['GET'])]
    public function index(Request $request, GiftCardRepository $repository): Response
    {
        $code = trim($request->query->getString('code'));
        $page = max(1, $request->query->getInt('page', 1));
        $criteria = $code === '' ? [] : ['code' => $code];
        $pageSize = 30;
        $lastPage = max(1, (int) ceil($repository->count($criteria) / $pageSize));
        $page = min($page, $lastPage);

        return $this->render('admin/gift_card/index.html.twig', [
            'cards' => $repository->findBy($criteria, ['createdAt' => 'DESC', 'id' => 'DESC'], $pageSize, ($page - 1) * $pageSize),
            'code' => $code,
            'page' => $page,
            'lastPage' => $lastPage,
        ]);
    }

    #[Route('/{id}', name: 'show', requirements: ['id' => '\\d+'], methods: ['GET'])]
    public function show(GiftCard $card): Response
    {
        return $this->render('admin/gift_card/show.html.twig', ['card' => $card]);
    }

    #[Route('/{id}/utiliser', name: 'consume', requirements: ['id' => '\\d+'], methods: ['POST'])]
    public function consume(GiftCard $card, Request $request, GiftCardService $giftCards): Response
    {
        if (!$this->isCsrfTokenValid('consume_gift_card_'.$card->getId(), $request->request->getString('_token'))) {
            throw $this->createAccessDeniedException('Jeton CSRF invalide.');
        }

        $status = $giftCards->consume($card);
        $message = match ($status) {
            GiftCardStatus::AVAILABLE => 'La carte cadeau a été utilisée.',
            GiftCardStatus::USED => 'Cette carte cadeau a déjà été utilisée.',
            GiftCardStatus::EXPIRED => 'Cette carte cadeau est expirée.',
            GiftCardStatus::REFUNDED => 'Cette carte cadeau a été remboursée.',
        };
        $this->addFlash($status === GiftCardStatus::AVAILABLE ? 'success' : 'info', $message);

        return $this->redirectToRoute('app_admin_gift_card_show', ['id' => $card->getId()], Response::HTTP_SEE_OTHER);
    }
}
