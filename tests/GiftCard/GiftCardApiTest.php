<?php

namespace App\Tests\GiftCard;

use App\Repository\GiftCardRepository;
use App\Repository\PaymentRepository;
use App\Entity\GiftCard;
use App\Enum\GiftCardConsumptionResult;
use App\Enum\GiftCardStatus;
use App\Service\GiftCard\GiftCardService;
use App\Service\GiftCard\Stripe\StripeConfiguration;
use App\Service\GiftCard\Stripe\RefundClient;
use App\Service\GiftCard\Stripe\CheckoutClient;
use App\Enum\StripeMode;
use App\Entity\GiftCardOperation;
use App\Service\GiftCard\Stripe\GiftCardRefundService;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\EntityRepository;
use Symfony\Component\Validator\Validation;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

final class GiftCardApiTest extends WebTestCase
{
    private const API_TOKEN = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';

    private array $previousEnvironment = [];

    protected function setUp(): void
    {
        parent::setUp();

        $values = [
            'WORDPRESS_GIFT_CARD_API_TOKEN' => self::API_TOKEN,
            'WORDPRESS_GIFT_CARD_RETURN_BASE_URL' => 'https://wordpress.example.test',
        ];

        foreach ($values as $name => $value) {
            $this->previousEnvironment[$name] = [
                'env' => $_ENV[$name] ?? null,
                'server' => $_SERVER[$name] ?? null,
                'getenv' => getenv($name),
            ];

            $_ENV[$name] = $value;
            $_SERVER[$name] = $value;
            putenv($name.'='.$value);
        }
    }

    protected function tearDown(): void
    {
        self::ensureKernelShutdown();

        foreach ($this->previousEnvironment as $name => $previous) {
            if ($previous['env'] === null) {
                unset($_ENV[$name]);
            } else {
                $_ENV[$name] = $previous['env'];
            }

            if ($previous['server'] === null) {
                unset($_SERVER[$name]);
            } else {
                $_SERVER[$name] = $previous['server'];
            }

            if ($previous['getenv'] === false) {
                putenv($name);
            } else {
                putenv($name.'='.$previous['getenv']);
            }
        }

        parent::tearDown();
    }

    public function testBearerAuthenticationAndLegalTermsEndpoint(): void
    {
        $client = self::createClient();
        $client->disableReboot();
        $ip = $this->testIp();

        $client->request('GET', '/api/v1/gift-cards/terms', server: [
            'REMOTE_ADDR' => $ip,
        ]);
        self::assertResponseStatusCodeSame(401);

        $client->request('GET', '/api/v1/gift-cards/terms', server: [
            'REMOTE_ADDR' => $ip,
            'HTTP_AUTHORIZATION' => 'Bearer '.str_repeat('b', 64),
        ]);
        self::assertResponseStatusCodeSame(401);

        $client->request('GET', '/api/v1/gift-cards/terms', server: $this->server($ip));
        self::assertResponseIsSuccessful();

        $data = json_decode(
            $client->getResponse()->getContent(),
            true,
            512,
            JSON_THROW_ON_ERROR
        );

        self::assertIsArray($data);
        self::assertNotEmpty($data['terms'] ?? null);
        self::assertSame(
            hash('sha256', $data['terms']),
            $data['termsVersion'] ?? null
        );
    }

    public function testCheckoutRejectsMissingConsentAndObsoleteTerms(): void
    {
        $client = self::createClient();
        $client->disableReboot();

        $payments = $this->createMock(PaymentRepository::class);
        $payments->expects(self::never())->method('reserveGiftCardPurchase');
        self::getContainer()->set(PaymentRepository::class, $payments);

        $ip = $this->testIp();
        $payload = [
            'amount' => '50.00',
            'purchaserName' => 'Camille',
            'purchaserEmail' => 'camille@example.test',
            'recipientName' => 'Éléonore',
            'message' => '',
            'termsVersion' => str_repeat('0', 64),
            'requestKey' => '1234567890abcdef1234567890abcdef',
        ];

        // Le consentement doit être explicite.
        $client->request(
            'POST',
            '/api/v1/gift-cards/checkout',
            server: $this->server($ip, true),
            content: json_encode($payload, JSON_THROW_ON_ERROR)
        );
        self::assertResponseStatusCodeSame(422);

        // Une ancienne version des CGV doit être refusée.
        $payload['termsAccepted'] = true;

        $client->request(
            'POST',
            '/api/v1/gift-cards/checkout',
            server: $this->server($ip, true),
            content: json_encode($payload, JSON_THROW_ON_ERROR)
        );
        self::assertResponseStatusCodeSame(409);
    }

    public function testUnknownPurchaseAndCardAreNotExposed(): void
    {
        $client = self::createClient();
        $client->disableReboot();

        $container = self::getContainer();
        $mode = $container->get(StripeConfiguration::class)->mode;

        $key = '1234567890abcdef1234567890abcdef';
        $code = str_repeat('A', 32);

        $payments = $this->createMock(PaymentRepository::class);
        $payments->expects(self::once())
            ->method('findOneBy')
            ->with([
                'giftCardRequestKey' => $key,
                'stripeMode' => $mode,
            ])
            ->willReturn(null);

        $cards = $this->createMock(GiftCardRepository::class);
        $cards->expects(self::once())
            ->method('findForMode')
            ->with($mode, $code)
            ->willReturn(null);

        $container->set(PaymentRepository::class, $payments);
        $container->set(GiftCardRepository::class, $cards);

        $ip = $this->testIp();

        $client->request(
            'GET',
            '/api/v1/gift-cards/purchases/'.$key,
            server: $this->server($ip)
        );
        self::assertResponseStatusCodeSame(404);

        $client->request(
            'POST',
            '/api/v1/gift-cards/cards/lookup',
            server: $this->server($ip, true),
            content: json_encode(['code' => $code], JSON_THROW_ON_ERROR)
        );
        self::assertResponseStatusCodeSame(404);
    }


    public function testValidCheckoutUsesTheConfiguredWordPressReturnUrl(): void
    {
        $client = self::createClient();
        $client->disableReboot();
        $container = self::getContainer();

        $key = '1234567890abcdef1234567890abcdef';
        $payment = GiftCardCheckoutTest::purchase();
        (new \ReflectionProperty($payment, 'giftCardRequestKey'))->setValue($payment, $key);

        $payments = $this->createMock(PaymentRepository::class);
        $payments->expects(self::once())
            ->method('reserveGiftCardPurchase')
            ->willReturn(true);

        $payments->method('withLockedGiftCardPurchase')
            ->willReturnCallback(
                static function (string $receivedKey, StripeMode $mode, callable $callback) use ($payment, $key) {
                    if ($receivedKey !== $key || $payment->getStripeMode() !== $mode) {
                        return null;
                    }

                    return $callback($payment);
                }
            );

        $container->set(PaymentRepository::class, $payments);

        $stripe = $this->createMockForIntersectionOfInterfaces([
            CheckoutClient::class,
            RefundClient::class,
        ]);

        $session = GiftCardCheckoutTest::session('open', 'unpaid');
        $session['metadata']['gift_card_purchase'] = $key;

        $expectedReturnUrl = 'https://wordpress.example.test/cartes-cadeaux/'.$key.'/retour';

        $stripe->expects(self::once())
            ->method('create')
            ->with(
                self::callback(static function (array $parameters) use ($expectedReturnUrl): bool {
                    self::assertSame($expectedReturnUrl, $parameters['success_url']);
                    self::assertSame($expectedReturnUrl.'?annulation=1', $parameters['cancel_url']);

                    return true;
                }),
                self::anything()
            )
            ->willReturn($session);

        $container->set(CheckoutClient::class, $stripe);

        $ip = $this->testIp();

        $client->request(
            'GET',
            '/api/v1/gift-cards/terms',
            server: $this->server($ip)
        );
        self::assertResponseIsSuccessful();

        $termsData = json_decode(
            $client->getResponse()->getContent(),
            true,
            512,
            JSON_THROW_ON_ERROR
        );

        $payload = [
            'amount' => '85.50',
            'purchaserName' => 'Camille',
            'purchaserEmail' => 'camille@example.com',
            'recipientName' => 'Éléonore',
            'message' => '',
            'termsAccepted' => true,
            'termsVersion' => $termsData['termsVersion'],
            'requestKey' => $key,
        ];

        $client->request(
            'POST',
            '/api/v1/gift-cards/checkout',
            server: $this->server($ip, true),
            content: json_encode($payload, JSON_THROW_ON_ERROR)
        );

        self::assertResponseIsSuccessful();

        $response = json_decode(
            $client->getResponse()->getContent(),
            true,
            512,
            JSON_THROW_ON_ERROR
        );

        self::assertSame($key, $response['requestKey']);
        self::assertSame(GiftCardCheckoutTest::URL, $response['checkoutUrl']);
    }



    public function testDebitEndpointAcceptsDebitAndRecognizesReplay(): void
    {
        $client = self::createClient();
        $client->disableReboot();

        $container = self::getContainer();
        $mode = $container->get(StripeConfiguration::class)->mode;

        $code = strtoupper(bin2hex(random_bytes(16)));
        $requestKey = bin2hex(random_bytes(16));
        $ip = $this->testIp();

        $card = new GiftCard();
        $card->setAmount('85.00');
        $card->setRecipientName('Éléonore');
        $card->setCode($code);
        $card->setCreatedAt(new \DateTimeImmutable());
        $card->setExpiresAt(new \DateTimeImmutable('+6 months'));
        $card->setRemainingAmountCents(8500);
        $card->setPurchaserName('Camille');
        $card->setPurchaserEmail('camille@example.test');
        $card->setStatus(GiftCardStatus::AVAILABLE);

        $operations = $this->createMock(EntityRepository::class);
        $recordedOperation = null;

        $operations->expects(self::exactly(2))
            ->method('findOneBy')
            ->with(['card' => $card, 'requestKey' => $requestKey])
            ->willReturnCallback(
                static function (array $criteria) use (&$recordedOperation): ?GiftCardOperation {
                    return $recordedOperation;
                }
            );

        $entityManager = $this->createMock(EntityManagerInterface::class);
        $entityManager->expects(self::exactly(2))
            ->method('refresh')
            ->with($card, LockMode::PESSIMISTIC_WRITE);

        $entityManager->expects(self::exactly(2))
            ->method('getRepository')
            ->with(GiftCardOperation::class)
            ->willReturn($operations);

        $entityManager->expects(self::exactly(2))
            ->method('wrapInTransaction')
            ->willReturnCallback(
                static fn (callable $transaction) => $transaction()
            );

        $entityManager->expects(self::once())
            ->method('persist')
            ->with(self::isInstanceOf(GiftCardOperation::class))
            ->willReturnCallback(
                static function (GiftCardOperation $operation) use (&$recordedOperation): void {
                    $recordedOperation = $operation;
                }
            );

        $payments = $this->createMock(PaymentRepository::class);
        $payments->expects(self::exactly(2))
            ->method('findOneBy')
            ->with(['giftCard' => $card])
            ->willReturn(null);

        $configuration = GiftCardCheckoutTest::configuration();

        $refunds = new GiftCardRefundService(
            $entityManager,
            $payments,
            $this->createStub(RefundClient::class),
            $configuration
        );

        $realGiftCardService = new GiftCardService(
            $entityManager,
            Validation::createValidatorBuilder()
                ->enableAttributeMapping()
                ->getValidator(),
            $payments,
            50,
            100_000,
            $configuration,
            $refunds
        );

        $container->set(GiftCardService::class, $realGiftCardService);

        $cards = $this->createMock(GiftCardRepository::class);
        $cards->expects(self::exactly(2))
            ->method('findForMode')
            ->with($mode, $code)
            ->willReturn($card);

        $container->set(GiftCardRepository::class, $cards);

        $payload = [
            'code' => $code,
            'amountCents' => 2500,
            'expectedBalanceCents' => 8500,
            'requestKey' => $requestKey,
        ];

        foreach (['debited', 'already_recorded'] as $expectedResult) {
            $client->request(
                'POST',
                '/api/v1/gift-cards/cards/debits',
                server: $this->server($ip, true),
                content: json_encode($payload, JSON_THROW_ON_ERROR)
            );

            self::assertResponseIsSuccessful();

            $response = json_decode(
                $client->getResponse()->getContent(),
                true,
                512,
                JSON_THROW_ON_ERROR
            );

            self::assertSame($expectedResult, $response['result']);
            self::assertSame(8500, $response['card']['amountCents']);
            self::assertSame(6000, $response['card']['remainingAmountCents']);
            self::assertSame('AVAILABLE', $response['card']['status']);
        }
    }

    private function server(string $ip, bool $json = false): array
    {
        $server = [
            'REMOTE_ADDR' => $ip,
            'HTTP_AUTHORIZATION' => 'Bearer '.self::API_TOKEN,
        ];

        if ($json) {
            $server['CONTENT_TYPE'] = 'application/json';
        }

        return $server;
    }

    private function testIp(): string
    {
        return '2001:db8:'.implode(':', str_split(bin2hex(random_bytes(12)), 4));
    }
}
