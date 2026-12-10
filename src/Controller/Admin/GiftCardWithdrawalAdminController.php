<?php

namespace App\Controller\Admin;

use App\Service\GiftCard\Stripe\StripeConfiguration;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[Route('/admin/cartes-cadeaux/retractations', name: 'app_admin_gift_card_withdrawal_')]
#[IsGranted('ROLE_ADMIN')]
final class GiftCardWithdrawalAdminController extends AbstractController
{
    #[Route('', name: 'index', methods: ['GET'])]
    public function index(Request $request, Connection $db, StripeConfiguration $stripe): Response
    {
        $mode = $stripe->mode->value;
        $count = (int) $db->fetchOne(
            'SELECT COUNT(*) FROM gift_card_withdrawal WHERE mode = ?',
            [$mode],
        );

        $lastPage = max(1, (int) ceil($count / 30));
        $page = min($lastPage, max(1, $request->query->getInt('page', 1)));

        $rows = $db->fetchAllAssociative(
            'SELECT * FROM gift_card_withdrawal WHERE mode = ?
             ORDER BY (processed_at IS NULL) DESC, received_at DESC, id DESC
             LIMIT 30 OFFSET ?',
            [$mode, ($page - 1) * 30],
            [ParameterType::STRING, ParameterType::INTEGER],
        );

        return $this->render('admin/gift_card/withdrawals.html.twig', [
            'withdrawals' => $rows,
            'page' => $page,
            'lastPage' => $lastPage,
        ], new Response(headers: ['Cache-Control' => 'no-store']));
    }

    #[Route('/{id}/traiter', name: 'process', requirements: ['id' => '[a-f0-9]{32}'], methods: ['POST'])]
    public function process(
        string $id,
        Request $request,
        Connection $db,
        StripeConfiguration $stripe,
    ): Response {
        if (!$this->isCsrfTokenValid(
            'process_withdrawal_'.$id,
            $request->request->getString('_token'),
        )) {
            return new Response(
                'Jeton CSRF invalide.',
                Response::HTTP_FORBIDDEN,
                ['Cache-Control' => 'no-store'],
            );
        }

        $note = trim($request->request->getString('note'));

        if ($note === '' || mb_strlen($note) > 1000) {
            $this->addFlash('error', 'Indiquez le traitement effectué.');
        } else {
            $updated = $db->executeStatement(
                'UPDATE gift_card_withdrawal
                 SET processed_at = CURRENT_TIMESTAMP,
                     processed_by = ?, processing_note = ?
                 WHERE id = ? AND mode = ? AND processed_at IS NULL',
                [$this->getUser()->getUserIdentifier(), $note, $id, $stripe->mode->value],
            );

            $this->addFlash(
                $updated === 1 ? 'success' : 'info',
                $updated === 1
                    ? 'Traitement enregistré.'
                    : 'Déclaration introuvable ou déjà traitée.',
            );
        }

        return $this->redirectToRoute(
            'app_admin_gift_card_withdrawal_index',
            status: Response::HTTP_SEE_OTHER,
        );
    }
}
