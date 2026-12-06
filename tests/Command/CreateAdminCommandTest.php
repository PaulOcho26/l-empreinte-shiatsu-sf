<?php

namespace App\Tests\Command;

use App\Command\AdminPasswordPrompt;
use App\Command\CreateAdminCommand;
use App\Entity\User;
use App\Repository\UserRepository;
use Doctrine\DBAL\Driver\PDO\Exception as DriverException;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\PasswordHasher\Hasher\PasswordHasherFactory;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasher;
use Symfony\Component\Validator\Validation;

final class CreateAdminCommandTest extends TestCase
{
    private const IDENTITY = [' Admin@Test.example ', ' Émilie ', 'Durand'];
    private const PASSWORD = '  v&8gG,J4eM]rN5jP)Hp  ';

    public function testCreatesOnlyOneNewAdministratorWithSymfonyHash(): void
    {
        $users = $this->createMock(UserRepository::class);
        $users->expects(self::once())->method('hasEmailIgnoringCase')->with('Admin@Test.example')->willReturn(false);
        $em = $this->createMock(EntityManagerInterface::class);
        $hasher = $this->hasher();
        $em->expects(self::once())->method('persist')->willReturnCallback(static function (User $user) use ($hasher): void {
            self::assertSame('Admin@Test.example', $user->getEmail());
            self::assertSame('Émilie', $user->getFirstName());
            self::assertSame('Durand', $user->getLastName());
            self::assertSame(['ROLE_ADMIN', 'ROLE_USER'], $user->getRoles());
            self::assertSame('0.00', $user->getWallet());
            self::assertTrue($hasher->isPasswordValid($user, self::PASSWORD));
            self::assertFalse($hasher->isPasswordValid($user, trim(self::PASSWORD)));
        });
        $em->expects(self::once())->method('flush');

        $tester = $this->runCommand($users, $em, [self::PASSWORD, self::PASSWORD]);
        self::assertSame(Command::SUCCESS, $tester->getStatusCode());
        self::assertStringNotContainsString(self::PASSWORD, $tester->getDisplay());
    }

    #[DataProvider('passwordLengths')]
    public function testSymfonyHasherUsesTheWholePassword(string $algorithm, int $bytes, string $password): void
    {
        self::assertSame($bytes, strlen($password));
        $hasher = $this->hasher($algorithm);
        $em = $this->createMock(EntityManagerInterface::class);
        $em->expects(self::once())->method('persist')->willReturnCallback(static function (User $user) use ($hasher, $password): void {
            $prefix = substr($password, 0, -1);

            self::assertTrue($hasher->isPasswordValid($user, $password));
            self::assertFalse($hasher->isPasswordValid($user, $prefix.'B'));
            self::assertFalse($hasher->isPasswordValid($user, $prefix));
        });
        $em->expects(self::once())->method('flush');

        $tester = $this->runCommand($this->createStub(UserRepository::class), $em, [$password, $password], hasher: $hasher);
        self::assertSame(Command::SUCCESS, $tester->getStatusCode());
    }

    public static function passwordLengths(): iterable
    {
        $source = str_repeat(self::PASSWORD, 4);
        $passwords = [
            72 => substr($source, 0, 71).'A',
            73 => substr($source, 0, 72).'A',
            1024 => substr($source, 0, 73).str_repeat('é', 475).'A',
        ];

        foreach (['auto', 'bcrypt'] as $algorithm) {
            foreach ($passwords as $bytes => $password) {
                yield "$algorithm, $bytes bytes" => [$algorithm, $bytes, $password];
            }
        }
    }

    #[DataProvider('invalidInputs')]
    public function testRejectsInvalidInputBeforePersistence(array $identity, array $passwords): void
    {
        $users = $this->createStub(UserRepository::class);
        $em = $this->createMock(EntityManagerInterface::class);
        $em->expects(self::never())->method('persist');
        $em->expects(self::never())->method('flush');

        self::assertSame(Command::INVALID, $this->runCommand($users, $em, $passwords, $identity)->getStatusCode());
    }

    public static function invalidInputs(): iterable
    {
        yield 'invalid email' => [['not-an-email', 'Émilie', 'Durand'], []];
        yield 'long email' => [[str_repeat('a', 64).'@'.str_repeat('b', 60).'.'.str_repeat('c', 60).'.example', 'Émilie', 'Durand'], []];
        yield 'blank name' => [['admin@test.example', ' ', 'Durand'], []];
        yield 'name too long' => [['admin@test.example', 'Émilie', str_repeat('é', 101)], []];
        yield 'weak password' => [self::IDENTITY, [str_repeat('a', 12), str_repeat('a', 12)]];
        yield 'short password' => [self::IDENTITY, ['?k%5A', '?k%5A']];
        yield 'password too long in bytes' => [self::IDENTITY, [str_repeat('é', 513), str_repeat('é', 513)]];
        yield 'control character' => [self::IDENTITY, [self::PASSWORD."\0", self::PASSWORD."\0"]];
        yield 'different confirmation' => [self::IDENTITY, [self::PASSWORD, trim(self::PASSWORD)]];
        yield 'input interrupted' => [self::IDENTITY, [null]];
    }

    public function testExistingAddressPreventsPasswordPromptAndAnyWrite(): void
    {
        $users = $this->createMock(UserRepository::class);
        $users->expects(self::once())->method('hasEmailIgnoringCase')->with('Admin@Test.example')->willReturn(true);
        $em = $this->createMock(EntityManagerInterface::class);
        $em->expects(self::never())->method('persist');
        $em->expects(self::never())->method('flush');

        $tester = $this->runCommand($users, $em, []);
        self::assertSame(Command::FAILURE, $tester->getStatusCode());
        self::assertStringContainsString('correspond déjà à un compte', $tester->getDisplay());
    }

    public function testUniqueConstraintRaceIsReportedWithoutDriverDetails(): void
    {
        $users = $this->createStub(UserRepository::class);
        $em = $this->createMock(EntityManagerInterface::class);
        $em->expects(self::once())->method('persist');
        $em->expects(self::once())->method('flush')->willThrowException(new UniqueConstraintViolationException(
            DriverException::new(new \PDOException('private driver details')),
            null,
        ));

        $tester = $this->runCommand($users, $em, [self::PASSWORD, self::PASSWORD]);
        self::assertSame(Command::FAILURE, $tester->getStatusCode());
        self::assertStringContainsString('Conflit d’unicité', $tester->getDisplay());
        self::assertStringNotContainsString('private driver details', $tester->getDisplay());
    }

    private function runCommand(
        UserRepository $users,
        EntityManagerInterface $em,
        array $passwords,
        array $identity = self::IDENTITY,
        ?UserPasswordHasher $hasher = null,
    ): CommandTester {
        $prompt = $this->createMock(AdminPasswordPrompt::class);
        $prompt->method('isAvailable')->willReturn(true);
        $prompt->expects([] === $passwords ? self::never() : self::once())
            ->method('readPair')
            ->willReturnCallback(static function () use ($passwords): array {
                if (\count($passwords) !== 2) {
                    throw new \RuntimeException();
                }

                return $passwords;
            });

        $tester = new CommandTester(new CreateAdminCommand($users, $em, Validation::createValidator(), $hasher ?? $this->hasher(), $prompt, false));
        $tester->setInputs($identity);
        $tester->execute([]);

        return $tester;
    }

    private function hasher(string $algorithm = 'bcrypt'): UserPasswordHasher
    {
        return new UserPasswordHasher(new PasswordHasherFactory([User::class => ['algorithm' => $algorithm, 'cost' => 4, 'time_cost' => 3, 'memory_cost' => 10]]));
    }
}
