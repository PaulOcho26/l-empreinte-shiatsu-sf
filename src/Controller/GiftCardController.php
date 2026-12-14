<?php

namespace App\Controller;

use App\Entity\GiftCard;
use App\Entity\User;
use App\Enum\GiftCardPaymentStatus;
use App\Form\GiftCardType;
use App\Repository\PaymentRepository;
use App\Service\GiftCard\GiftCardService;
use App\Service\GiftCard\Stripe\GiftCardCheckout;
use App\Service\GiftCard\Stripe\StripeWebhookIngress;
use App\Service\GiftCard\Stripe\StripeConfiguration;
use Stripe\Exception\ApiErrorException;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Form\FormError;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

final class GiftCardController extends AbstractController
{
    public function __construct(
        private readonly StripeConfiguration $stripe,
        #[\Symfony\Component\DependencyInjection\Attribute\Autowire('%env(default::GIFT_CARD_LIVE_TERMS_FILE)%')]
        private readonly ?string $liveTermsFile = null,
        #[\Symfony\Component\DependencyInjection\Attribute\Autowire('%env(default::GIFT_CARD_LIVE_LEGAL_DIR)%')]
        private readonly ?string $liveLegalDir = null,
        #[\Symfony\Component\DependencyInjection\Attribute\Autowire('%env(int:GIFT_CARD_VALIDITY_MONTHS)%')]
        private readonly int $validityMonths = 6,
    )
    {
    }

    #[Route('/cartes-cadeaux', name: 'app_gift_card_new', methods: ['GET', 'POST'])]
    public function new(Request $request, GiftCardService $giftCards, GiftCardCheckout $checkout): Response
    {
        $card = new GiftCard();
        $user = $this->getUser();

        if ($user instanceof User) {
            $card->setPurchaser($user);
            $card->setPurchaserName(trim($user->getFirstName().' '.$user->getLastName()));
            $card->setPurchaserEmail($user->getEmail());
        }

        $live = $this->stripe->mode->value === 'live';
        $terms = $this->readLegalDocument('cgv');

        if ($live && (
            !$this->stripe->acceptsNewPurchases()
            || $terms === false
            || $this->readLegalDocument('mentions-legales') === false
            || $this->readLegalDocument('confidentialite') === false
        )) {
            return $this->render('gift_card/new.html.twig', [
                'form' => null,
                'terms' => '',
                'stripeMode' => $this->stripe->mode,
                'acceptsNewPurchases' => false,
            ], new Response(status: $request->isMethod('POST') ? 503 : 200));
        }
        if ($terms === false || trim($terms) === '') {
            throw new \RuntimeException('Les conditions de vente sont indisponibles.');
        }
        $termsVersion = hash('sha256', $terms);

        $form = $this->createForm(GiftCardType::class, $card, [
            'terms_version' => $termsVersion,
            'request_key' => $request->isMethod('GET') ? bin2hex(random_bytes(16)) : null,
        ]);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            try {
                $key = (string) $form->get('requestKey')->getData();
                $giftCards->registerPendingPurchase($card, $key, $terms);
                $url = $checkout->start($key);

                return $url === null
                    ? $this->redirectToRoute('app_gift_card_checkout_return', ['key' => $key], Response::HTTP_SEE_OTHER)
                    : $this->redirect($url, Response::HTTP_SEE_OTHER);
            } catch (\DomainException $exception) {
                $form->addError(new FormError($exception->getMessage()));
            } catch (ApiErrorException|\LogicException) {
                $form->addError(new FormError('Le paiement est indisponible. Vous pouvez réessayer avec ce formulaire.'));
            }
        }

        return $this->render('gift_card/new.html.twig', [
            'form' => $form,
            'terms' => $terms,
            'stripeMode' => $this->stripe->mode,
            'acceptsNewPurchases' => $this->stripe->acceptsNewPurchases(),
            'validityMonths' => $this->validityMonths,
        ]);
    }

    #[Route(
        '/cartes-cadeaux/{document}',
        name: 'app_gift_card_legal',
        requirements: ['document' => 'cgv|mentions-legales|confidentialite'],
        methods: ['GET', 'HEAD'],
    )]
    public function legal(string $document, Request $request): Response
    {
        $title = match ($document) {
            'cgv' => 'Conditions générales de vente',
            'mentions-legales' => 'Mentions légales',
            'confidentialite' => 'Notice de confidentialité',
        };

        $content = $this->readLegalDocument($document);

        $headers = ['Cache-Control' => 'no-store'];

        if ($this->stripe->mode->value !== 'live') {
            $headers['X-Robots-Tag'] = 'noindex, nofollow';
        }

        if ($content !== false && $request->query->getString('telecharger') === '1') {
            $headers['Content-Type'] = 'text/plain; charset=UTF-8';
            $headers['Content-Disposition'] = 'attachment; filename="'.$document.'.txt"';

            return new Response($content, Response::HTTP_OK, $headers);
        }

        return $this->render('gift_card/legal.html.twig', [
            'document' => $document,
            'documentTitle' => $title,
            'content' => $content,
        ], new Response(
            status: $content === false ? Response::HTTP_SERVICE_UNAVAILABLE : Response::HTTP_OK,
            headers: $headers,
        ));
    }

    private function readLegalDocument(string $document): string|false
    {
        $live = $this->stripe->mode->value === 'live';

        $filename = match ($document) {
            'cgv' => $live ? 'cgv-publiees.txt' : 'cgv-projet.txt',
            'mentions-legales' => $live
                ? 'mentions-legales-publiees.txt'
                : 'mentions-legales-projet.txt',
            'confidentialite' => $live
                ? 'confidentialite-publiee.txt'
                : 'confidentialite-projet.txt',
        };

        $directory = $live && $this->liveLegalDir
            ? $this->liveLegalDir
            : $this->getParameter('kernel.project_dir').'/docs/cartes-cadeaux';

        $file = rtrim($directory, '/').'/'.$filename;

        if ($live && $document === 'cgv' && $this->liveTermsFile) {
            $file = $this->liveTermsFile;
        }

        $content = is_readable($file) ? file_get_contents($file) : false;

        if ($content === false || trim($content) === '') {
            return false;
        }

        if ($live && str_contains($content, 'NON PUBLIABLE EN L')) {
            return false;
        }

        return $content;
    }

    #[Route('/cartes-cadeaux/{key}/retour', name: 'app_gift_card_checkout_return', requirements: ['key' => '[a-f0-9]{32}'], methods: ['GET'])]
    public function checkoutReturn(string $key, Request $request, PaymentRepository $payments): Response
    {
        $payment = $payments->findOneBy(['giftCardRequestKey' => $key, 'stripeMode' => $this->stripe->mode]);
        if ($payment === null) {
            throw $this->createNotFoundException();
        }

        $status = $payment->getGiftCardPaymentStatus();

        return $this->render('gift_card/checkout_return.html.twig', [
            'key' => $key,
            'status' => $status,
            'stripeMode' => $this->stripe->mode,
            'canCancel' => $status === GiftCardPaymentStatus::PENDING
                && $payment->getStripeCheckoutSessionId() !== null
                && $request->query->get('annulation') === '1',
        ], new Response(headers: ['Cache-Control' => 'no-store', 'Referrer-Policy' => 'no-referrer']));
    }

    #[Route('/cartes-cadeaux/{key}/annuler', name: 'app_gift_card_checkout_cancel', requirements: ['key' => '[a-f0-9]{32}'], methods: ['POST'])]
    public function checkoutCancel(string $key, Request $request, GiftCardCheckout $checkout): Response
    {
        if (!$this->isCsrfTokenValid('cancel_gift_card_'.$key, $request->request->getString('_token'))) {
            throw $this->createAccessDeniedException('Jeton CSRF invalide.');
        }

        try {
            $checkout->cancel($key);
        } catch (ApiErrorException|\LogicException) {
            $this->addFlash('error', 'L’annulation est indisponible. Vérifiez l’état du paiement avant de réessayer.');
        }

        return $this->redirectToRoute('app_gift_card_checkout_return', ['key' => $key, 'annulation' => 1], Response::HTTP_SEE_OTHER);
    }

    #[Route('/webhooks/stripe/cartes-cadeaux', name: 'app_gift_card_stripe_webhook', methods: ['POST'])]
    public function stripeWebhook(Request $request, StripeWebhookIngress $ingress): Response
    {
        try {
            $ingress->receive($request->getContent(), $request->headers->get('Stripe-Signature', ''));
        } catch (\InvalidArgumentException) {
            return new Response('', Response::HTTP_BAD_REQUEST);
        } catch (\Throwable) {
            return new Response('', Response::HTTP_SERVICE_UNAVAILABLE);
        }

        return new Response('', Response::HTTP_NO_CONTENT);
    }
}
