<?php

namespace App\Tests\GiftCard;

use App\Enum\StripeMode;
use App\Entity\GiftCard;
use App\Entity\GiftCardDelivery;
use App\Entity\GiftCardOperation;
use App\Entity\Payment;
use App\Enum\GiftCardDeliveryStatus as Status;
use App\Enum\GiftCardPaymentStatus;
use App\Enum\GiftCardStatus;
use App\Message\DeliverGiftCard;
use App\Repository\PaymentRepository;
use App\Service\GiftCard\GiftCardDeliveryService;
use App\Service\GiftCard\GiftCardPdf;
use App\Service\GiftCard\Stripe\GiftCardRefundService;
use App\Service\GiftCard\Stripe\RefundClient;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;
use Symfony\Bridge\Twig\Mime\TemplatedEmail;
use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\TransportInterface;
use Symfony\Component\Messenger\Envelope as MessengerEnvelope;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Process\Exception\ProcessFailedException;

final class GiftCardDeliveryTest extends TestCase
{
    public function testPdfFailureIsRecordedAndTheSameCardIsSentOnRetry(): void
    {
        [$payment, $card, $delivery] = $this->confirmedPurchase();
        $message = new DeliverGiftCard($payment->getGiftCardRequestKey());
        $transport = $this->createMock(TransportInterface::class);
        $transport->expects(self::once())->method('send')->willReturnCallback(
            static function (TemplatedEmail $email) use ($delivery): SentMessage {
                self::assertSame(Status::COMPLETED, $delivery->getGenerationStatus());
                self::assertSame('camille@example.test', $email->getTo()[0]->getAddress());
                self::assertSame('emails/gift_card.html.twig', $email->getHtmlTemplate());
                self::assertSame('Éléonore', $email->getContext()['recipientName']);
                self::assertSame('application', $email->getAttachments()[0]->getMediaType());
                self::assertSame($delivery->getPdf(), $email->getAttachments()[0]->getBody());
                $email->html('<p>Carte cadeau</p>');

                return new SentMessage($email, Envelope::create($email));
            },
        );

        try {
            ($this->service($payment, $delivery, $transport, __DIR__.'/missing-project'))($message);
            self::fail('Le moteur PDF doit échouer.');
        } catch (ProcessFailedException) {
            self::assertSame(Status::FAILED, $delivery->getGenerationStatus());
            self::assertNull($delivery->getPdf());
            self::assertSame(Status::PENDING, $delivery->getSendStatus());
        }

        $work = $this->service($payment, $delivery, $transport, dirname(__DIR__, 2));
        $work($message);
        $contents = $delivery->getPdf();
        self::assertStringStartsWith('%PDF-', $contents);
        self::assertSame(Status::COMPLETED, $delivery->getSendStatus());
        $work($message);
        self::assertSame($contents, $delivery->getPdf());
        self::assertSame($card, $payment->getGiftCard());
        self::assertSame('EXISTING-CODE', $card->getCode());
    }

    public function testMailerFailureKeepsPdfAndRetryUsesSameAttachmentAndMessageId(): void
    {
        [$payment, $card, $delivery] = $this->confirmedPurchase();
        $message = new DeliverGiftCard($payment->getGiftCardRequestKey());
        $transport = $this->createMock(TransportInterface::class);
        $terms = 'Conditions générales de vente acceptées lors de l’achat.';
        $details = $payment->getGiftCardDetails();
        $details['termsText'] = $terms;
        $details['termsVersion'] = hash('sha256', $terms);
        (new \ReflectionProperty(Payment::class, 'giftCardDetails'))->setValue($payment, $details);

        $attempt = 0;
        $original = null;
        $transport->expects(self::exactly(2))->method('send')->willReturnCallback(
            static function (TemplatedEmail $email) use (&$attempt, &$original, $delivery, $terms): SentMessage {
                self::assertSame(Status::COMPLETED, $delivery->getGenerationStatus());
                self::assertSame('cadeaux@envoi.example.test', $email->getFrom()[0]->getAddress());
                self::assertSame('L’Empreinte – Sandrine Tribhou', $email->getFrom()[0]->getName());
                self::assertSame('cadeaux@envoi.example.test', Envelope::create($email)->getSender()->getAddress());
                self::assertSame(['gift-card-123@envoi.example.test'], $email->getHeaders()->get('Message-ID')->getBody());
                self::assertCount(2, $email->getAttachments());
                self::assertSame(
                    'conditions-generales-de-vente.txt',
                    $email->getAttachments()[1]->getFilename(),
                );
                self::assertSame($terms, $email->getAttachments()[1]->getBody());

                $context = $email->getContext();
                self::assertSame('85,50', $context['amount']);
                self::assertSame('EXISTING-CODE', $context['cardReference']);
                self::assertSame('24/11/2026 à 10:30', $context['issuedAt']);
                self::assertSame('24/11/2027 à 10:30', $context['expiresAt']);
                self::assertTrue($context['hasTerms']);
                self::assertTrue($context['testMode']);

                $baseUrl = GiftCardCheckoutTest::configuration()->returnBaseUrl();
                self::assertSame($baseUrl.'/cartes-cadeaux/retractation', $context['withdrawalUrl']);
                self::assertSame($baseUrl.'/cartes-cadeaux/confidentialite', $context['privacyUrl']);

                $twig = new \Twig\Environment(
                    new \Twig\Loader\FilesystemLoader(dirname(__DIR__, 2).'/templates'),
                    ['strict_variables' => true],
                );

                $html = $twig->render($email->getHtmlTemplate(), $context);
                self::assertStringContainsString('85,50 €', $html);
                self::assertStringContainsString('EXISTING-CODE', $html);
                self::assertStringContainsString('Exercer mon droit de rétractation', $html);
                self::assertStringContainsString('MODE TEST', $html);
                if (++$attempt === 1) {
                    $original = $email->getAttachments()[0]->getBody();

                    throw new TransportException('Incident SMTP simulé');
                }
                self::assertSame($original, $email->getAttachments()[0]->getBody());
                $email->html('<p>Carte cadeau</p>');

                return new SentMessage($email, Envelope::create($email));
            },
        );

        try {
            ($this->service($payment, $delivery, $transport, dirname(__DIR__, 2), mailFrom: 'cadeaux@envoi.example.test'))($message);
            self::fail('Le premier envoi doit échouer.');
        } catch (TransportException $exception) {
            self::assertSame('Incident SMTP simulé', $exception->getMessage());
            self::assertSame(Status::FAILED, $delivery->getSendStatus());
            self::assertSame($original, $delivery->getPdf());
        }

        // Using a broken render path proves the retry does not invoke the renderer at all.
        $retry = $this->service($payment, $delivery, $transport, __DIR__.'/missing-project', mailFrom: 'cadeaux@envoi.example.test');
        $retry($message);
        $retry($message);
        self::assertSame(Status::COMPLETED, $delivery->getSendStatus());
        self::assertSame($original, $delivery->getPdf());
        self::assertSame('EXISTING-CODE', $card->getCode());
    }

    public function testPendingPurchaseCannotBeDeliveredEvenIfAMessageIsReceived(): void
    {
        $payment = GiftCardCheckoutTest::purchase();
        $transport = $this->createMock(TransportInterface::class);
        $transport->expects(self::never())->method('send');
        $worker = $this->service($payment, null, $transport, __DIR__.'/missing-project');
        $worker(new DeliverGiftCard($payment->getGiftCardRequestKey()));
        self::assertNull($payment->getGiftCard());
    }

    public function testDiscardingMailerCannotRecordASuccessfulSend(): void
    {
        [$payment, , $delivery] = $this->confirmedPurchase();
        $delivery->recordPdf('%PDF-fixture');
        $transport = $this->createMock(TransportInterface::class);
        $transport->expects(self::never())->method('send');
        $worker = $this->service($payment, $delivery, $transport, __DIR__.'/missing-project', 'null://default');

        try {
            $worker(new DeliverGiftCard($payment->getGiftCardRequestKey()));
            self::fail('Un transport désactivé ne doit pas valider l’envoi.');
        } catch (\RuntimeException $exception) {
            self::assertSame('Le transport e-mail des cartes cadeaux est désactivé.', $exception->getMessage());
            self::assertSame(Status::FAILED, $delivery->getSendStatus());
            self::assertSame('%PDF-fixture', $delivery->getPdf());
        }
    }

    public function testAdminRetryQueuesOnlyOneJobAndPreservesTheExistingPdf(): void
    {
        [$payment, $card, $delivery] = $this->confirmedPurchase();
        $delivery->recordPdf('%PDF-existing');
        $delivery->recordSendFailure();
        $em = $this->createMock(EntityManagerInterface::class);
        $em->method('find')->willReturn($delivery);
        $em->expects(self::once())->method('persist')->willReturnCallback(static function (GiftCardOperation $entry): void {
            self::assertSame('Reprise de la livraison mise en file', $entry->getAction());
            self::assertSame('admin@example.test', $entry->getActor());
        });
        $repository = $this->createStub(PaymentRepository::class);
        $repository->method('findOneBy')->willReturn($payment);
        $repository->method('withLockedGiftCardPurchase')->willReturnCallback(static fn (string $key, StripeMode $mode, callable $fn) => $payment->getStripeMode() === $mode ? $fn($payment) : null);
        $bus = $this->createMock(MessageBusInterface::class);
        $bus->expects(self::once())->method('dispatch')->willReturnCallback(static function (DeliverGiftCard $message): MessengerEnvelope {
            self::assertSame(GiftCardCheckoutTest::KEY, $message->purchaseKey);

            return new MessengerEnvelope($message);
        });
        $transport = $this->createMock(TransportInterface::class);
        $transport->expects(self::never())->method('send');
        $service = new GiftCardDeliveryService(
            $em,
            $repository,
            $bus,
            new GiftCardPdf(__DIR__.'/missing-project'),
            $transport,
            'smtp://localhost',
            'cartes-cadeaux@tests.example.test',
            GiftCardCheckoutTest::configuration(),
            new GiftCardRefundService($em, $repository, $this->createStub(RefundClient::class), GiftCardCheckoutTest::configuration()),
        );

        self::assertTrue($service->retryFailed($card, 'admin@example.test'));
        self::assertFalse($service->retryFailed($card, 'admin@example.test'));
        self::assertNotNull($delivery->getRetryQueuedAt());
        self::assertSame('%PDF-existing', $delivery->getPdf());
        self::assertSame('EXISTING-CODE', $card->getCode());
    }

    public function testForeignDeliveryCannotBeQueuedOrConsumed(): void
    {
        [$payment, $card] = $this->confirmedPurchase();
        (new \ReflectionProperty(Payment::class, 'stripeMode'))->setValue($payment, StripeMode::LIVE);
        $payments = $this->createMock(PaymentRepository::class);
        $payments->expects(self::exactly(2))->method('findOneBy')->willReturnCallback(
            static fn (array $criteria): ?Payment => array_key_exists('stripeMode', $criteria) ? null : $payment,
        );
        $payments->expects(self::never())->method('withLockedGiftCardPurchase');
        $em = $this->createMock(EntityManagerInterface::class);
        $em->expects(self::never())->method('persist');
        $bus = $this->createMock(MessageBusInterface::class);
        $bus->expects(self::never())->method('dispatch');
        $transport = $this->createMock(TransportInterface::class);
        $transport->expects(self::never())->method('send');
        $service = new GiftCardDeliveryService(
            $em, $payments, $bus, new GiftCardPdf(__DIR__), $transport,
            'smtp://localhost', 'cartes-cadeaux@tests.example.test', GiftCardCheckoutTest::configuration(),
            new GiftCardRefundService($em, $payments, $this->createStub(RefundClient::class), GiftCardCheckoutTest::configuration()),
        );

        self::assertFalse($service->retryFailed($card, 'admin@example.test'));
        try {
            $service->schedule($payment);
            self::fail('Une livraison étrangère ne doit pas être planifiée.');
        } catch (\LogicException) {
        }

        $this->expectException(\RuntimeException::class);
        $service(new DeliverGiftCard(GiftCardCheckoutTest::KEY));
    }

    public function testWorkerDoesNotSendDuringARefund(): void
    {
        [$payment, $card, $delivery] = $this->confirmedPurchase();
        $card->setStatus(GiftCardStatus::REFUNDING);
        $payment->startRefund(GiftCardStatus::AVAILABLE);
        $delivery->recordPdf('%PDF-existing');
        $transport = $this->createMock(TransportInterface::class);
        $transport->expects(self::never())->method('send');
        $service = $this->service($payment, $delivery, $transport, __DIR__.'/missing-project');

        try {
            $service(new DeliverGiftCard($payment->getGiftCardRequestKey()));
            self::fail('Le worker doit suspendre la livraison.');
        } catch (\RuntimeException $exception) {
            self::assertSame('Livraison suspendue pendant le remboursement.', $exception->getMessage());
            self::assertSame(Status::FAILED, $delivery->getSendStatus());
            self::assertSame('%PDF-existing', $delivery->getPdf());
        }
    }

    public function testWorkerFailsClosedWhenRemoteRefundCheckIsInterrupted(): void
    {
        [$payment, , $delivery] = $this->confirmedPurchase();
        $delivery->recordPdf('%PDF-existing');
        $transport = $this->createMock(TransportInterface::class);
        $transport->expects(self::never())->method('send');
        $refunds = $this->createMock(RefundClient::class);
        $refunds->expects(self::once())->method('listRefunds')->willThrowException(new \Stripe\Exception\ApiConnectionException('interrupted'));
        $service = $this->service($payment, $delivery, $transport, __DIR__, refundClient: $refunds);

        try {
            $service(new DeliverGiftCard($payment->getGiftCardRequestKey()));
            self::fail('L’envoi doit être interrompu.');
        } catch (\Stripe\Exception\ApiConnectionException) {
            self::assertSame(Status::FAILED, $delivery->getSendStatus());
            self::assertSame('%PDF-existing', $delivery->getPdf());
        }
    }

    /** @return array{Payment, GiftCard, GiftCardDelivery} */
    private function confirmedPurchase(): array
    {
        $payment = GiftCardCheckoutTest::purchase(true);
        $payment->setStatus(GiftCardPaymentStatus::CONFIRMED->value);
        $payment->setStripePaymentIntentId('pi_fixture');
        $card = (new GiftCard())
            ->setCode('EXISTING-CODE')
            ->setRecipientName('Éléonore')
            ->setAmount('85.50')
            ->setCreatedAt(new \DateTimeImmutable('2026-11-24 10:30:00', new \DateTimeZone('Europe/Paris')))
            ->setExpiresAt(new \DateTimeImmutable('2027-11-24 10:30:00', new \DateTimeZone('Europe/Paris')));
        $card->setPurchaserName('Camille');
        $card->setPurchaserEmail('camille@example.test');
        (new \ReflectionProperty($card, 'id'))->setValue($card, 123);
        $payment->setGiftCard($card);

        return [$payment, $card, new GiftCardDelivery($card)];
    }

    private function service(
        Payment $payment,
        ?GiftCardDelivery $delivery,
        TransportInterface $transport,
        string $renderDirectory,
        string $dsn = 'smtp://localhost',
        string $mailFrom = 'cartes-cadeaux@tests.example.test',
        ?RefundClient $refundClient = null,
    ): GiftCardDeliveryService {
        $entityManager = $this->createMock(EntityManagerInterface::class);
        $entityManager->expects(self::never())->method('persist');
        $entityManager->method('find')->willReturn($delivery);
        $payments = $this->createStub(PaymentRepository::class);
        $payments->method('withLockedGiftCardPurchase')->willReturnCallback(static fn (string $key, StripeMode $mode, callable $fn) => $payment->getStripeMode() === $mode ? $fn($payment) : null);

        return new GiftCardDeliveryService(
            $entityManager,
            $payments,
            $this->createStub(MessageBusInterface::class),
            new GiftCardPdf($renderDirectory),
            $transport,
            $dsn,
            $mailFrom,
            GiftCardCheckoutTest::configuration(),
            new GiftCardRefundService($entityManager, $payments, $refundClient ?? $this->createStub(RefundClient::class), GiftCardCheckoutTest::configuration()),
        );
    }
}
