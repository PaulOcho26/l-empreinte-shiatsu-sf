<?php

namespace App\Command;

use App\Service\GiftCard\Stripe\StripeWebhookInbox;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'app:stripe:prune-events', description: 'Applique la rétention des événements Stripe et de leur file d’échec.')]
final class PruneStripeWebhooksCommand extends Command
{
    public function __construct(private readonly StripeWebhookInbox $inbox)
    {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $output->writeln(sprintf('%d événement(s) expiré(s).', $this->inbox->prune()));

        return Command::SUCCESS;
    }
}
