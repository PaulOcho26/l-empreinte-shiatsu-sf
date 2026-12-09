<?php

namespace App\Service\GiftCard\Stripe;

use App\Message\ProcessStripeWebhook;
use Stripe\Exception\ApiErrorException;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\Event\WorkerMessageFailedEvent;

#[AsMessageHandler(fromTransport: 'stripe_webhooks')]
final class StripeWebhookHandler
{
    private const ERROR_CODES = ['stripe_api', 'invalid_data', 'processing_error'];

    public function __construct(
        private readonly StripeWebhookInbox $inbox,
        private readonly GiftCardCheckout $checkout,
        private readonly StripeConfiguration $configuration,
        private readonly StripeNetworkBudget $budget,
    ) {
    }

    public function __invoke(ProcessStripeWebhook $message): void
    {
        if ($message->mode !== $this->configuration->mode) {
            throw new \RuntimeException('invalid_data');
        }

        try {
            $this->budget->run(fn () => $this->inbox->process($message, $this->checkout->processEvent(...)));
        } catch (\Throwable $failure) {
            // Messenger persists exception details. Keep Stripe payloads and API error bodies out of them.
            throw new \RuntimeException(match (true) {
                $failure instanceof ApiErrorException => 'stripe_api',
                $failure instanceof \InvalidArgumentException => 'invalid_data',
                default => 'processing_error',
            });
        }
    }

    #[AsEventListener(priority: -150)]
    public function onFailure(WorkerMessageFailedEvent $event): void
    {
        $message = $event->getEnvelope()->getMessage();
        if (!$message instanceof ProcessStripeWebhook || $event->getReceiverName() !== 'stripe_webhooks'
            || $message->mode !== $this->configuration->mode) {
            return;
        }

        $failure = $event->getThrowable();
        if ($failure instanceof \Symfony\Component\Messenger\Exception\HandlerFailedException) {
            $failure = $failure->getPrevious() ?? $failure;
        }
        $code = $failure->getMessage();
        $this->inbox->recordFailure($message, $event->willRetry(), in_array($code, self::ERROR_CODES, true) ? $code : 'processing_error');
    }
}
