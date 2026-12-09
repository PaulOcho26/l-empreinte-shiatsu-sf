<?php

namespace App\Tests\GiftCard;

use App\Service\GiftCard\Stripe\StripeCheckoutClient;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use App\Service\GiftCard\Stripe\StripeConfiguration;
use Stripe\ApiRequestor;
use Stripe\HttpClient\ClientInterface;
use Stripe\Webhook;

final class StripeCheckoutClientTest extends TestCase
{
    public function testRejectsLiveKeysBeforeAnySdkCall(): void
    {
        $checkout = new StripeCheckoutClient(new StripeConfiguration('test', 'sk_live_fixture', '', ''));

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('incompatible avec le mode configuré');
        $checkout->retrieve('cs_test_fixture');
    }

    #[DataProvider('signatures')]
    public function testOfficialVerifierAuthenticatesTheExactPayload(string $scenario): void
    {
        if (!class_exists(Webhook::class)) {
            self::markTestSkipped('Le SDK Stripe verrouillé par Composer doit être installé.');
        }

        $secret = 'whsec_'.bin2hex(random_bytes(16));
        $checkout = new StripeCheckoutClient(new StripeConfiguration('test', '', $secret, ''));
        $payload = '{"id":"evt_fixture","object":"event","type":"checkout.session.completed","livemode":false}';
        $timestamp = time() - ($scenario === 'stale' ? 3600 : 0);
        $signature = 't='.$timestamp.',v1='.hash_hmac('sha256', $timestamp.'.'.$payload, $secret);
        if ($scenario !== 'valid') {
            $this->expectException(\InvalidArgumentException::class);
        }

        $event = $checkout->verifyEvent($scenario === 'altered' ? $payload.' ' : $payload, $signature);
        self::assertSame('evt_fixture', $event['id']);
        self::assertFalse($event['livemode']);
    }

    public function testCrossedWebhookSecretFailsVerification(): void
    {
        $checkout = new StripeCheckoutClient(new StripeConfiguration('live', '', 'whsec_fixturelive', ''));
        $payload = '{"id":"evt_fixture","object":"event","type":"checkout.session.completed","livemode":true}';
        $timestamp = time();
        $signature = 't='.$timestamp.',v1='.hash_hmac('sha256', $timestamp.'.'.$payload, 'whsec_fixturetest');

        $this->expectException(\InvalidArgumentException::class);
        $checkout->verifyEvent($payload, $signature);
    }

    #[DataProvider('modes')]
    public function testSdkUsesEndiveAndModeSpecificRefundIdempotency(string $mode): void
    {
        $http = $this->createMock(ClientInterface::class);
        $http->expects(self::once())->method('request')->willReturnCallback(static function (
            string $method, string $url, array $headers, array $parameters
        ) use ($mode): array {
            self::assertSame('post', $method);
            self::assertSame('https://api.stripe.com/v1/refunds', $url);
            self::assertContains('Stripe-Version: 2026-11-18.endive', $headers);
            self::assertTrue(in_array('Authorization: Bearer rk_'.$mode.'_fixture', $headers, true));
            self::assertContains('Idempotency-Key: gift-card-refund-'.$mode.'-attempt', $headers);
            self::assertSame(['gift_card_refund' => 'attempt'], $parameters['metadata']);

            return ['{"id":"re_fixture","object":"refund","payment_intent":"pi_fixture","currency":"eur","amount":8550,"status":"succeeded"}', 200, []];
        });
        $previous = ApiRequestor::httpClient();
        ApiRequestor::setHttpClient($http);
        try {
            $checkout = new StripeCheckoutClient(new StripeConfiguration($mode, 'rk_'.$mode.'_fixture', '', ''));
            self::assertSame('re_fixture', $checkout->createRefund('pi_fixture', 8550, 'attempt')['id']);
        } finally {
            ApiRequestor::setHttpClient($previous);
        }
    }

    public function testRefundListUsesThePaymentIntentOnEveryPage(): void
    {
        $http = $this->createMock(ClientInterface::class);
        $pages = 0;
        $http->expects(self::exactly(2))->method('request')->willReturnCallback(static function (
            string $method, string $url, array $headers, array $parameters
        ) use (&$pages): array {
            self::assertSame('get', $method);
            self::assertSame('https://api.stripe.com/v1/refunds', $url);
            self::assertSame('pi_sample', $parameters['payment_intent']);
            self::assertSame(100, $parameters['limit']);
            self::assertSame($pages === 0 ? null : 're_one', $parameters['starting_after'] ?? null);
            $id = $pages++ === 0 ? 're_one' : 're_two';

            return [json_encode([
                'object' => 'list', 'url' => '/v1/refunds', 'has_more' => $pages === 1,
                'data' => [GiftCardCheckoutTest::refund($id, 1000, 'succeeded') + ['object' => 'refund']],
            ], JSON_THROW_ON_ERROR), 200, []];
        });
        $previous = ApiRequestor::httpClient();
        ApiRequestor::setHttpClient($http);
        try {
            $checkout = new StripeCheckoutClient(GiftCardCheckoutTest::configuration());
            self::assertSame(['re_one', 're_two'], array_column(iterator_to_array($checkout->listRefunds('pi_sample')), 'id'));
        } finally {
            ApiRequestor::setHttpClient($previous);
        }
    }

    public static function modes(): iterable
    {
        yield ['test'];
        yield ['live'];
    }

    public static function signatures(): iterable
    {
        yield ['valid'];
        yield ['altered'];
        yield ['stale'];
    }
}
