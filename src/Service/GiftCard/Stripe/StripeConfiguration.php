<?php

namespace App\Service\GiftCard\Stripe;

use App\Enum\StripeMode;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

final class StripeConfiguration
{
    public readonly StripeMode $mode;

    public function __construct(
        #[Autowire('%env(STRIPE_MODE)%')]
        string $mode,
        #[\SensitiveParameter]
        #[Autowire('%env(STRIPE_SECRET_KEY)%')]
        private readonly string $apiKey,
        #[\SensitiveParameter]
        #[Autowire('%env(STRIPE_WEBHOOK_SECRET)%')]
        private readonly string $webhookSecret,
        #[Autowire('%env(STRIPE_RETURN_BASE_URL)%')]
        private readonly string $baseUrl,
        #[Autowire('%env(STRIPE_LIVE_PURCHASES_ENABLED)%')]
        string $livePurchasesEnabled = '0',
        #[\SensitiveParameter]
        #[Autowire('%env(STRIPE_TEST_SECRET_KEY)%')]
        private readonly string $legacyTestApiKey = '',
        #[\SensitiveParameter]
        #[Autowire('%env(STRIPE_TEST_WEBHOOK_SECRET)%')]
        private readonly string $legacyTestWebhookSecret = '',
        #[Autowire('%env(STRIPE_TEST_RETURN_BASE_URL)%')]
        private readonly string $legacyTestBaseUrl = '',
    ) {
        $this->mode = StripeMode::tryFrom($mode) ?? throw new \LogicException('Le mode Stripe doit être test ou live.');
        $this->livePurchasesEnabled = match ($livePurchasesEnabled) {
            '0' => false,
            '1' => true,
            default => throw new \LogicException('STRIPE_LIVE_PURCHASES_ENABLED doit valoir 0 ou 1.'),
        };
    }

    private readonly bool $livePurchasesEnabled;

    public function acceptsNewPurchases(): bool
    {
        return !$this->mode->isLive() || $this->livePurchasesEnabled;
    }

    public function apiKey(): string
    {
        $key = $this->testFallback($this->apiKey, $this->legacyTestApiKey);
        if (!preg_match('/\A(?:sk|rk)_'.$this->mode->value.'_[A-Za-z0-9]+\z/', $key)) {
            throw new \LogicException('La clé Stripe est absente ou incompatible avec le mode configuré.');
        }

        return $key;
    }

    public function webhookSecret(): string
    {
        $secret = $this->testFallback($this->webhookSecret, $this->legacyTestWebhookSecret);
        if (!preg_match('/\Awhsec_[A-Za-z0-9]+\z/', $secret)) {
            throw new \LogicException('Le secret du webhook Stripe est absent ou invalide.');
        }

        return $secret;
    }

    public function returnBaseUrl(?string $override = null): string
    {
        $configuredBase = $override ?? $this->testFallback($this->baseUrl, $this->legacyTestBaseUrl);
        $base = rtrim($configuredBase, '/');
        $origin = $this->mode->isLive()
            ? 'https://[a-zA-Z0-9.-]+'
            : '(?:https://[a-zA-Z0-9.-]+|http://(?:localhost|127\.0\.0\.1))';

        if (!preg_match('#\A'.$origin.'(?::[0-9]+)?\z#', $base)
            || filter_var($base, FILTER_VALIDATE_URL) === false
            || ($this->mode->isLive() && in_array(
                strtolower((string) parse_url($base, PHP_URL_HOST)),
                ['localhost', '127.0.0.1'],
                true
            ))) {
            throw new \LogicException('L’origine de retour Stripe est invalide pour le mode configuré.');
        }

        return $base;
    }

    private function testFallback(string $value, string $legacy): string
    {
        return $value === '' && $this->mode === StripeMode::TEST ? $legacy : $value;
    }
}
