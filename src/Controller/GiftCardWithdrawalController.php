<?php

namespace App\Controller;

use App\Service\GiftCard\GiftCardWithdrawalService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Form\Extension\Core\Type\EmailType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\Validator\Constraints as Assert;

final class GiftCardWithdrawalController extends AbstractController
{
    public function __construct(
        #[Autowire(service: 'limiter.gift_card_withdrawal_ip')]
        private readonly RateLimiterFactory $ipLimiter,
        #[Autowire(service: 'limiter.gift_card_withdrawal_email')]
        private readonly RateLimiterFactory $emailLimiter,
    ) {
    }

    #[Route('/cartes-cadeaux/retractation', name: 'app_gift_card_withdrawal', methods: ['GET', 'POST'])]
    public function withdrawal(Request $request, GiftCardWithdrawalService $service): Response
    {
        $session = $request->getSession();

        if ($request->isMethod('POST') && $request->request->getString('step') === 'confirm') {
            $draft = $session->get('gift_card_withdrawal');

            if (!is_array($draft) || !$this->isCsrfTokenValid(
                'withdrawal_'.$draft['id'],
                $request->request->getString('_token'),
            )) {
                return new Response(
                    'Confirmation invalide.',
                    Response::HTTP_FORBIDDEN,
                    ['Cache-Control' => 'no-store'],
                );
            }

            $ip = $request->getClientIp() ?? 'unknown';
            $email = mb_strtolower(trim($draft['email']));

            $limits = [
                [$this->ipLimiter, $ip],
                [$this->emailLimiter, hash('sha256', $ip.'|'.$email)],
            ];

            foreach ($limits as [$factory, $key]) {
                $limit = $factory->create($key)->consume(1);

                if (!$limit->isAccepted()) {
                    $response = $this->page('gift_card/withdrawal_limited.html.twig', [], 429);
                    $response->headers->set(
                        'Retry-After',
                        (string) max(1, $limit->getRetryAfter()->getTimestamp() - time()),
                    );

                    return $response;
                }
            }

            $service->record(
                $draft['id'],
                $draft['name'],
                $draft['email'],
                $draft['reference'],
            );

            $session->remove('gift_card_withdrawal');
            $session->set('withdrawal_received', $draft['id']);

            return $this->redirectToRoute(
                'app_gift_card_withdrawal',
                ['recue' => 1],
                Response::HTTP_SEE_OTHER,
            );
        }

        if ($request->isMethod('GET') && $request->query->get('recue') === '1') {
            $reference = $session->get('withdrawal_received');

            if ($reference !== null) {
                return $this->page('gift_card/withdrawal_received.html.twig', [
                    'reference' => $reference,
                ]);
            }
        }

        $form = $this->createFormBuilder()
            ->add('name', TextType::class, [
                'label' => 'Votre nom et prénom',
                'constraints' => [new Assert\NotBlank(), new Assert\Length(max: 120)],
            ])
            ->add('email', EmailType::class, [
                'label' => 'Votre adresse e-mail',
                'constraints' => [new Assert\NotBlank(), new Assert\Email(), new Assert\Length(max: 254)],
            ])
            ->add('reference', TextType::class, [
                'label' => 'Référence ou identification de votre achat',
                'constraints' => [new Assert\NotBlank(), new Assert\Length(max: 500)],
            ])
            ->getForm();

        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $draft = $form->getData();
            $draft['id'] = bin2hex(random_bytes(16));
            $session->set('gift_card_withdrawal', $draft);

            return $this->page('gift_card/withdrawal_confirm.html.twig', [
                'draft' => $draft,
            ]);
        }

        return $this->page('gift_card/withdrawal.html.twig', [
            'form' => $form->createView(),
        ], $form->isSubmitted() ? 422 : 200);
    }

    private function page(string $template, array $data, int $status = 200): Response
    {
        return $this->render($template, $data, new Response(
            status: $status,
            headers: [
                'Cache-Control' => 'no-store',
                'Referrer-Policy' => 'no-referrer',
                'X-Robots-Tag' => 'noindex, nofollow',
            ],
        ));
    }
}
