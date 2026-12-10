<?php

namespace App\Tests\Security;

use App\Entity\User;
use App\Repository\AppointmentRepository;
use App\Repository\UserRepository;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Symfony\Component\Uid\Uuid;

final class AdminAccessTest extends WebTestCase
{
    private const PASSWORD = 'test-password-for-http-only!';

    public function testAdministratorCanLogInAndLogOut(): void
    {
        $client = $this->browser('ROLE_ADMIN');

        $this->login($client, self::PASSWORD);
        self::assertResponseRedirects('/admin');
        $client->followRedirect();
        self::assertResponseIsSuccessful();

        $client->request('GET', '/logout');
        self::assertResponseStatusCodeSame(403);

        $crawler = $client->request('GET', '/admin');
        self::assertResponseIsSuccessful();
        $link = $crawler->selectLink('Déconnexion')->link();
        $client->request('GET', $link->getUri(), server: ['HTTP_ORIGIN' => 'http://localhost']);
        self::assertResponseRedirects('/');
        $client->request('GET', '/admin');
        self::assertResponseRedirects('/');
    }

    public function testPatientCanLogInButCannotAccessAdministration(): void
    {
        $client = $this->browser('ROLE_USER');

        $this->login($client, self::PASSWORD);
        self::assertResponseRedirects('/');
        $client->request('GET', '/admin');
        self::assertResponseRedirects('/');
    }

    #[DataProvider('invalidLoginAttempts')]
    public function testInvalidLoginLeavesAdministrationInaccessible(string $password, bool $validCsrf): void
    {
        $client = $this->browser('ROLE_ADMIN');

        $this->login($client, $password, $validCsrf);
        self::assertResponseRedirects('/login');
        $client->request('GET', '/admin');
        self::assertResponseRedirects('/');
    }

    public static function invalidLoginAttempts(): iterable
    {
        yield 'wrong password' => ['wrong-password', true];
        yield 'invalid CSRF' => [self::PASSWORD, false];
    }

    private function browser(string $role): KernelBrowser
    {
        $client = self::createClient();
        $client->disableReboot();
        $container = self::getContainer();

        $user = (new User())
            ->setEmail('account@example.test')
            ->setFirstName('Test')
            ->setLastName('Account')
            ->setWallet('0.00')
            ->setRoles([$role]);
        (new \ReflectionProperty(User::class, 'id'))->setValue($user, Uuid::v7());
        $user->setPassword($container->get(UserPasswordHasherInterface::class)->hashPassword($user, self::PASSWORD));

        $users = $this->createStub(UserRepository::class);
        $users->method('findOneBy')->willReturnCallback(static fn (array $criteria): ?User => ($criteria['email'] ?? null) === $user->getEmail() ? $user : null);
        $users->method('find')->willReturnCallback(static fn (array $id): ?User => (string) $id['id'] === (string) $user->getId() ? $user : null);
        $container->set(UserRepository::class, $users);

        $appointments = $this->createStub(AppointmentRepository::class);
        $appointments->method('findBy')->willReturn([]);
        $container->set(AppointmentRepository::class, $appointments);

        return $client;
    }

    private function login(KernelBrowser $client, string $password, bool $validCsrf = true): void
    {
        $form = $client->request('GET', '/login')->filter('main form')->form([
            'email' => 'account@example.test',
            'password' => $password,
        ]);
        if (!$validCsrf) {
            $form['_csrf_token'] = 'invalid';
        }
        $client->submit($form, serverParameters: ['HTTP_ORIGIN' => 'http://localhost']);
    }
}
