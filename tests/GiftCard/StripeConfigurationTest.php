<?php

namespace App\Tests\GiftCard;

use App\Enum\StripeMode;
use App\Service\GiftCard\Stripe\StripeConfiguration;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class StripeConfigurationTest extends TestCase
{
    public function testModeAndSalesAreIndependent(): void
    {
        self::assertTrue((new StripeConfiguration('test', '', '', ''))->acceptsNewPurchases());
        self::assertFalse((new StripeConfiguration('live', '', '', ''))->acceptsNewPurchases());
        self::assertTrue((new StripeConfiguration('live', '', '', '', '1'))->acceptsNewPurchases());
    }

    public function testLegacyVariablesAreOnlyUsedInTest(): void
    {
        $test = new StripeConfiguration('test', '', '', '', '0', 'rk_test_fixture', 'whsec_fixture', 'http://localhost:8000/');
        $live = new StripeConfiguration('live', 'rk_live_fixture', '', 'https://cartes.example.test', '0', 'rk_test_fixture', 'whsec_fixture');

        self::assertSame(StripeMode::TEST, $test->mode);
        self::assertTrue($test->apiKey() === 'rk_test_fixture');
        self::assertTrue($test->webhookSecret() === 'whsec_fixture');
        self::assertSame('http://localhost:8000', $test->returnBaseUrl());
        self::assertSame(StripeMode::LIVE, $live->mode);
        self::assertTrue($live->apiKey() === 'rk_live_fixture');
        $this->expectException(\LogicException::class);
        $live->webhookSecret();
    }

    #[DataProvider('invalidConfigurations')]
    public function testInvalidConfigurationFailsClosed(string $mode, string $key, string $secret, string $url, string $flag, string $validate): void
    {
        $this->expectException(\LogicException::class);
        $configuration = new StripeConfiguration($mode, $key, $secret, $url, $flag);
        $configuration->$validate();
    }

    public static function invalidConfigurations(): iterable
    {
        yield 'unset mode' => ['', '', '', '', '0', 'apiKey'];
        yield 'unknown mode' => ['production', '', '', '', '0', 'apiKey'];
        yield 'ambiguous flag' => ['live', '', '', '', 'true', 'apiKey'];
        yield 'test key in live' => ['live', 'rk_test_fixture', '', '', '0', 'apiKey'];
        yield 'publishable key' => ['test', 'pk_test_fixture', '', '', '0', 'apiKey'];
        yield 'missing key' => ['live', '', '', '', '0', 'apiKey'];
        yield 'API key used as signing secret' => ['test', '', 'sk_test_fixture', '', '0', 'webhookSecret'];
        yield 'insecure live origin' => ['live', '', '', 'http://localhost:8000', '0', 'returnBaseUrl'];
        yield 'loopback live origin' => ['live', '', '', 'https://127.0.0.1', '0', 'returnBaseUrl'];
        yield 'return origin with path' => ['test', '', '', 'https://cartes.example.test/checkout', '0', 'returnBaseUrl'];
    }
}
