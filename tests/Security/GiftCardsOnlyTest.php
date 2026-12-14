<?php

namespace App\Tests\Security;

use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

final class GiftCardsOnlyTest extends WebTestCase
{
    public function testCommercialIsolation(): void
    {
        $previousEnv = $_ENV['GIFT_CARDS_ONLY'] ?? null;
        $previousServer = $_SERVER['GIFT_CARDS_ONLY'] ?? null;
        $_ENV['GIFT_CARDS_ONLY'] = '1';
        $_SERVER['GIFT_CARDS_ONLY'] = '1';

        try {
            $client = self::createClient();

            $client->request('GET', '/');
            self::assertResponseRedirects('/cartes-cadeaux');

            $client->request('GET', '/cartes-cadeaux');
            self::assertResponseIsSuccessful();

            foreach ([
                'retractation',
                'cgv',
                'mentions-legales',
                'confidentialite',
            ] as $page) {
                $client->request('GET', '/cartes-cadeaux/'.$page);
                self::assertResponseIsSuccessful();
            }

            $client->request('GET', '/admin/cartes-cadeaux/retractations');
            self::assertTrue(
                $client->getResponse()->isRedirect()
                || $client->getResponse()->getStatusCode() === 403
            );

            $client->request('GET', '/login');
            self::assertResponseIsSuccessful();

            foreach ([
                '/initier-un-echange',
                '/sanctuaire',
                '/lexique',
                '/soins',
                '/reserver/1',
                '/recherche',
                '/mon-espace',
                '/reset-password',
                '/admin/soins',
                '/admin/echanges',
            ] as $path) {
                $client->request('GET', $path);
                self::assertResponseStatusCodeSame(404);
            }

            $client->request('GET', '/admin/cartes-cadeaux');
            self::assertTrue(
                $client->getResponse()->isRedirect()
                || $client->getResponse()->getStatusCode() === 403
            );
        } finally {
            self::ensureKernelShutdown();

            if ($previousEnv === null) {
                unset($_ENV['GIFT_CARDS_ONLY']);
            } else {
                $_ENV['GIFT_CARDS_ONLY'] = $previousEnv;
            }

            if ($previousServer === null) {
                unset($_SERVER['GIFT_CARDS_ONLY']);
            } else {
                $_SERVER['GIFT_CARDS_ONLY'] = $previousServer;
            }
        }
    }
}
