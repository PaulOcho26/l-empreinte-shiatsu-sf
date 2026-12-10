<?php

namespace App\Tests\GiftCard;

use App\Message\NotifyGiftCardWithdrawal;
use App\Service\GiftCard\GiftCardWithdrawalNotifier;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\TransportInterface;
use Symfony\Component\Mime\Email;

final class GiftCardWithdrawalNotifierTest extends KernelTestCase
{
    #[DataProvider('failedRecipients')]
    public function testNotificationsRecoverIndependently(string $failed): void
    {
        self::bootKernel();
        $db = self::getContainer()->get(Connection::class);
        $id = bin2hex(random_bytes(16));
        $buyer = 'buyer@example.test';
        $merchant = 'merchant@example.test';

        $db->insert('gift_card_withdrawal', [
            'id' => $id,
            'mode' => 'test',
            'purchaser_name' => 'Camille',
            'purchaser_email' => $buyer,
            'contract_reference' => 'Carte cadeau de 50 euros',
        ]);

        try {
            $attempts = [];
            $transport = $this->createMock(TransportInterface::class);
            $transport->expects(self::exactly(3))->method('send')
                ->willReturnCallback(
                    static function (Email $email) use (&$attempts, $failed, $id): SentMessage {
                        $recipient = $email->getTo()[0]->getAddress();
                        $attempts[$recipient] = ($attempts[$recipient] ?? 0) + 1;

                        self::assertStringContainsString($id, $email->getTextBody());
                        self::assertStringContainsString('Date et heure', $email->getTextBody());

                        if ($recipient === $failed && $attempts[$recipient] === 1) {
                            throw new TransportException('Incident SMTP simulé');
                        }

                        return new SentMessage($email, Envelope::create($email));
                    },
                );

            $notifier = new GiftCardWithdrawalNotifier(
                $db,
                GiftCardCheckoutTest::configuration(),
                $transport,
                'smtp://localhost',
                'cadeaux@example.test',
                $merchant,
            );

            $message = new NotifyGiftCardWithdrawal($id);

            try {
                $notifier($message);
                self::fail('Le premier incident doit être signalé.');
            } catch (TransportException) {
            }

            $row = $db->fetchAssociative(
                'SELECT * FROM gift_card_withdrawal WHERE id = ?',
                [$id],
            );

            if ($failed === $buyer) {
                self::assertNull($row['acknowledged_at']);
                self::assertNotNull($row['merchant_notified_at']);
            } else {
                self::assertNotNull($row['acknowledged_at']);
                self::assertNull($row['merchant_notified_at']);
            }

            $notifier($message);
            $notifier($message);

            $row = $db->fetchAssociative(
                'SELECT * FROM gift_card_withdrawal WHERE id = ?',
                [$id],
            );

            self::assertNotNull($row['acknowledged_at']);
            self::assertNotNull($row['merchant_notified_at']);
            self::assertSame(2, $attempts[$failed]);
            self::assertSame(1, $attempts[$failed === $buyer ? $merchant : $buyer]);
        } finally {
            $db->delete('gift_card_withdrawal', ['id' => $id]);
        }
    }

    public static function failedRecipients(): iterable
    {
        yield 'acheteur' => ['buyer@example.test'];
        yield 'professionnel' => ['merchant@example.test'];
    }
}
