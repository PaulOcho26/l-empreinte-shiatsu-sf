<?php

namespace App\Command;

use App\Message\NotifyGiftCardWithdrawal;
use App\Service\GiftCard\Stripe\StripeConfiguration;
use Doctrine\DBAL\Connection;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Messenger\MessageBusInterface;

#[AsCommand(
    name: 'app:gift-card:retry-withdrawal',
    description: 'Remet en file les notifications manquantes d’une rétractation.',
)]
final class RetryGiftCardWithdrawalCommand extends Command
{
    public function __construct(
        private readonly Connection $db,
        private readonly MessageBusInterface $bus,
        private readonly StripeConfiguration $stripe,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addArgument('id', InputArgument::REQUIRED);
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $id = (string) $input->getArgument('id');

        if (!preg_match('/\A[0-9a-f]{32}\z/', $id)) {
            $output->writeln('<error>Référence invalide.</error>');

            return Command::INVALID;
        }

        $queued = $this->db->transactional(function () use ($id): bool {
            $row = $this->db->fetchAssociative(
                'SELECT acknowledged_at, merchant_notified_at
                 FROM gift_card_withdrawal
                 WHERE id = ? AND mode = ? FOR UPDATE',
                [$id, $this->stripe->mode->value],
            );

            if ($row === false || (
                $row['acknowledged_at'] !== null
                && $row['merchant_notified_at'] !== null
            )) {
                return false;
            }

            $this->bus->dispatch(new NotifyGiftCardWithdrawal($id));

            return true;
        });

        $output->writeln($queued
            ? '<info>Notifications remises en file.</info>'
            : '<comment>Aucune notification à reprendre dans ce mode.</comment>');

        return Command::SUCCESS;
    }
}
