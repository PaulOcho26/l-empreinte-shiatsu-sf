<?php

namespace App\Tests\Command;

use App\Command\AdminPasswordPrompt;
use App\Command\CreateAdminCommand;
use App\Entity\User;
use App\Repository\UserRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Symfony\Component\Validator\Validator\ValidatorInterface;

final class CreateAdminPersistenceTest extends KernelTestCase
{
    public function testPersistsAnAdministratorAndRejectsAnExistingAddressIgnoringCase(): void
    {
        self::bootKernel();
        $container = self::getContainer();
        $em = $container->get(EntityManagerInterface::class);
        $connection = $em->getConnection();
        $database = $connection->fetchOne('SELECT current_database()');
        self::assertMatchesRegularExpression('/_test[^_]*$/D', $database, 'Use an isolated PostgreSQL test database.');

        $connection->beginTransaction();

        try {
            $email = 'Admin-'.bin2hex(random_bytes(6)).'@example.test';
            $password = 'test!wJ3&s(d4:pX8%L';
            $prompt = $this->createMock(AdminPasswordPrompt::class);
            $prompt->method('isAvailable')->willReturn(true);
            $prompt->expects(self::once())->method('readPair')->willReturn([$password, $password]);
            $hasher = $container->get(UserPasswordHasherInterface::class);
            $users = $container->get(UserRepository::class);

            $command = new CreateAdminCommand($users, $em, $container->get(ValidatorInterface::class), $hasher, $prompt, false);
            $tester = new CommandTester($command);
            $tester->setInputs([$email, 'Émilie', 'Durand']);
            self::assertSame(Command::SUCCESS, $tester->execute([]));
            $em->clear();

            $admin = $users->findOneBy(['email' => $email]);
            self::assertInstanceOf(User::class, $admin);
            self::assertNotNull($admin->getId());
            self::assertSame(['ROLE_ADMIN', 'ROLE_USER'], $admin->getRoles());
            self::assertSame('0.00', $admin->getWallet());
            self::assertTrue($hasher->isPasswordValid($admin, $password));

            $tester = new CommandTester($command);
            $tester->setInputs([strtolower($email), 'Autre', 'Compte']);
            self::assertSame(Command::FAILURE, $tester->execute([]));
            self::assertNull($users->findOneBy(['email' => strtolower($email)]));
            $em->refresh($admin);
            self::assertSame('Émilie', $admin->getFirstName());
            self::assertSame('Durand', $admin->getLastName());
            self::assertTrue($hasher->isPasswordValid($admin, $password));
        } finally {
            $connection->rollBack();
        }
    }
}
