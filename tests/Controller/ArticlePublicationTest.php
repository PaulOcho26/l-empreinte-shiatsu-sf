<?php

namespace App\Tests\Controller;

use App\Entity\Article;
use App\Entity\User;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

final class ArticlePublicationTest extends WebTestCase
{
    public function testPublicationAndSectionIsolation(): void
    {
        $client = self::createClient();
        $client->disableReboot();

        $container = self::getContainer();
        $em = $container->get(EntityManagerInterface::class);
        $db = $container->get(Connection::class);

        self::assertSame('l_empreinte_test', $db->fetchOne('SELECT current_database()'));

        $prefix = 'publication-'.bin2hex(random_bytes(6));
        $email = $prefix.'@example.test';

        try {
            $author = (new User())
                ->setEmail($email)
                ->setFirstName('Test')
                ->setLastName('Publication')
                ->setPassword(password_hash($prefix, PASSWORD_BCRYPT))
                ->setRoles(['ROLE_USER'])
                ->setWallet('0.00');

            $em->persist($author);

            foreach ([
                ['blog', true, 'blog-public'],
                ['blog', false, 'blog-brouillon'],
                ['sanctuary', true, 'sanctuaire-public'],
                ['sanctuary', false, 'sanctuaire-brouillon'],
            ] as [$section, $published, $suffix]) {
                $article = (new Article())
                    ->setSection($section)
                    ->setTitle($prefix.'-'.$suffix)
                    ->setSlug($prefix.'-'.$suffix)
                    ->setContent('<p onclick="alert(1)">Texte du test.</p><script>alert(1)</script>')
                    ->setCategory('Test')
                    ->setAuthorName('Test')
                    ->setAuthor($author)
                    ->setCreatedAt(new \DateTimeImmutable())
                    ->setIsPublished($published);

                $em->persist($article);
            }

            $em->flush();

            $client->request('GET', '/blog');
            self::assertResponseIsSuccessful();
            self::assertSelectorExists('header nav a[href="/soins"]');
            self::assertSelectorNotExists('header nav a[href="/admin/soins"]');
            self::assertSelectorExists('footer nav a[href="/blog"]');
            self::assertSelectorTextContains('main', $prefix.'-blog-public');
            self::assertSelectorTextNotContains('main', $prefix.'-blog-brouillon');
            self::assertSelectorTextNotContains('main', $prefix.'-sanctuaire-public');

            $client->request('GET', '/sanctuaire');
            self::assertResponseIsSuccessful();
            self::assertSelectorTextContains('main', $prefix.'-sanctuaire-public');
            self::assertSelectorTextNotContains('main', $prefix.'-sanctuaire-brouillon');
            self::assertSelectorTextNotContains('main', $prefix.'-blog-public');

            foreach ([
                '/blog/'.$prefix.'-blog-brouillon',
                '/sanctuaire/'.$prefix.'-sanctuaire-brouillon',
                '/blog/'.$prefix.'-sanctuaire-public',
                '/sanctuaire/'.$prefix.'-blog-public',
            ] as $url) {
                $client->request('GET', $url);
                self::assertResponseStatusCodeSame(404);
            }

            $client->request('GET', '/blog/'.$prefix.'-blog-public');
            self::assertResponseIsSuccessful();
            self::assertSelectorTextContains('main', 'Texte du test.');
            self::assertSelectorNotExists('main script');
            self::assertSelectorNotExists('main [onclick]');

            $client->request('GET', '/recherche', ['q' => $prefix]);
            self::assertResponseIsSuccessful();
            self::assertSelectorExists('a[href="/blog/'.$prefix.'-blog-public"]');
            self::assertSelectorExists('a[href="/sanctuaire/'.$prefix.'-sanctuaire-public"]');
            self::assertSelectorTextNotContains('main', $prefix.'-blog-brouillon');
            self::assertSelectorTextNotContains('main', $prefix.'-sanctuaire-brouillon');

        } finally {
            $db->executeStatement(
                'DELETE FROM article WHERE slug LIKE ?',
                [$prefix.'-%'],
            );
            $db->executeStatement(
                'DELETE FROM "user" WHERE email = ?',
                [$email],
            );
        }
    }
}
