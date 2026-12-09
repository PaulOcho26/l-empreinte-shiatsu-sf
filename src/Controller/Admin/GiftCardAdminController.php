<?php

namespace App\Controller\Admin;

use App\Entity\GiftCard;
use App\Entity\GiftCardDelivery;
use App\Entity\GiftCardOperation;
use App\Entity\Payment;
use App\Enum\GiftCardRefundResult;
use App\Enum\GiftCardStatus;
use App\Repository\GiftCardRepository;
use App\Repository\PaymentRepository;
use App\Service\GiftCard\GiftCardDeliveryService;
use App\Service\GiftCard\GiftCardService;
use App\Service\GiftCard\Stripe\GiftCardRefundService;
use App\Service\GiftCard\Stripe\GiftCardCheckout;
use App\Service\GiftCard\Stripe\StripeConfiguration;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Stripe\Exception\ApiErrorException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[Route('/admin/cartes-cadeaux', name: 'app_admin_gift_card_')]
#[IsGranted('ROLE_ADMIN')]
final class GiftCardAdminController extends AbstractController
{
    public function __construct(private readonly StripeConfiguration $stripe, private readonly PaymentRepository $payments)
    {
    }

    #[Route('', name: 'index', methods: ['GET'])]
    public function index(Request $request, GiftCardRepository $repository): Response
    {
        $code = trim($request->query->getString('code'));
        $page = max(1, $request->query->getInt('page', 1));
        $query = $repository->adminQuery($this->stripe->mode, $code);
        $pageSize = 30;
        $lastPage = max(1, (int) ceil((clone $query)->select('COUNT(card.id)')->getQuery()->getSingleScalarResult() / $pageSize));
        $page = min($page, $lastPage);

        return $this->render('admin/gift_card/index.html.twig', [
            'cards' => $query->orderBy('card.createdAt', 'DESC')->addOrderBy('card.id', 'DESC')
                ->setFirstResult(($page - 1) * $pageSize)->setMaxResults($pageSize)->getQuery()->getResult(),
            'code' => $code,
            'page' => $page,
            'lastPage' => $lastPage,
        ]);
    }

    #[Route('/{id}', name: 'show', requirements: ['id' => '\\d+'], methods: ['GET'])]
    public function show(GiftCard $card, EntityManagerInterface $em): Response
    {
        $payment = $this->visiblePayment($card);

        return $this->render('admin/gift_card/show.html.twig', [
            'card' => $card,
            'payment' => $payment,
            'delivery' => $em->find(GiftCardDelivery::class, ['card' => $card->getId()]),
            'history' => $em->getRepository(GiftCardOperation::class)
                ->findBy(['card' => $card], ['createdAt' => 'DESC', 'id' => 'DESC']),
        ]);
    }

    #[Route('/achats', name: 'purchases', methods: ['GET'])]
    public function purchases(Request $request): Response
    {
        $pageSize = 30;
        $lastPage = max(1, (int) ceil($this->payments->countGiftCardPurchases($this->stripe->mode) / $pageSize));
        $page = min($lastPage, max(1, $request->query->getInt('page', 1)));

        return $this->render('admin/gift_card/purchases.html.twig', [
            'payments' => $this->payments->listGiftCardPurchases($this->stripe->mode, $pageSize, ($page - 1) * $pageSize),
            'page' => $page,
            'lastPage' => $lastPage,
        ]);
    }

    #[Route('/{id}/utiliser', name: 'consume', requirements: ['id' => '\\d+'], methods: ['POST'])]
    public function consume(GiftCard $card, Request $request, GiftCardService $giftCards): Response
    {
        $this->checkActionToken($request, 'consume_gift_card_', $card);

        try {
            $status = $giftCards->consume($card, $this->getUser()->getUserIdentifier());
        } catch (ApiErrorException|\LogicException) {
            $this->addFlash('error', 'Vérification Stripe indisponible. La carte n’a pas été utilisée.');

            return $this->redirectToRoute('app_admin_gift_card_show', ['id' => $card->getId()], Response::HTTP_SEE_OTHER);
        }
        $message = match ($status) {
            null => throw $this->createNotFoundException(),
            GiftCardStatus::AVAILABLE => 'La carte cadeau a été utilisée.',
            GiftCardStatus::USED => 'Cette carte cadeau a déjà été utilisée.',
            GiftCardStatus::EXPIRED => 'Cette carte cadeau est expirée.',
            GiftCardStatus::REFUNDING => 'Cette carte est bloquée pendant le remboursement.',
            GiftCardStatus::REFUNDED => 'Cette carte cadeau a été remboursée.',
        };
        $this->addFlash($status === GiftCardStatus::AVAILABLE ? 'success' : 'info', $message);

        return $this->redirectToRoute('app_admin_gift_card_show', ['id' => $card->getId()], Response::HTTP_SEE_OTHER);
    }

    #[Route('/{id}/relancer-envoi', name: 'retry_delivery', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function retryDelivery(GiftCard $card, Request $request, GiftCardDeliveryService $delivery): Response
    {
        $this->checkActionToken($request, 'retry_gift_card_', $card);
        $queued = $delivery->retryFailed($card, $this->getUser()->getUserIdentifier());
        $this->addFlash($queued ? 'success' : 'info', $queued
            ? 'La reprise de la livraison est en file.'
            : 'Aucune reprise disponible ou une reprise est déjà en file.');

        return $this->redirectToRoute('app_admin_gift_card_show', ['id' => $card->getId()], Response::HTTP_SEE_OTHER);
    }

    #[Route('/{id}/rembourser', name: 'refund', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function refund(GiftCard $card, Request $request, GiftCardRefundService $refunds): Response
    {
        $this->checkActionToken($request, 'refund_gift_card_', $card);
        try {
            $result = $refunds->request($card, $this->getUser()->getUserIdentifier());
        } catch (ApiErrorException|\LogicException) {
            $this->addFlash('error', 'Vérification Stripe indisponible. Consultez l’état du remboursement avant de réessayer.');

            return $this->redirectToRoute('app_admin_gift_card_show', ['id' => $card->getId()], Response::HTTP_SEE_OTHER);
        }
        $message = match ($result) {
            GiftCardRefundResult::CONFIRMED => 'Stripe a confirmé le remboursement.',
            GiftCardRefundResult::PENDING => 'Le remboursement est en cours de vérification. La carte reste bloquée.',
            GiftCardRefundResult::FAILED => 'Stripe a signalé un remboursement échoué ou annulé.',
            GiftCardRefundResult::USED => 'Le remboursement a été refusé car la carte est déjà utilisée.',
            GiftCardRefundResult::UNAVAILABLE => 'Le remboursement est indisponible pour cette carte.',
            GiftCardRefundResult::ALREADY_REFUNDED => 'Cette carte cadeau a déjà été remboursée.',
        };
        $this->addFlash($result === GiftCardRefundResult::CONFIRMED ? 'success' : 'info', $message);

        return $this->redirectToRoute('app_admin_gift_card_show', ['id' => $card->getId()], Response::HTTP_SEE_OTHER);
    }

    #[Route('/achats/{id}/rapprocher', name: 'reconcile', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function reconcile(int $id, Request $request, GiftCardCheckout $checkout): Response
    {
        $payment = $this->payments->findOneBy(['id' => $id, 'stripeMode' => $this->stripe->mode]);
        if ($payment === null) {
            throw $this->createNotFoundException();
        }
        if (!$this->isCsrfTokenValid('reconcile_gift_card_'.$id, $request->request->getString('_token'))) {
            throw $this->createAccessDeniedException('Jeton CSRF invalide.');
        }

        try {
            $reconciled = $checkout->reconcilePurchase($payment->getGiftCardRequestKey());
        } catch (ApiErrorException|\LogicException) {
            $this->addFlash('error', 'Rapprochement Stripe indisponible. Réessayez lorsque Stripe répond de nouveau.');

            return $this->redirectToRoute('app_admin_gift_card_purchases', status: Response::HTTP_SEE_OTHER);
        }
        $this->addFlash('info', $reconciled ? 'Le paiement a été rapproché avec Stripe.' : 'Aucun paiement encaissé à rapprocher.');

        return $this->redirectToRoute('app_admin_gift_card_purchases', status: Response::HTTP_SEE_OTHER);
    }

    private function visiblePayment(GiftCard $card): ?Payment
    {
        $payment = $this->payments->findOneBy(['giftCard' => $card]);
        if ($payment !== null && $payment->getStripeMode() !== $this->stripe->mode) {
            throw $this->createNotFoundException();
        }

        return $payment;
    }

    private function checkActionToken(Request $request, string $prefix, GiftCard $card): void
    {
        $this->visiblePayment($card);
        if (!$this->isCsrfTokenValid($prefix.$card->getId(), $request->request->getString('_token'))) {
            throw $this->createAccessDeniedException('Jeton CSRF invalide.');
        }
    }
}
