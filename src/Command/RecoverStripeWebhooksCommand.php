<?php

namespace App\Command;

use App\Service\GiftCard\Stripe\StripeCheckoutClient;
use App\Service\GiftCard\Stripe\StripeWebhookIngress;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'app:stripe:recover-events', description: 'Récupère les événements cartes cadeaux depuis l’API Stripe du mode configuré.')]
final class RecoverStripeWebhooksCommand extends Command
{
    public function __construct(private readonly StripeCheckoutClient $stripe, private readonly StripeWebhookIngress $ingress)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('hours', null, InputOption::VALUE_REQUIRED, 'Fenêtre de recherche en heures', '24')
            ->addOption('until', null, InputOption::VALUE_REQUIRED, 'Fin exclusive de la fenêtre, timestamp Unix (par défaut : maintenant)')
            ->addOption('limit', null, InputOption::VALUE_REQUIRED, 'Nombre maximal d’événements à examiner', '500');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $until = filter_var($input->getOption('until') ?? time(), FILTER_VALIDATE_INT);
        $hours = filter_var($input->getOption('hours'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 720]]);
        $limit = filter_var($input->getOption('limit'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 2000]]);
        if ($until === false || $hours === false || $limit === false || $until <= time() - 30 * 86400 || $until > time()) {
            $output->writeln('<error>Utilisez une fenêtre valide située dans les 30 derniers jours.</error>');

            return Command::INVALID;
        }

        $from = max($until - $hours * 3600, time() - 30 * 86400);
        $added = 0;
        $seen = 0;
        $rejected = 0;
        try {
            foreach ($this->stripe->listWebhookEvents($from, $until) as $event) {
                if ($seen >= $limit) {
                    $output->writeln(sprintf('<error>Limite atteinte après %d enregistrement(s). Fractionnez la fenêtre et relancez.</error>', $added));

                    return Command::FAILURE;
                }
                ++$seen;
                try {
                    $added += (int) $this->ingress->recordAuthenticated($event);
                } catch (\InvalidArgumentException) {
                    ++$rejected;
                }
            }
        } catch (\Throwable) {
            $output->writeln(sprintf('<error>Récupération interrompue après %d enregistrement(s). La même fenêtre peut être rejouée.</error>', $added));

            return Command::FAILURE;
        }
        $output->writeln(sprintf('%d événement(s) examiné(s), %d enregistré(s), %d rejeté(s).', $seen, $added, $rejected));

        return $rejected === 0 ? Command::SUCCESS : Command::FAILURE;
    }
}
