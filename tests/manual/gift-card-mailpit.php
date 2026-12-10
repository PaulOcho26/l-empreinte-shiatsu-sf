<?php

declare(strict_types=1);

use App\Entity\GiftCard;
use App\Entity\GiftCardDelivery;
use App\Entity\Payment;
use App\Enum\GiftCardDeliveryStatus;
use App\Enum\GiftCardPaymentStatus;
use App\Kernel;
use App\Enum\StripeMode;
use App\Message\DeliverGiftCard;
use App\Service\GiftCard\Stripe\RefundClient;
use App\Repository\PaymentRepository;
use App\Service\GiftCard\GiftCardDeliveryService;
use App\Service\GiftCard\GiftCardService;
use App\Service\GiftCard\Stripe\CheckoutClient;
use App\Service\GiftCard\Stripe\GiftCardCheckout;
use App\Service\GiftCard\Stripe\StripeWebhookIngress;
use App\Service\GiftCard\Stripe\StripeWebhookHandler;
use App\Message\ProcessStripeWebhook;
use App\Service\GiftCard\Stripe\StripeCheckoutClient;
use App\Service\GiftCard\Stripe\StripeConfiguration;
use Symfony\Component\Dotenv\Dotenv;

if (PHP_SAPI !== 'cli' || getenv('APP_ENV') !== 'test' || getenv('TEST_TOKEN') !== 'giftcardmailpit'
    || getenv('MAILER_DSN') !== 'smtp://127.0.0.1:1025') {
    http_response_code(404);
    exit(1);
}

$action = $argv[1] ?? '';
$key = $argv[2] ?? '';
if (($action !== 'simulate' || $argc !== 2)
    && ($action !== 'inspect' || $argc !== 3 || !preg_match('/\A[a-f0-9]{32}\z/', $key))) {
    fwrite(STDERR, "Usage : php tests/manual/gift-card-mailpit.php simulate | inspect <clé>\n");
    exit(1);
}

$root = dirname(__DIR__, 2);
require $root.'/vendor/autoload.php';
(new Dotenv())->bootEnv($root.'/.env');
$kernel = new Kernel('test', false);
$kernel->boot();
$container = $kernel->getContainer()->get('test.service_container');
if ($container->get(StripeConfiguration::class)->mode !== StripeMode::TEST) {
    throw new RuntimeException('Le mode Stripe test est obligatoire pour ce scénario.');
}
$em = $container->get('doctrine')->getManager();
$db = $em->getConnection();
$host = $db->getParams()['host'] ?? 'localhost';
if (!in_array($host, ['localhost', '127.0.0.1', '::1'], true) && !str_starts_with($host, '/')) {
    throw new RuntimeException('Une connexion PostgreSQL locale est obligatoire.');
}
$database = $db->fetchOne('SELECT current_database()');
if (!str_ends_with((string) $database, '_testgiftcardmailpit')) {
    throw new RuntimeException('La base dédiée au test Mailpit est obligatoire.');
}

$payments = $container->get(PaymentRepository::class);
if ($action === 'inspect') {
    $payment = $payments->findOneBy(['giftCardRequestKey' => $key]);
    if (!$payment instanceof Payment || $payment->getStripeCheckoutSessionId() !== 'cs_test_mailpit'.$key) {
        throw new RuntimeException('Aucun achat créé par ce scénario.');
    }
    $card = $payment->getGiftCard();
    $delivery = $card === null ? null : $em->find(GiftCardDelivery::class, ['card' => $card->getId()]);
    $contents = $delivery?->getPdf();
    printf("Base : %s\nPaiement : %s\nCarte : %s\nCode : %s\nDestinataire : %s\nGénération : %s\nEnvoi : %s\nPDF en base : %d octets\nSHA-256 : %s\n",
        $database,
        $payment->getGiftCardPaymentStatus()?->value,
        $card?->getId() ?? '—',
        $card?->getCode() ?? '—',
        $card?->getPurchaserEmail() ?? '—',
        $delivery?->getGenerationStatus()->value ?? '—',
        $delivery?->getSendStatus()->value ?? '—',
        strlen($contents ?? ''),
        $contents === null ? '—' : hash('sha256', $contents),
    );
    exit($payment->getGiftCardPaymentStatus() === GiftCardPaymentStatus::CONFIRMED
        && $delivery?->getGenerationStatus() === GiftCardDeliveryStatus::COMPLETED
        && $delivery->getSendStatus() === GiftCardDeliveryStatus::COMPLETED
        && str_starts_with($contents ?? '', '%PDF-') ? 0 : 2);
}

$key = bin2hex(random_bytes(16));
$email = 'giftcard-'.$key.'@example.test';
$draft = (new GiftCard())->setAmount('85,50')->setRecipientName('Éléonore D’Haÿ & Maëlys Noël')
    ->setMessage('Pour vous deux, un moment de douceur et de sérénité.');
$draft->setPurchaserName('Camille Démonstration');
$draft->setPurchaserEmail($email);
// The simulated Checkout session is filled once the real local reservation supplies its ID.

$session = [
    'id' => 'cs_test_mailpit'.$key,
    'object' => 'checkout.session',
    'mode' => 'payment',
    'livemode' => false,
    'currency' => 'eur',
    'amount_total' => 8550,
    'metadata' => ['gift_card_purchase' => $key],
    'status' => 'complete',
    'payment_status' => 'paid',
    'payment_intent' => [
        'id' => 'pi_mailpit'.$key,
        'status' => 'succeeded',
        'livemode' => false,
        'currency' => 'eur',
        'amount_received' => 8550,
        'metadata' => ['gift_card_purchase' => $key],
    ],
];

$signingSecret = 'whsec_'.bin2hex(random_bytes(32));
$client = new class($session, new StripeCheckoutClient(new StripeConfiguration('test', '', $signingSecret, ''))) implements CheckoutClient, RefundClient {
    public function __construct(private array $session, private readonly StripeCheckoutClient $verifier)
    {
    }

    public function bindPurchase(int $id): array
    {
        $this->session['client_reference_id'] = (string) $id;

        return $this->session;
    }

    public function findSessionForPaymentIntent(string $paymentIntent): ?string
    {
        return $this->session['id'];
    }

    public function listRefunds(string $paymentIntent): iterable
    {
        if ($paymentIntent !== $this->session['payment_intent']['id']) {
            throw new LogicException('PaymentIntent simulé inconnu.');
        }

        return [];
    }

    public function createRefund(string $paymentIntent, int $amountCents, string $attempt): array
    {
        throw new LogicException('Ce scénario ne traite aucun remboursement.');
    }

    public function retrieveRefund(string $id): array
    {
        throw new LogicException('Ce scénario ne traite aucun remboursement.');
    }

    public function retrievePaymentIntent(string $id): array
    {
        throw new LogicException('Ce scénario utilise le PaymentIntent de la session.');
    }

    public function create(array $parameters, string $idempotencyKey): array
    {
        return array_replace($this->session, [
            'status' => 'open', 'payment_status' => 'unpaid', 'payment_intent' => null,
            'url' => 'https://checkout.stripe.com/c/pay/'.$this->session['id'],
        ]);
    }

    public function retrieve(string $sessionId): array
    {
        if ($sessionId !== $this->session['id']) {
            throw new LogicException('Session simulée inconnue.');
        }

        return $this->session;
    }

    public function expire(string $sessionId): array
    {
        throw new LogicException('Ce scénario ne traite aucune annulation.');
    }

    public function verifyEvent(string $payload, string $signature): array
    {
        return $this->verifier->verifyEvent($payload, $signature);
    }
};

$container->set(CheckoutClient::class, $client);
$container->get(GiftCardService::class)->registerPendingPurchase($draft, $key, 'Conditions de vente de test.');
$payment = $payments->findOneBy(['giftCardRequestKey' => $key]);
if (!$payment instanceof Payment || $payment->getGiftCardPaymentStatus() !== GiftCardPaymentStatus::PENDING
    || $payment->getGiftCard() !== null) {
    throw new RuntimeException('L’achat doit être en attente sans carte avant la confirmation.');
}
$session = $client->bindPurchase($payment->getId());
$checkout = $container->get(GiftCardCheckout::class);
$checkout->start($key);
$payload = json_encode([
    'id' => 'evt_mailpit'.$key,
    'object' => 'event',
    'livemode' => false,
    'type' => 'checkout.session.completed',
    'data' => ['object' => $session],
], JSON_THROW_ON_ERROR);
$timestamp = time();
$signature = 't='.$timestamp.',v1='.hash_hmac('sha256', $timestamp.'.'.$payload, $signingSecret);
$ingress = $container->get(StripeWebhookIngress::class);
$ingress->receive($payload, $signature);
$ingress->receive($payload, $signature);
$events = $container->get('messenger.transport.stripe_webhooks');
foreach ($events->get() as $envelope) {
    $message = $envelope->getMessage();
    if (!$message instanceof ProcessStripeWebhook || $message->eventId !== 'evt_mailpit'.$key) {
        throw new RuntimeException('Utilisez une file Stripe de test vide.');
    }
    ($container->get(StripeWebhookHandler::class))($message);
    $events->ack($envelope);
}

// Use the same fake Stripe client for the handler and the actual local Mailpit transport.
$receiver = $container->get('messenger.transport.gift_cards');
foreach ($receiver->get() as $envelope) {
    $message = $envelope->getMessage();
    if (!$message instanceof DeliverGiftCard || $message->purchaseKey !== $key) {
        throw new RuntimeException('Utilisez une file de test Mailpit vide.');
    }
    ($container->get(GiftCardDeliveryService::class))($message);
    $receiver->ack($envelope);
}

printf("Base : %s\nAchat : %s\nDestinataire Mailpit : %s\n", $database, $key, $email);
