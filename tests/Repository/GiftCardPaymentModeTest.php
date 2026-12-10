<?php

namespace App\Tests\Repository;

use App\Entity\Payment;
use App\Enum\StripeMode;
use App\Repository\PaymentRepository;
use Doctrine\DBAL\Exception\DriverException;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

final class GiftCardPaymentModeTest extends KernelTestCase
{
    public function testReservationReplaysOnlyWithinTheOriginalModeAndTheDatabaseProtectsIt(): void
    {
        self::bootKernel();
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $db = $em->getConnection();
        $payments = self::getContainer()->get(PaymentRepository::class);
        $db->beginTransaction();

        try {
            $testKey = bin2hex(random_bytes(16));
            $liveKey = bin2hex(random_bytes(16));
            $details = [
                'purchaserName' => 'Acheteur',
                'purchaserEmail' => 'buyer@example.test',
                'recipientName' => 'Bénéficiaire',
                'message' => null,
                'termsText' => 'Conditions générales de vente acceptées.',
                'termsVersion' => hash('sha256', 'Conditions générales de vente acceptées.'),
            ];
            $reserve = static fn (string $key, StripeMode $mode, bool $enabled): bool =>
                $payments->reserveGiftCardPurchase($key, 2500, '25.00', null, $details, $mode, $enabled);

            self::assertTrue($reserve($testKey, StripeMode::TEST, true));
            self::assertTrue($reserve($testKey, StripeMode::TEST, true));
            $saved = $payments->findOneBy(['giftCardRequestKey' => $testKey]);
            self::assertNotNull($saved);
            self::assertEquals($details, $saved->getGiftCardDetails());

            $changed = $details;
            $changed['termsText'] = 'Nouvelles conditions.';
            $changed['termsVersion'] = hash('sha256', $changed['termsText']);

            self::assertFalse($payments->reserveGiftCardPurchase(
                $testKey, 2500, '25.00', null, $changed, StripeMode::TEST, true,
            ));
            $em->refresh($saved);
            self::assertEquals($details, $saved->getGiftCardDetails());

            self::assertFalse($reserve($testKey, StripeMode::LIVE, true));
            self::assertFalse($reserve($liveKey, StripeMode::LIVE, false));
            self::assertNull($payments->findOneBy(['giftCardRequestKey' => $liveKey]));
            self::assertTrue($reserve($liveKey, StripeMode::LIVE, true));
            self::assertFalse($reserve($liveKey, StripeMode::LIVE, false));

            self::assertNull($payments->withLockedGiftCardPurchase($liveKey, StripeMode::TEST, static fn () => true));
            self::assertTrue($payments->withLockedGiftCardPurchase($liveKey, StripeMode::LIVE, static function (Payment $payment): bool {
                self::assertSame(StripeMode::LIVE, $payment->getStripeMode());
                $payment->markCheckoutStarted(new \DateTimeImmutable());
                $payment->setStripeCheckoutSessionId('cs_live_'.bin2hex(random_bytes(16)));

                return true;
            }));
            self::assertTrue($reserve($liveKey, StripeMode::LIVE, false));

            $this->expectException(DriverException::class);
            $this->expectExceptionMessage('The Stripe mode of a payment is immutable');
            $db->executeStatement("UPDATE payment SET stripe_mode = 'live' WHERE gift_card_request_key = ?", [$testKey]);
        } finally {
            $db->rollBack();
        }
    }
}
