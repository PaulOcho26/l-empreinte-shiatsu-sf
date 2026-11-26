<?php

namespace App\Tests\GiftCard;

use App\Entity\GiftCard;
use App\Service\GiftCard\GiftCardPdf;
use App\Service\GiftCard\GiftCardService;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bridge\Twig\Mime\BodyRenderer;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;
use Symfony\Component\Validator\Validator\ValidatorInterface;
use Twig\Environment;

final class GiftCardPagesTest extends WebTestCase
{
    public function testGuestCanOpenFormAndInvalidAmountIsRejected(): void
    {
        $client = self::createClient();
        $crawler = $client->request('GET', '/cartes-cadeaux');

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('h1', 'Offrir une carte cadeau');
        self::assertSelectorExists('input[name="gift_card[_token]"]');

        $form = $crawler->selectButton('Recevoir ma carte cadeau')->form([
            'gift_card[amount]' => '0,00',
            'gift_card[purchaserName]' => 'Camille',
            'gift_card[purchaserEmail]' => 'camille@example.com',
            'gift_card[recipientName]' => 'Éléonore',
        ]);
        $client->submit($form, serverParameters: ['HTTP_ORIGIN' => 'http://localhost']);

        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('main', 'Saisissez un montant positif');
        self::assertSelectorTextNotContains('main', 'jeton CSRF');
    }

    public function testGuestSubmissionQueuesEmailThroughMessenger(): void
    {
        $client = self::createClient();
        $client->disableReboot();
        $container = self::getContainer();
        $transport = new InMemoryTransport();
        $container->set('messenger.transport.async', $transport);

        $entityManager = $this->createMock(EntityManagerInterface::class);
        $entityManager->expects(self::once())->method('persist')->with(self::callback(static function (GiftCard $card): bool {
            return $card->getPurchaser() === null
                && $card->getAmount() === '0.01'
                && $card->getMessage() === null;
        }));
        $entityManager->expects(self::once())->method('wrapInTransaction')
            ->willReturnCallback(static fn (callable $transaction) => $transaction());

        $container->set(GiftCardService::class, new GiftCardService(
            $entityManager,
            $container->get(ValidatorInterface::class),
            $container->get(GiftCardPdf::class),
            $container->get(MailerInterface::class),
            365,
        ));

        $crawler = $client->request('GET', '/cartes-cadeaux');
        $form = $crawler->selectButton('Recevoir ma carte cadeau')->form([
            'gift_card[amount]' => '0,01',
            'gift_card[purchaserName]' => 'Camille',
            'gift_card[purchaserEmail]' => 'camille@example.com',
            'gift_card[recipientName]' => 'Éléonore',
        ]);
        $client->submit($form, serverParameters: ['HTTP_ORIGIN' => 'http://localhost']);

        self::assertResponseRedirects('/cartes-cadeaux', 303);
        self::assertCount(1, $transport->getSent());
        $email = $transport->getSent()[0]->getMessage()->getMessage();
        (new BodyRenderer($container->get(Environment::class)))->render($email);
        self::assertSame('camille@example.com', $email->getTo()[0]->getAddress());
        self::assertStringContainsString('Éléonore', $email->getHtmlBody());
        self::assertStringStartsWith('%PDF-', $email->getAttachments()[0]->getBody());

        $client->followRedirect();
        self::assertSelectorTextContains('.flash-message', 'Votre carte cadeau a été créée.');
    }

    public function testAdminListRequiresAuthentication(): void
    {
        $client = self::createClient();
        $client->request('GET', '/admin/cartes-cadeaux');

        self::assertResponseRedirects('/');
    }
}
