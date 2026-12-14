<?php

namespace App\Tests\GiftCard;

use App\Message\NotifyGiftCardWithdrawal;
use App\Service\GiftCard\GiftCardWithdrawalService;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;

final class GiftCardWithdrawalTest extends WebTestCase
{
    public function testWithdrawalRequiresConfirmationAndIsRecordedOnlyOnce(): void
    {
        $client = self::createClient();
        $client->disableReboot();
        $container = self::getContainer();
        $db = $container->get(Connection::class);
        $transport = new InMemoryTransport();
        $container->set('messenger.transport.gift_cards', $transport);

        $email = 'withdrawal-'.bin2hex(random_bytes(8)).'@example.test';
        $name = 'Camille';
        $reference = 'Carte cadeau de 50 euros';

        try {
            $crawler = $client->request('GET', '/cartes-cadeaux/retractation');
            self::assertResponseIsSuccessful();

            $form = $crawler->selectButton('Continuer')->form([
                'form[name]' => $name,
                'form[email]' => $email,
                'form[reference]' => $reference,
            ]);

            $crawler = $client->submit($form, serverParameters: [
                'HTTP_ORIGIN' => 'http://localhost',
            ]);

            self::assertResponseIsSuccessful();
            self::assertSelectorTextContains('h1', 'Confirmer ma rétractation');

            self::assertSame(0, (int) $db->fetchOne(
                'SELECT COUNT(*) FROM gift_card_withdrawal WHERE purchaser_email = ?',
                [$email],
            ));
            self::assertCount(0, $transport->getSent());

            $confirmation = $crawler->selectButton('Confirmer la rétractation')->form();

            $client->submit($confirmation, serverParameters: [
                'HTTP_ORIGIN' => 'http://localhost',
            ]);

            self::assertResponseRedirects('/cartes-cadeaux/retractation?recue=1', 303);
            $client->followRedirect();
            self::assertResponseIsSuccessful();
            self::assertSelectorTextContains('h1', 'Votre déclaration a été enregistrée');

            $row = $db->fetchAssociative(
                'SELECT * FROM gift_card_withdrawal WHERE purchaser_email = ?',
                [$email],
            );

            self::assertIsArray($row);
            self::assertSame('test', $row['mode']);
            self::assertSame($name, $row['purchaser_name']);
            self::assertSame($reference, $row['contract_reference']);
            self::assertNotNull($row['received_at']);
            self::assertNull($row['acknowledged_at']);
            self::assertCount(1, $transport->getSent());

            $message = $transport->getSent()[0]->getMessage();
            self::assertInstanceOf(NotifyGiftCardWithdrawal::class, $message);
            self::assertSame($row['id'], $message->withdrawalId);

            $container->get(GiftCardWithdrawalService::class)
                ->record($row['id'], $name, $email, $reference);

            self::assertCount(1, $transport->getSent());

            self::assertSame(1, (int) $db->fetchOne(
                'SELECT COUNT(*) FROM gift_card_withdrawal WHERE purchaser_email = ?',
                [$email],
            ));
        } finally {
            $db->executeStatement(
                'DELETE FROM gift_card_withdrawal WHERE mode = ? AND purchaser_email = ?',
                ['test', $email],
            );
        }
    }

    public function testExcessiveSubmissionsAreLimited(): void
    {
        $client = self::createClient();
        $client->disableReboot();
        $container = self::getContainer();
        $db = $container->get(Connection::class);
        $transport = new InMemoryTransport();
        $container->set('messenger.transport.gift_cards', $transport);

        $email = 'limit-'.bin2hex(random_bytes(8)).'@example.test';
        $ip = '2001:db8:'.implode(':', str_split(bin2hex(random_bytes(12)), 4));

        $server = [
            'HTTP_ORIGIN' => 'http://localhost',
            'REMOTE_ADDR' => $ip,
        ];

        try {
            for ($i = 1; $i <= 4; ++$i) {
                $crawler = $client->request(
                    'GET', '/cartes-cadeaux/retractation', server: $server,
                );

                $form = $crawler->selectButton('Continuer')->form([
                    'form[name]' => 'Camille',
                    'form[email]' => $email,
                    'form[reference]' => 'Carte cadeau '.$i,
                ]);

                $crawler = $client->submit($form, serverParameters: $server);
                self::assertResponseIsSuccessful();

                $confirmation = $crawler
                    ->selectButton('Confirmer la rétractation')->form();

                $client->submit($confirmation, serverParameters: $server);

                if ($i < 4) {
                    self::assertResponseStatusCodeSame(303);
                } else {
                    self::assertResponseStatusCodeSame(429);
                    self::assertSelectorTextContains(
                        'main', 'Votre déclaration n’a pas été enregistrée',
                    );
                    self::assertSelectorExists(
                        'a[href="mailto:sandrine@sandrinetribhou-shiatsu.fr"]',
                    );
                }
            }

            // An exhausted quota must not block the same email from another IP.
            $server['REMOTE_ADDR'] = '2001:db8:'.implode(':', str_split(bin2hex(random_bytes(12)), 4));

            $crawler = $client->request(
                'GET', '/cartes-cadeaux/retractation', server: $server,
            );

            $form = $crawler->selectButton('Continuer')->form([
                'form[name]' => 'Camille Dupont',
                'form[email]' => $email,
                'form[reference]' => 'Autre achat',
            ]);

            $crawler = $client->submit($form, serverParameters: $server);
            self::assertResponseIsSuccessful();

            $confirmation = $crawler
                ->selectButton('Confirmer la rétractation')->form();

            $client->submit($confirmation, serverParameters: $server);
            self::assertResponseStatusCodeSame(303);

            self::assertCount(4, $transport->getSent());
            self::assertSame(4, (int) $db->fetchOne(
                'SELECT COUNT(*) FROM gift_card_withdrawal WHERE purchaser_email = ?',
                [$email],
            ));
        } finally {
            $db->delete('gift_card_withdrawal', [
                'mode' => 'test',
                'purchaser_email' => $email,
            ]);
        }
    }

    public function testExcessiveSubmissionsFromSameIpAreLimited(): void
    {
        $client = self::createClient();
        $client->disableReboot();
        $container = self::getContainer();
        $db = $container->get(Connection::class);
        $transport = new InMemoryTransport();
        $container->set('messenger.transport.gift_cards', $transport);

        $email = 'limit-'.bin2hex(random_bytes(8)).'@example.test';
        $ip = '2001:db8:'.implode(':', str_split(bin2hex(random_bytes(12)), 4));

        $server = [
            'HTTP_ORIGIN' => 'http://localhost',
            'REMOTE_ADDR' => $ip,
        ];

        try {
            for ($i = 1; $i <= 11; ++$i) {
                $crawler = $client->request(
                    'GET', '/cartes-cadeaux/retractation', server: $server,
                );

                $form = $crawler->selectButton('Continuer')->form([
                    'form[name]' => 'Camille',
                    'form[email]' => $i.'-'.$email,
                    'form[reference]' => 'Carte cadeau '.$i,
                ]);

                $crawler = $client->submit($form, serverParameters: $server);
                self::assertResponseIsSuccessful();

                $confirmation = $crawler
                    ->selectButton('Confirmer la rétractation')->form();

                $client->submit($confirmation, serverParameters: $server);

                if ($i < 11) {
                    self::assertResponseStatusCodeSame(303);
                } else {
                    self::assertResponseStatusCodeSame(429);
                    self::assertSelectorTextContains(
                        'main', 'Votre déclaration n’a pas été enregistrée',
                    );
                    self::assertSelectorExists(
                        'a[href="mailto:sandrine@sandrinetribhou-shiatsu.fr"]',
                    );
                }
            }

            self::assertCount(10, $transport->getSent());
            self::assertSame(10, (int) $db->fetchOne(
                'SELECT COUNT(*) FROM gift_card_withdrawal WHERE purchaser_email LIKE ?',
                ['%-'.$email],
            ));
        } finally {
            $db->executeStatement(
                'DELETE FROM gift_card_withdrawal WHERE mode = ? AND purchaser_email LIKE ?',
                ['test', '%-'.$email],
            );
        }
    }

    public function testConfirmationWithoutDraftIsRejected(): void
    {
        $client = self::createClient();

        $client->request('POST', '/cartes-cadeaux/retractation', [
            'step' => 'confirm',
            '_token' => 'invalid',
        ]);

        self::assertResponseStatusCodeSame(403);
    }
}
