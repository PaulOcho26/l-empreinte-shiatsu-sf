<?php

namespace App\Tests\GiftCard;

use App\Entity\GiftCard;
use App\Enum\GiftCardStatus;
use App\Service\GiftCard\GiftCardPdf;
use App\Service\GiftCard\GiftCardService;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Bridge\Twig\Mime\TemplatedEmail;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Validator\Exception\ValidationFailedException;
use Symfony\Component\Validator\Validation;

final class GiftCardServiceTest extends TestCase
{
    public function testIssueCreatesGuestCardAndQueuesPrintablePdf(): void
    {
        $card = $this->newCard('85,5');
        $entityManager = $this->createMock(EntityManagerInterface::class);
        $entityManager->expects(self::once())->method('persist')->with($card);
        $entityManager->expects(self::once())->method('flush');
        $entityManager->expects(self::once())->method('wrapInTransaction')
            ->willReturnCallback(static fn (callable $transaction) => $transaction());

        $mailer = $this->createMock(MailerInterface::class);
        $mailer->expects(self::once())->method('send')->willReturnCallback(static function (TemplatedEmail $email): void {
            self::assertSame('acheteur@example.com', $email->getTo()[0]->getAddress());
            self::assertSame('emails/gift_card.html.twig', $email->getHtmlTemplate());
            self::assertCount(1, $email->getAttachments());
            $attachment = $email->getAttachments()[0];
            self::assertSame('application', $attachment->getMediaType());
            self::assertSame('pdf', $attachment->getMediaSubtype());
            self::assertStringStartsWith('%PDF-', $attachment->getBody());
        });

        $this->service($entityManager, $mailer)->issue($card);

        self::assertNull($card->getPurchaser());
        self::assertSame('85.50', $card->getAmount());
        self::assertMatchesRegularExpression('/\A[0-9A-F]{32}\z/', $card->getCode());
        self::assertSame(GiftCardStatus::AVAILABLE, $card->getStatus());
        self::assertSame($card->getCreatedAt()->modify('+41 days')->format('c'), $card->getExpiresAt()->format('c'));
    }

    #[DataProvider('invalidAmounts')]
    public function testRejectsInvalidAmountBeforePersistence(string $amount): void
    {
        $entityManager = $this->createMock(EntityManagerInterface::class);
        $entityManager->expects(self::never())->method('wrapInTransaction');
        $mailer = $this->createMock(MailerInterface::class);
        $mailer->expects(self::never())->method('send');
        $this->expectException(ValidationFailedException::class);

        $this->service($entityManager, $mailer)->issue($this->newCard($amount));
    }

    public static function invalidAmounts(): iterable
    {
        yield ['0'];
        yield ['0,00'];
        yield ['-2'];
        yield ['1,001'];
        yield ['1e3'];
        yield ['100000000'];
    }

    #[DataProvider('statuses')]
    public function testConsumptionChecksCurrentStatusUnderLock(
        GiftCardStatus $initial,
        bool $pastExpiry,
        GiftCardStatus $result,
        GiftCardStatus $final,
    ): void {
        $card = $this->newCard('1.00');
        $card->setStatus($initial);
        $card->setExpiresAt(new \DateTimeImmutable($pastExpiry ? 'yesterday' : 'tomorrow'));
        $entityManager = $this->createMock(EntityManagerInterface::class);
        $entityManager->expects(self::once())->method('refresh')->with($card, LockMode::PESSIMISTIC_WRITE);
        $entityManager->expects(self::once())->method('wrapInTransaction')
            ->willReturnCallback(static fn (callable $transaction) => $transaction());

        $service = $this->service($entityManager, $this->createStub(MailerInterface::class));

        self::assertSame($result, $service->consume($card));
        self::assertSame($final, $card->getStatus());
    }

    public static function statuses(): iterable
    {
        yield 'available' => [GiftCardStatus::AVAILABLE, false, GiftCardStatus::AVAILABLE, GiftCardStatus::USED];
        yield 'used' => [GiftCardStatus::USED, false, GiftCardStatus::USED, GiftCardStatus::USED];
        yield 'refunded' => [GiftCardStatus::REFUNDED, false, GiftCardStatus::REFUNDED, GiftCardStatus::REFUNDED];
        yield 'expired by date' => [GiftCardStatus::AVAILABLE, true, GiftCardStatus::EXPIRED, GiftCardStatus::EXPIRED];
        yield 'already expired' => [GiftCardStatus::EXPIRED, true, GiftCardStatus::EXPIRED, GiftCardStatus::EXPIRED];
    }

    private function newCard(string $amount): GiftCard
    {
        $card = (new GiftCard())->setAmount($amount)->setRecipientName('Éléonore & Louis');
        $card->setPurchaserName('Sandrine');
        $card->setPurchaserEmail('acheteur@example.com');
        $card->setMessage('Un moment pour vous deux.');

        return $card;
    }

    private function service(EntityManagerInterface $entityManager, MailerInterface $mailer): GiftCardService
    {
        return new GiftCardService(
            $entityManager,
            Validation::createValidatorBuilder()->enableAttributeMapping()->getValidator(),
            new GiftCardPdf(dirname(__DIR__, 2)),
            $mailer,
            41,
        );
    }
}
