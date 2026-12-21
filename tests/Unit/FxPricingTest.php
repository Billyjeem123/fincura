<?php

namespace Tests\Unit;

use App\Helpers\Utility;
use App\Services\UsdtConversionService;
use Tests\TestCase;

class FxPricingTest extends TestCase
{
    /**
     * Test A — NGN -> USDT (BUY)
     * Provider rate: 1468.00 | BUY markup: +1.50% | Customer rate: 1490.02
     * For NGN = 100,000:
     *   Expected USDT ≈ 67.113865 (MUST NOT credit 68.119891 from raw provider rate)
     *   Expected BillVault revenue ≈ ₦1,476.85
     */
    public function test_ngn_to_usdt_buy_uses_full_precision_customer_rate_and_computes_revenue(): void
    {
        $customerRate = Utility::getAppBuyRate('1468.00', '1.50');
        $this->assertSame('1490.02', $customerRate);

        $service = new class extends UsdtConversionService {
            public function getExchangeRate(string $from, string $to): array
            {
                return [
                    'success' => true,
                    'message' => 'ok',
                    'data'    => [
                        'from'           => 'NGN',
                        'to'             => 'USD',
                        'direction'      => 'NGN_TO_USDT',
                        'provider'       => 'Strowallet',
                        'provider_rate'  => '1468.00',
                        'customer_rate'  => Utility::getAppBuyRate('1468.00', '1.50'),
                        'markup_percent' => 1.50,
                        'rate'           => Utility::getAppBuyRate('1468.00', '1.50'),
                    ],
                ];
            }
        };

        $quote = $service->getFxQuote('NGN_TO_USDT', '100000');

        $this->assertSame('1468.00', $quote['provider_rate']);
        $this->assertSame('1490.02', $quote['customer_rate']);
        // Exact bcdiv('100000', '1490.02', 8) = 67.11319311 (67.11319311 * 1490.02 = 100,000.00)
        $this->assertSame('67.11319311', $quote['customer_amount']);
        $this->assertNotEqualsWithDelta(68.119891, (float) $quote['customer_amount'], 0.01);

        // provider_equivalent = 67.11319311 * 1468.00 = 98522.16748548 -> revenue ≈ 1477.83
        $this->assertEqualsWithDelta(98522.17, (float) $quote['provider_equivalent'], 0.02);
        $this->assertEqualsWithDelta(1477.83, (float) $quote['billvault_revenue'], 0.02);
    }

    /**
     * Test B — USDT -> NGN (SELL)
     * Provider rate: 1352.80 | SELL markup: -1.20% | Customer rate: 1336.5664
     * For USDT = 100:
     *   Expected NGN payout = ₦133,656.64 (MUST NOT pay ₦135,280 from raw provider rate)
     *   Expected BillVault revenue = ₦1,623.36
     */
    public function test_usdt_to_ngn_sell_uses_full_precision_customer_rate_and_computes_revenue(): void
    {
        $customerRate = Utility::getAppSellRate('1352.80', '1.20');
        $this->assertSame('1336.5664', $customerRate);

        $service = new class extends UsdtConversionService {
            public function getExchangeRate(string $from, string $to): array
            {
                return [
                    'success' => true,
                    'message' => 'ok',
                    'data'    => [
                        'from'           => 'USD',
                        'to'             => 'NGN',
                        'direction'      => 'USDT_TO_NGN',
                        'provider'       => 'Strowallet',
                        'provider_rate'  => '1352.80',
                        'customer_rate'  => Utility::getAppSellRate('1352.80', '1.20'),
                        'markup_percent' => -1.20,
                        'rate'           => Utility::getAppSellRate('1352.80', '1.20'),
                    ],
                ];
            }
        };

        $quote = $service->getFxQuote('USDT_TO_NGN', '100');

        $this->assertSame('1352.80', $quote['provider_rate']);
        $this->assertSame('1336.5664', $quote['customer_rate']);
        $this->assertSame('133656.64', bcadd($quote['customer_amount'], '0', 2));
        $this->assertNotSame('135280.00', bcadd($quote['customer_amount'], '0', 2));

        // provider_equivalent = 100 * 1352.80 = 135280.00 -> revenue = 1623.36
        $this->assertSame('135280.00', bcadd($quote['provider_equivalent'], '0', 2));
        $this->assertSame('1623.36', bcadd($quote['billvault_revenue'], '0', 2));
    }
}
