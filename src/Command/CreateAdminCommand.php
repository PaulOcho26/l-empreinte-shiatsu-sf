<?php

namespace App\Command;

use App\Entity\User;
use App\Repository\UserRepository;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Question\Question;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\Validator\ValidatorInterface;

#[AsCommand(name: 'app:create-admin', description: 'Crée un compte administrateur dans un terminal interactif.')]
final class CreateAdminCommand extends Command
{
    public function __construct(
        private readonly UserRepository $users,
        private readonly EntityManagerInterface $entityManager,
        private readonly ValidatorInterface $validator,
        private readonly UserPasswordHasherInterface $hasher,
        private readonly AdminPasswordPrompt $passwordPrompt,
        #[Autowire('%kernel.debug%')]
        private readonly bool $debug,
    ) {
        parent::__construct();
    }

    public function getSubscribedSignals(): array
    {
        return AdminPasswordPrompt::interruptSignals();
    }

    public function handleSignal(int $signal, int|false $previousExitCode = 0): int
    {
        $this->passwordPrompt->restore();

        return 128 + $signal;
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = (new SymfonyStyle($input, $output))->getErrorStyle();

        if ($this->debug || $output->getVerbosity() <= OutputInterface::VERBOSITY_QUIET || !$this->passwordPrompt->isAvailable($input)) {
            $io->error('Cette commande requiert un terminal interactif compatible et APP_DEBUG=0.');

            return self::INVALID;
        }

        try {
            $email = $this->ask($io, 'Adresse e-mail', [new Assert\NotBlank(), new Assert\Email(), new Assert\Length(max: 180)]);
            $firstName = $this->ask($io, 'Prénom', [new Assert\NotBlank(), new Assert\Length(max: 100)]);
            $lastName = $this->ask($io, 'Nom', [new Assert\NotBlank(), new Assert\Length(max: 100)]);
        } catch (\Exception) {
            $io->error('Identité invalide ou saisie interrompue.');

            return self::INVALID;
        }

        try {
            if ($this->users->hasEmailIgnoringCase($email)) {
                $io->error('Cette adresse correspond déjà à un compte.');

                return self::FAILURE;
            }
        } catch (\Exception) {
            $io->error('Impossible de vérifier la disponibilité de l’adresse.');

            return self::FAILURE;
        }

        try {
            [$password, $confirmation] = $this->passwordPrompt->readPair($io);
            $valid = $password === $confirmation && $this->isValidPassword($password);
        } catch (\Exception) {
            $io->error('Saisie confidentielle impossible, interrompue ou trop longue.');

            return self::INVALID;
        } finally {
            unset($confirmation);
        }

        if (!$valid) {
            $io->error('Les deux saisies doivent correspondre et le mot de passe doit être robuste et comporter au moins 12 caractères.');

            return self::INVALID;
        }

        try {
            $user = (new User())
                ->setEmail($email)
                ->setFirstName($firstName)
                ->setLastName($lastName)
                ->setRoles(['ROLE_ADMIN'])
                ->setWallet('0.00');
            $user->setPassword($this->hasher->hashPassword($user, $password));
            unset($password);

            $this->entityManager->persist($user);
            $this->entityManager->flush();
        } catch (UniqueConstraintViolationException) {
            $io->error('Conflit d’unicité lors de la création du compte.');

            return self::FAILURE;
        } catch (\Exception) {
            $io->error('Création non confirmée. Vérifiez la base avant de relancer la commande.');

            return self::FAILURE;
        }

        $io->success('Compte administrateur créé.');

        return self::SUCCESS;
    }

    /** @param list<Assert\NotBlank|Assert\Email|Assert\Length> $constraints */
    private function ask(SymfonyStyle $io, string $label, array $constraints): string
    {
        $answer = $io->askQuestion(new Question($label));
        if (!\is_string($answer) || 0 !== preg_match('/\p{Cc}/u', $answer) || 1 !== preg_match('/\S/u', $answer)
            || \count($this->validator->validate($answer, $constraints)) > 0) {
            throw new \InvalidArgumentException();
        }

        return $answer;
    }

    private function isValidPassword(#[\SensitiveParameter] string $password): bool
    {
        return 1 === preg_match('/\A[^\p{Cc}]*\z/u', $password)
            && 0 === \count($this->validator->validate($password, [
                new Assert\NotBlank(normalizer: 'trim'),
                new Assert\Length(max: AdminPasswordPrompt::MAX_BYTES, countUnit: Assert\Length::COUNT_BYTES),
                new Assert\Length(min: 12),
                new Assert\PasswordStrength(),
            ]));
    }
}
