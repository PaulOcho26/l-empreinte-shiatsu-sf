<?php

use App\Command\AdminPasswordPrompt;
use App\Command\CreateAdminCommand;
use App\Entity\User;
use App\Repository\UserRepository;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\MockObject\Generator\Generator;
use Symfony\Component\Console\Application;
use Symfony\Component\PasswordHasher\Hasher\PasswordHasherFactory;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasher;
use Symfony\Component\Validator\Validation;

require dirname(__DIR__, 2).'/vendor/autoload.php';

$mocks = new Generator();
$users = $mocks->testDouble(UserRepository::class, false, callOriginalConstructor: false);
$em = $mocks->testDouble(EntityManagerInterface::class, false);
$em->method('flush')->willReturnCallback(static function (): void {
    echo "Persistence atteinte\n";
});
$hasher = new UserPasswordHasher(new PasswordHasherFactory([User::class => ['algorithm' => 'bcrypt', 'cost' => 4]]));
$application = new Application();
$application->addCommand(new CreateAdminCommand($users, $em, Validation::createValidator(), $hasher, new AdminPasswordPrompt(), false));
$application->run();
