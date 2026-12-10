<?php

namespace App\Tests\GiftCard;

use App\Service\GiftCard\GiftCardWithdrawalService;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Messenger\Bridge\Doctrine\Transport\DoctrineTransport;

final class GiftCardWithdrawalAtomicityTest extends KernelTestCase
{
    public function testWithdrawalAndNotificationAreAtomic(): void
    {
        self::bootKernel();
        $container = self::getContainer();
        $db = $container->get(Connection::class);

        self::assertSame(
            'l_empreinte_test',
            $db->fetchOne('SELECT current_database()'),
        );

        self::assertInstanceOf(
            DoctrineTransport::class,
            $container->get('messenger.transport.gift_cards'),
        );

        $service = $container->get(GiftCardWithdrawalService::class);
        $id = bin2hex(random_bytes(16));

        $record = static fn () => $service->record(
            $id, 'Camille', 'atomicity@example.test', 'Carte de test',
        );

        $countRows = static fn (): int => (int) $db->fetchOne(
            'SELECT COUNT(*) FROM gift_card_withdrawal WHERE id = ?',
            [$id],
        );

        $countMessages = static fn (): int => (int) $db->fetchOne(
            'SELECT COUNT(*) FROM messenger_messages
             WHERE queue_name = ? AND body LIKE ?',
            ['gift_cards', '%'.$id.'%'],
        );

        try {
            $db->beginTransaction();

            try {
                $record();

                self::assertSame(1, $countRows());
                self::assertSame(1, $countMessages());
            } finally {
                $db->rollBack();
            }

            self::assertSame(0, $countRows());
            self::assertSame(0, $countMessages());

            $record();

            self::assertSame(1, $countRows());
            self::assertSame(1, $countMessages());

            $record();

            self::assertSame(1, $countRows());
            self::assertSame(1, $countMessages());
        } finally {
            $db->executeStatement(
                'DELETE FROM messenger_messages
                 WHERE queue_name = ? AND body LIKE ?',
                ['gift_cards', '%'.$id.'%'],
            );

            $db->delete('gift_card_withdrawal', ['id' => $id]);
        }
    }
}
