<?php

namespace App\Tests\GiftCard;

use App\Entity\User;
use App\Repository\UserRepository;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Uid\Uuid;

final class GiftCardWithdrawalAdminTest extends WebTestCase
{
    private const PAGE = '/admin/cartes-cadeaux/retractations';

    public function testAnonymousCannotAccessWithdrawals(): void
    {
        $client = self::createClient();

        foreach ([
            ['GET', self::PAGE],
            ['POST', self::PAGE.'/'.str_repeat('a', 32).'/traiter'],
        ] as [$method, $url]) {
            $client->request($method, $url);

            self::assertTrue(
                $client->getResponse()->isRedirect()
                || $client->getResponse()->getStatusCode() === 403
            );
        }
    }

    public function testAdministratorCanOnlyProcessCurrentModeWithCsrf(): void
    {
        $client = self::createClient();
        $client->disableReboot();

        $user = (new User())
            ->setEmail('withdrawal-admin@example.test')
            ->setPassword('fixture')
            ->setRoles(['ROLE_ADMIN']);

        (new \ReflectionProperty(User::class, 'id'))
            ->setValue($user, Uuid::v7());

        $users = $this->createStub(UserRepository::class);
        $users->method('find')->willReturn($user);
        $users->method('findOneBy')->willReturn($user);
        self::getContainer()->set(UserRepository::class, $users);

        $client->loginUser($user);

        $db = self::getContainer()->get(Connection::class);
        $id = bin2hex(random_bytes(16));
        $foreign = bin2hex(random_bytes(16));

        try {
            foreach ([$id => 'test', $foreign => 'live'] as $key => $mode) {
                $db->insert('gift_card_withdrawal', [
                    'id' => $key,
                    'mode' => $mode,
                    'purchaser_name' => 'Camille',
                    'purchaser_email' => 'buyer@example.test',
                    'contract_reference' => 'Carte cadeau '.$key,
                ]);
            }

            $crawler = $client->request('GET', self::PAGE);
            self::assertResponseIsSuccessful();
            self::assertSelectorTextContains('main', $id);
            self::assertSelectorTextNotContains('main', $foreign);

            $form = $crawler
                ->filter('form[action="'.self::PAGE.'/'.$id.'/traiter"]')
                ->form(['note' => 'Demande vérifiée.']);

            $client->request('POST', self::PAGE.'/'.$id.'/traiter', [
                '_token' => 'invalid',
                'note' => 'Traitement interdit',
            ]);

            self::assertResponseStatusCodeSame(403);
            self::assertNull($db->fetchOne(
                'SELECT processed_at FROM gift_card_withdrawal WHERE id = ?',
                [$id],
            ));

            $db->update('gift_card_withdrawal', ['mode' => 'live'], ['id' => $id]);

            $client->submit($form, serverParameters: [
                'HTTP_ORIGIN' => 'http://localhost',
            ]);

            self::assertResponseRedirects(self::PAGE, 303);
            self::assertNull($db->fetchOne(
                'SELECT processed_at FROM gift_card_withdrawal WHERE id = ?',
                [$id],
            ));

            $db->update('gift_card_withdrawal', ['mode' => 'test'], ['id' => $id]);

            $client->submit($form, serverParameters: [
                'HTTP_ORIGIN' => 'http://localhost',
            ]);

            self::assertResponseRedirects(self::PAGE, 303);

            $row = $db->fetchAssociative(
                'SELECT * FROM gift_card_withdrawal WHERE id = ?',
                [$id],
            );

            self::assertNotNull($row['processed_at']);
            self::assertSame('Demande vérifiée.', $row['processing_note']);
            self::assertSame($user->getUserIdentifier(), $row['processed_by']);
        } finally {
            $db->delete('gift_card_withdrawal', ['id' => $id]);
            $db->delete('gift_card_withdrawal', ['id' => $foreign]);
        }
    }
}
