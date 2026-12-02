<?php

namespace Tests\Unit;

use App\Providers\MidtransServiceProvider;
use Midtrans\Config as MidtransConfig;
use Tests\TestCase;

class MidtransServiceProviderTest extends TestCase
{
    public function test_provider_applies_laravel_configuration_to_midtrans_sdk(): void
    {
        $original = [
            'server_key' => MidtransConfig::$serverKey,
            'client_key' => MidtransConfig::$clientKey,
            'is_production' => MidtransConfig::$isProduction,
            'is_sanitized' => MidtransConfig::$isSanitized,
            'is_3ds' => MidtransConfig::$is3ds,
        ];

        try {
            config([
                'midtrans.server_key' => 'SB-Mid-server-test',
                'midtrans.client_key' => 'SB-Mid-client-test',
                'midtrans.is_production' => false,
                'midtrans.is_sanitized' => true,
                'midtrans.is_3ds' => true,
            ]);

            (new MidtransServiceProvider($this->app))->boot();

            $this->assertSame('SB-Mid-server-test', MidtransConfig::$serverKey);
            $this->assertSame('SB-Mid-client-test', MidtransConfig::$clientKey);
            $this->assertFalse(MidtransConfig::$isProduction);
            $this->assertTrue(MidtransConfig::$isSanitized);
            $this->assertTrue(MidtransConfig::$is3ds);
        } finally {
            MidtransConfig::$serverKey = $original['server_key'];
            MidtransConfig::$clientKey = $original['client_key'];
            MidtransConfig::$isProduction = $original['is_production'];
            MidtransConfig::$isSanitized = $original['is_sanitized'];
            MidtransConfig::$is3ds = $original['is_3ds'];
        }
    }
}