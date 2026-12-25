<?php

namespace App\Controller\Api;

use App\Entity\GiftCard;
use App\Enum\GiftCardConsumptionResult;
use App\Enum\GiftCardPaymentStatus;
use App\Repository\GiftCardRepository;
use App\Repository\PaymentRepository;
use App\Service\GiftCard\GiftCardLegalTermsProvider;
use App\Service\GiftCard\GiftCardService;
use App\Service\GiftCard\Stripe\GiftCardCheckout;
use App\Service\GiftCard\Stripe\StripeConfiguration;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\Routing\Attribute\Route;

#[Route('/api/v1/gift-cards', name: 'api_v1_gift_card_')]
final class GiftCardApiController
{
    public function __construct(
        private readonly GiftCardLegalTermsProvider $legalTerms,
        private readonly GiftCardService $giftCards,
        private readonly GiftCardCheckout $checkout,
        private readonly StripeConfiguration $stripe,
        private readonly PaymentRepository $payments,
        private readonly GiftCardRepository $cards,
        #[Autowire(service: 'limiter.gift_card_api_ip')]
        private readonly RateLimiterFactory $apiIpLimiter,
        #[Autowire(service: 'limiter.gift_card_api_checkout')]
        private readonly RateLimiterFactory $checkoutLimiter,
        #[Autowire(service: 'limiter.gift_card_api_debit')]
        private readonly RateLimiterFactory $debitLimiter,
        #[\SensitiveParameter]
        #[Autowire('%env(default::WORDPRESS_GIFT_CARD_API_TOKEN)%')]
        private readonly ?string $apiToken = null,
        #[Autowire('%env(default::WORDPRESS_GIFT_CARD_RETURN_BASE_URL)%')]
        private readonly ?string $wordpressReturnBaseUrl = null,
    ) {
    }

    #[Route('/terms', name: 'terms', methods: ['GET'])]
    public function terms(Request $request): JsonResponse
    {
        if (($error = $this->authorize($request)) !== null) {
            return $error;
        }

        $terms = $this->legalTerms->read('cgv');
        if ($terms === false) {
            return new JsonResponse(['error' => 'legal_terms_unavailable'], 503);
        }

        return new JsonResponse([
            'terms' => $terms,
            'termsVersion' => hash('sha256', $terms),
        ]);
    }

    #[Route('/checkout', name: 'checkout', methods: ['POST'])]
    public function checkout(Request $request): JsonResponse
    {
        if (($error = $this->authorize($request)) !== null) {
            return $error;
        }
        if (!is_string($this->wordpressReturnBaseUrl)
            || trim($this->wordpressReturnBaseUrl) === '') {
            return new JsonResponse(['error' => 'wordpress_return_url_not_configured'], 503);
        }

        if (!$this->stripe->acceptsNewPurchases()) {
            return new JsonResponse(['error' => 'purchases_temporarily_unavailable'], 503);
        }

        try {
            $data = $request->toArray();
        } catch (\Throwable) {
            return new JsonResponse(['error' => 'invalid_json'], 400);
        }

        foreach ([
            'amount',
            'purchaserName',
            'purchaserEmail',
            'recipientName',
            'termsVersion',
            'requestKey',
        ] as $field) {
            if (!isset($data[$field])
                || !is_string($data[$field])
                || trim($data[$field]) === '') {
                return new JsonResponse([
                    'error' => 'missing_or_invalid_field',
                    'field' => $field,
                ], 400);
            }
        }

        if (($data['termsAccepted'] ?? null) !== true) {
            return new JsonResponse(['error' => 'terms_acceptance_required'], 422);
        }

        if (!preg_match('/\A[a-f0-9]{32}\z/', $data['requestKey'])) {
            return new JsonResponse(['error' => 'invalid_request_key'], 400);
        }

        $terms = $this->legalTerms->read('cgv');
        if ($terms === false
            || ($this->stripe->mode->isLive()
                && (
                    $this->legalTerms->read('mentions-legales') === false
                    || $this->legalTerms->read('confidentialite') === false
                ))) {
            return new JsonResponse(['error' => 'legal_documents_unavailable'], 503);
        }

        if (!hash_equals(hash('sha256', $terms), $data['termsVersion'])) {
            return new JsonResponse(['error' => 'terms_version_mismatch'], 409);
        }

        $checkoutLimitKey = hash('sha256', strtolower(trim($data['purchaserEmail'])));
        if (($error = $this->limitForKey($checkoutLimitKey, $this->checkoutLimiter)) !== null) {
            return $error;
        }

        $message = $data['message'] ?? null;
        if ($message !== null && !is_string($message)) {
            return new JsonResponse(['error' => 'invalid_message'], 400);
        }
        $message = $message === null || trim($message) === '' ? null : trim($message);

        $draft = new GiftCard();
        $draft->setAmount(trim($data['amount']));
        $draft->setPurchaserName(trim($data['purchaserName']));
        $draft->setPurchaserEmail(trim($data['purchaserEmail']));
        $draft->setRecipientName(trim($data['recipientName']));
        $draft->setMessage($message);

        try {
            // Le paiement est réservé par Symfony.
            // Le webhook Stripe reste seul responsable de la confirmation et de l'émission.
            $this->giftCards->registerPendingPurchase(
                $draft,
                $data['requestKey'],
                $terms
            );

            $checkoutUrl = $this->checkout->start(
                $data['requestKey'],
                $this->wordpressReturnBaseUrl
            );
        } catch (\DomainException|\InvalidArgumentException) {
            return new JsonResponse(['error' => 'purchase_rejected'], 422);
        } catch (\LogicException|\Stripe\Exception\ApiErrorException) {
            return new JsonResponse(['error' => 'checkout_not_configured'], 503);
        }

        if ($checkoutUrl === null) {
            // Le webhook peut avoir confirmé l'achat entre deux appels WordPress.
            // Dans ce cas, on renvoie son état réel au lieu d'annoncer un échec.
            $payment = $this->payments->findOneBy([
                'giftCardRequestKey' => $data['requestKey'],
                'stripeMode' => $this->stripe->mode,
            ]);

            if ($payment !== null) {
                $status = $payment->getGiftCardPaymentStatus();
                if ($status instanceof GiftCardPaymentStatus) {
                    $card = $payment->getGiftCard();

                    return new JsonResponse([
                        'requestKey' => $data['requestKey'],
                        'checkoutUrl' => null,
                        'status' => $status->value,
                        'card' => $card === null ? null : $this->cardData($card),
                    ]);
                }
            }

            return new JsonResponse(['error' => 'checkout_unavailable'], 409);
        }

        return new JsonResponse([
            'requestKey' => $data['requestKey'],
            'checkoutUrl' => $checkoutUrl,
        ]);
    }

    #[Route('/purchases/{requestKey}', name: 'purchase_status', methods: ['GET'])]
    public function purchaseStatus(Request $request, string $requestKey): JsonResponse
    {
        if (($error = $this->authorize($request)) !== null) {
            return $error;
        }

        if (!preg_match('/\A[a-f0-9]{32}\z/', $requestKey)) {
            return new JsonResponse(['error' => 'invalid_request_key'], 400);
        }

        $payment = $this->payments->findOneBy([
            'giftCardRequestKey' => $requestKey,
            'stripeMode' => $this->stripe->mode,
        ]);

        if ($payment === null) {
            return new JsonResponse(['error' => 'purchase_not_found'], 404);
        }

        $status = $payment->getGiftCardPaymentStatus();
        if (!$status instanceof GiftCardPaymentStatus) {
            return new JsonResponse(['error' => 'purchase_status_unavailable'], 409);
        }

        $card = $payment->getGiftCard();

        return new JsonResponse([
            'requestKey' => $requestKey,
            'status' => $status->value,
            'card' => $card === null ? null : $this->cardData($card),
        ]);
    }

    #[Route('/cards/lookup', name: 'card_lookup', methods: ['POST'])]
    public function cardLookup(Request $request): JsonResponse
    {
        if (($error = $this->authorize($request)) !== null) {
            return $error;
        }

        try {
            $data = $request->toArray();
        } catch (\Throwable) {
            return new JsonResponse(['error' => 'invalid_json'], 400);
        }

        if (!isset($data['code']) || !is_string($data['code'])) {
            return new JsonResponse(['error' => 'invalid_card_code'], 400);
        }

        $card = $this->findCard($data['code']);
        if ($card === null) {
            return new JsonResponse(['error' => 'card_not_found'], 404);
        }

        return new JsonResponse($this->cardData($card));
    }

    #[Route('/cards/debits', name: 'card_debit', methods: ['POST'])]
    public function cardDebit(Request $request): JsonResponse
    {
        if (($error = $this->authorize($request)) !== null) {
            return $error;
        }

        try {
            $data = $request->toArray();
        } catch (\Throwable) {
            return new JsonResponse(['error' => 'invalid_json'], 400);
        }

        if (!isset($data['code']) || !is_string($data['code'])) {
            return new JsonResponse(['error' => 'invalid_card_code'], 400);
        }

        foreach (['amountCents', 'expectedBalanceCents'] as $field) {
            if (!isset($data[$field]) || !is_int($data[$field])) {
                return new JsonResponse([
                    'error' => 'missing_or_invalid_field',
                    'field' => $field,
                ], 400);
            }
        }

        if (!isset($data['requestKey'])
            || !is_string($data['requestKey'])
            || !preg_match('/\A[a-f0-9]{32}\z/', $data['requestKey'])) {
            return new JsonResponse(['error' => 'invalid_request_key'], 400);
        }

        $card = $this->findCard($data['code']);
        if ($card === null) {
            return new JsonResponse(['error' => 'card_not_found'], 404);
        }

        $debitLimitKey = hash('sha256', strtoupper($data['code']));
        if (($error = $this->limitForKey($debitLimitKey, $this->debitLimiter)) !== null) {
            return $error;
        }

        $result = $this->giftCards->consume(
            $card,
            $data['amountCents'],
            $data['expectedBalanceCents'],
            $data['requestKey'],
            'wordpress'
        );

        $resultCode = match ($result) {
            GiftCardConsumptionResult::DEBITED => 'debited',
            GiftCardConsumptionResult::SETTLED => 'settled',
            GiftCardConsumptionResult::ALREADY_RECORDED => 'already_recorded',
            GiftCardConsumptionResult::STALE_FORM => 'stale_balance',
            GiftCardConsumptionResult::INSUFFICIENT_BALANCE => 'insufficient_balance',
            GiftCardConsumptionResult::UNAVAILABLE => 'unavailable',
        };

        $successful = in_array($result, [
            GiftCardConsumptionResult::DEBITED,
            GiftCardConsumptionResult::SETTLED,
            GiftCardConsumptionResult::ALREADY_RECORDED,
        ], true);

        return new JsonResponse([
            'result' => $resultCode,
            'card' => $this->cardData($card),
        ], $successful ? 200 : 409);
    }

    private function findCard(string $code): ?GiftCard
    {
        if (!preg_match('/\A[A-F0-9]{32}\z/i', $code)) {
            return null;
        }

        return $this->cards->findForMode($this->stripe->mode, strtoupper($code));
    }

    private function cardData(GiftCard $card): array
    {
        return [
            'code' => $card->getCode(),
            'amountCents' => $card->getAmountCents(),
            'remainingAmountCents' => $card->getRemainingAmountCents(),
            'status' => $card->getEffectiveStatus()->value,
            'expiresAt' => $card->getExpiresAt()?->format(\DateTimeInterface::ATOM),
        ];
    }

    private function authorize(Request $request): ?JsonResponse
    {
        if (($error = $this->limit($request, $this->apiIpLimiter)) !== null) {
            return $error;
        }

        if (!is_string($this->apiToken)
            || !preg_match('/\A[a-f0-9]{64}\z/i', $this->apiToken)) {
            return new JsonResponse(['error' => 'api_not_configured'], 503);
        }

        // WordPress franchit la protection Basic Auth de l'hébergement.
        // Son jeton applicatif est transmis dans un en-tête distinct.
        $providedToken = $request->headers->get('X-Gift-Card-Api-Token');

        // Compatibilité avec les clients Bearer existants.
        if (!is_string($providedToken) || $providedToken === '') {
            $authorization = $request->headers->get('Authorization');
            if (is_string($authorization)
                && preg_match('/\\ABearer\\s+(.+)\\z/i', $authorization, $matches) === 1) {
                $providedToken = $matches[1];
            }
        }

        if (!is_string($providedToken)
            || !hash_equals($this->apiToken, $providedToken)) {
            return new JsonResponse(
                ['error' => 'unauthorized'],
                401,
                ['WWW-Authenticate' => 'Bearer']
            );
        }

        return null;
    }

    private function limit(
        Request $request,
        RateLimiterFactory $limiter
    ): ?JsonResponse {
        return $this->limitForKey(
            $request->getClientIp() ?? 'unknown',
            $limiter
        );
    }

    private function limitForKey(
        string $key,
        RateLimiterFactory $limiter
    ): ?JsonResponse {
        $rateLimit = $limiter->create($key)->consume();

        if ($rateLimit->isAccepted()) {
            return null;
        }

        $retryAfter = $rateLimit->getRetryAfter();
        $seconds = $retryAfter === null
            ? 60
            : max(1, $retryAfter->getTimestamp() - time());

        return new JsonResponse(
            ['error' => 'rate_limit_exceeded'],
            429,
            ['Retry-After' => (string) $seconds]
        );
    }
}
