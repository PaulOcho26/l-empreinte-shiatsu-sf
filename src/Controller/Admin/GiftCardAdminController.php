<?php

namespace App\Controller\Admin;

use App\Entity\GiftCard;
use App\Entity\GiftCardDelivery;
use App\Entity\GiftCardOperation;
use App\Entity\Payment;
use App\Enum\GiftCardRefundResult;
use App\Enum\GiftCardConsumptionResult;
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
            'consumeRequestKey' => bin2hex(random_bytes(16)),
            'balanceExpected' => $card->getRemainingAmountCents(),
        ]);
    }

    #[Route('/achats', name: 'purchases', methods: ['GET'])]
    public function purchases(Request $request): Response
    {
        $purchaseId = max(0, $request->query->getInt('achat', 0));

        if ($purchaseId > 0) {
            $payment = $this->payments->findOneBy([
                'id' => $purchaseId,
                'stripeMode' => $this->stripe->mode,
            ]);

            return $this->render('admin/gift_card/purchases.html.twig', [
                'payments' => $payment !== null && $payment->getGiftCardRequestKey() !== null ? [$payment] : [],
                'page' => 1,
                'lastPage' => 1,
                'purchaseId' => $purchaseId,
            ]);
        }

        $pageSize = 30;
        $lastPage = max(1, (int) ceil($this->payments->countGiftCardPurchases($this->stripe->mode) / $pageSize));
        $page = min($lastPage, max(1, $request->query->getInt('page', 1)));

        return $this->render('admin/gift_card/purchases.html.twig', [
            'purchaseId' => 0,
            'payments' => $this->payments->listGiftCardPurchases($this->stripe->mode, $pageSize, ($page - 1) * $pageSize),
            'page' => $page,
            'lastPage' => $lastPage,
        ]);
    }

    #[Route('/{id}/utiliser', name: 'consume', requirements: ['id' => '\\d+'], methods: ['POST'])]
    public function consume(GiftCard $card, Request $request, GiftCardService $giftCards): Response
    {
        $this->checkActionToken($request, 'consume_gift_card_', $card);

        $amountInput = trim($request->request->getString('amount'));
        $expectedInput = $request->request->getString('balance_expected');
        $requestKey = $request->request->getString('request_key');

        if (!preg_match('/\\A([0-9]{1,8})(?:[.,]([0-9]{1,2}))?\\z/', $amountInput, $matches)
            || !preg_match('/\\A[0-9]{1,12}\\z/', $expectedInput)
            || !preg_match('/\\A[a-f0-9]{32}\\z/', $requestKey)) {
            $this->addFlash('error', 'Montant ou données du formulaire invalides.');

            return $this->redirectToRoute('app_admin_gift_card_show', ['id' => $card->getId()], Response::HTTP_SEE_OTHER);
        }

        $amountCents = (int) $matches[1] * 100 + (int) str_pad($matches[2] ?? '', 2, '0');
        $expectedBalanceCents = (int) $expectedInput;

        if ($amountCents <= 0 || $expectedBalanceCents <= 0) {
            $this->addFlash('error', 'Le montant à débiter doit être supérieur à zéro.');

            return $this->redirectToRoute('app_admin_gift_card_show', ['id' => $card->getId()], Response::HTTP_SEE_OTHER);
        }

        try {
            $result = $giftCards->consume(
                $card,
                $amountCents,
                $expectedBalanceCents,
                $requestKey,
                $this->getUser()->getUserIdentifier(),
            );
        } catch (ApiErrorException|\LogicException) {
            $this->addFlash('error', 'Vérification Stripe indisponible. La carte n’a pas été débitée.');

            return $this->redirectToRoute('app_admin_gift_card_show', ['id' => $card->getId()], Response::HTTP_SEE_OTHER);
        }

        [$type, $message] = match ($result) {
            GiftCardConsumptionResult::DEBITED => ['success', 'Le montant a été débité. Le solde restant est mis à jour.'],
            GiftCardConsumptionResult::SETTLED => ['success', 'La carte cadeau est entièrement utilisée.'],
            GiftCardConsumptionResult::ALREADY_RECORDED => ['info', 'Cette demande a déjà été enregistrée ; aucun second débit n’a été effectué.'],
            GiftCardConsumptionResult::STALE_FORM => ['warning', 'Le solde a changé depuis l’ouverture du formulaire. Vérifiez le solde actuel avant de recommencer.'],
            GiftCardConsumptionResult::INSUFFICIENT_BALANCE => ['error', 'Le montant demandé dépasse le solde disponible.'],
            GiftCardConsumptionResult::UNAVAILABLE => ['error', 'Cette carte ne peut pas être débitée actuellement.'],
        };
        $this->addFlash($type, $message);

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

    #[Route(
        '/achats/{id}/documents/{document}',
        name: 'contract_document',
        requirements: ['id' => '\d+', 'document' => 'contrat|carte'],
        methods: ['GET'],
    )]
    public function contractDocument(int $id, string $document, EntityManagerInterface $em): Response
    {
        $payment = $this->payments->findOneBy([
            'id' => $id,
            'stripeMode' => $this->stripe->mode,
        ]);

        if ($payment === null
            || $payment->getStripeMode() !== $this->stripe->mode
            || $payment->getGiftCardRequestKey() === null
            || $payment->getStripePaymentIntentId() === null) {
            throw $this->createNotFoundException();
        }

        $card = $payment->getGiftCard();

        $headers = [
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
            'Referrer-Policy' => 'no-referrer',
        ];

        if ($document === 'carte') {
            if ($card === null) {
                throw $this->createNotFoundException();
            }

            $delivery = $em->find(GiftCardDelivery::class, ['card' => $card->getId()]);
            $pdf = $delivery?->getPdf();

            if ($pdf === null) {
                throw $this->createNotFoundException();
            }

            $headers['Content-Type'] = 'application/pdf';
            $headers['Content-Disposition'] = 'attachment; filename="carte-'.$id.'.pdf"';

            return new Response($pdf, Response::HTTP_OK, $headers);
        }

        $details = $payment->getGiftCardDetails() ?? [];
        $terms = $details['termsText'] ?? null;

        if (!is_string($terms) || trim($terms) === '') {
            throw $this->createNotFoundException('CGV historiques indisponibles.');
        }

        $timezone = new \DateTimeZone('Europe/Paris');
        $date = static fn (?\DateTimeImmutable $value): string =>
            $value?->setTimezone($timezone)->format('d/m/Y à H:i:s') ?? 'Non enregistrée';

        $content = implode("\n", [
            'L’EMPREINTE — COPIE DU CONTRAT',
            'Sandrine Tribhou — Shiatsu traditionnel',
            '',
            'Mode : '.$payment->getStripeMode()->value,
            'Référence de commande : '.$id,
            'Acheteur : '.($details['purchaserName'] ?? ''),
            'Courriel : '.($details['purchaserEmail'] ?? ''),
            'Bénéficiaire : '.($details['recipientName'] ?? ''),
            'Message : '.($details['message'] ?? ''),
            'Montant de la commande : '.str_replace('.', ',', (string) $payment->getAmount()).' EUR',
            'Frais de livraison : 0 EUR',
            'Enregistrement de la commande : '.$date($payment->getCreatedAt()),
            'Émission de la carte : '.$date($card?->getCreatedAt()),
            'Expiration : '.$date($card?->getExpiresAt()),
            'Dates et heures de Paris.',
            'Empreinte des CGV acceptées : '.($details['termsVersion'] ?? hash('sha256', $terms)),
            '',
            'CONDITIONS GÉNÉRALES DE VENTE ACCEPTÉES',
            '',
        ])."\n".$terms;

        $headers['Content-Type'] = 'text/plain; charset=UTF-8';
        $headers['Content-Disposition'] = 'attachment; filename="contrat-'.$id.'.txt"';

        return new Response($content, Response::HTTP_OK, $headers);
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
