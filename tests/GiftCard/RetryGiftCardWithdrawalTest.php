<?php

namespace App\Tests\GiftCard;

use App\Message\NotifyGiftCardWithdrawal;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;

final class RetryGiftCardWithdrawalTest extends KernelTestCase
{
    public function testRetryOnlyQueuesIncompleteCurrentMode(): void
    {
        $kernel = self::bootKernel();
        $container = self::getContainer();
        $db = $container->get(Connection::class);
        $transport = new InMemoryTransport();
        $container->set('messenger.transport.gift_cards', $transport);

        $pending = bin2hex(random_bytes(16));
        $completed = bin2hex(random_bytes(16));
        $foreign = bin2hex(random_bytes(16));

        try {
            foreach ([$pending, $completed, $foreign] as $id) {
                $db->insert('gift_card_withdrawal', [
                    'id' => $id,
                    'mode' => $id === $foreign ? 'live' : 'test',
                    'purchaser_name' => 'Camille',
                    'purchaser_email' => 'buyer@example.test',
                    'contract_reference' => 'Carte cadeau de test',
                ]);
            }

            $db->executeStatement(
                'UPDATE gift_card_withdrawal
                 SET acknowledged_at = CURRENT_TIMESTAMP,
                     merchant_notified_at = CURRENT_TIMESTAMP
                 WHERE id = ?',
                [$completed],
            );

            $application = new Application($kernel);
            $tester = new CommandTester(
                $application->find('app:gift-card:retry-withdrawal'),
            );

            foreach ([$completed, $foreign, bin2hex(random_bytes(16))] as $id) {
                self::assertSame(0, $tester->execute(['id' => $id]));
                self::assertCount(0, $transport->getSent());
            }

            self::assertSame(2, $tester->execute(['id' => 'invalid']));
            self::assertCount(0, $transport->getSent());

            self::assertSame(0, $tester->execute(['id' => $pending]));
            self::assertCount(1, $transport->getSent());

            $message = $transport->getSent()[0]->getMessage();
            self::assertInstanceOf(NotifyGiftCardWithdrawal::class, $message);
            self::assertSame($pending, $message->withdrawalId);
        } finally {
            foreach ([$pending, $completed, $foreign] as $id) {
                $db->delete('gift_card_withdrawal', ['id' => $id]);
            }
        }
    }
}
