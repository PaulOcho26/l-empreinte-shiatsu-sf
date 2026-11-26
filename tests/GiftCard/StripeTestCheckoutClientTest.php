<?php

namespace App\Tests\GiftCard;

use App\Service\GiftCard\Stripe\StripeTestCheckoutClient;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Stripe\Webhook;

final class StripeTestCheckoutClientTest extends TestCase
{
    public function testRejectsLiveKeysBeforeAnySdkCall(): void
    {
        $checkout = new StripeTestCheckoutClient('sk_live_fixture', '');

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('clé Stripe de test');
        $checkout->retrieve('cs_test_fixture');
    }

    #[DataProvider('signatures')]
    public function testOfficialVerifierAuthenticatesTheExactPayload(string $scenario): void
    {
        if (!class_exists(Webhook::class)) {
            self::markTestSkipped('Le SDK Stripe verrouillé par Composer doit être installé.');
        }

        $secret = 'whsec_'.bin2hex(random_bytes(16));
        $checkout = new StripeTestCheckoutClient('', $secret);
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

    public static function signatures(): iterable
    {
        yield ['valid'];
        yield ['altered'];
        yield ['stale'];
    }
}
