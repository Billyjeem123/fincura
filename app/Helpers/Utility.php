<?php

namespace App\Helpers;

use App\Exceptions\APIException;
use App\Helpers\FraudLogger;
use App\Models\Settings;
use Carbon\Carbon;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;
use Illuminate\Support\Facades\Auth;


class Utility
{
    public static function outputData($boolean, $message, $data, $statusCode): JsonResponse
    {
        return response()->json([
            'status' => $boolean,
            'message' => $message,
            'data' => $data,
            'status_code' => $statusCode
        ], $statusCode);
    }


    public static function token($length = 6): string
    {
        return str_pad(rand(0, pow(10, $length) - 1), $length, '0', STR_PAD_LEFT);
    }


    public static function pin(int $length = 4): string
    {
        $max = pow(10, $length) - 1;
        return str_pad((string)random_int(0, $max), $length, '0', STR_PAD_LEFT);
    }


    public static function getExceptionDetails(Throwable $e): array
    {
        # Log the exception details
        Log::error('Exception occurred', [
            'message' => $e->getMessage(),
            'file' => $e->getFile(),
            'line' => $e->getLine(),
            #'trace' => $e->getTraceAsString(),
        ]);

        return [
            'line' => $e->getLine(),
            'file' => $e->getFile(),
            'code' => $e->getCode(),
            'message' => $e->getMessage()
        ];
    }




    public static function txRef(
        ?string $payment_channel = null,
        ?string $provider = null,
        bool $usePipe = true,
        ?string $extra = null
    ): string {
        $channels = [
            'card' => 'CARD',
            'bank' => 'BANK',
            'bank-transfer' => 'BKTRF',
            'mobile-money' => 'MOBILE',
            'in-app' => 'INAPP',
            'referral' => 'REF',
            'bills' => 'BILL',
            'betting' => 'BET',
            'reverse' => 'REV',
            'virtual' => 'VIRTUAL',
            'sms' => 'SMS',
            'reward' => 'RWD',
            'esim' => 'ESIM',
        ];

        $separator = $usePipe ? '|' : '-';

        $parts = [
            config('app.name'),
            $channels[$payment_channel] ?? 'TRNX',
            substr((string) time(), -4) . Str::upper(Str::random(4)),
        ];

        if ($extra) {
            $parts[] = strtoupper($extra);
        }

        return implode($separator, $parts);
    }

    /**
     * Get app setting by key.
     */
    public static function getSetting(string $key, $default = null)
    {
        return Settings::get($key, $default);
    }

    # You can also add setSetting() if needed
    public static function setSetting(string $key, $value)
    {
        return Settings::set($key, $value);
    }

    public static function getBankLogoByCode($code)
    {
        $banks = json_decode(file_get_contents(public_path('banks.json')), true);
        foreach ($banks as $bank) {
            if ($bank['code'] === $code) {
                return $bank['logo'];
            }
        }

        return "https://nigerianbanks.xyz/logo/default-image.png";
    }


    public static function getBankLogoByName($searchName)
    {
        $banks = json_decode(file_get_contents(public_path('banks.json')), true);
        $searchName = strtolower($searchName);

        foreach ($banks as $bank) {
            $bankName = strtolower($bank['name'] ?? '');

            # Split the bank name into words and check if any match the start of the search
            $bankWords = explode(' ', $bankName);
            if (isset($bankWords[0]) && strpos($searchName, $bankWords[0]) !== false) {
                return $bank['logo'];
            }

            # Optional: check if the searchName contains the first bank word
            if (strpos($bankName, $searchName) !== false) {
                return $bank['logo'];
            }
        }

        # Default image if no match found
        return "https://nigerianbanks.xyz/logo/default-image.png";
    }


    /**
     * Get fee structure with fallback for old format
     *
     * @param string $settingType
     * @return array
     */
    public static function getFeeStructure($settingType)
    {
        $feeConfig = Settings::get($settingType);

        if (!$feeConfig) {
            return [
                'fee_type' => 'fixed',
                'fixed_fee' => 0,
                'percentage_fee' => 0,
                'max_fee' => 0,
            ];
        }

        $config = json_decode($feeConfig, true);

        # Handle old format (just a number)
        if (!is_array($config)) {
            return [
                'fee_type' => 'fixed',
                'fixed_fee' => floatval($feeConfig),
                'percentage_fee' => 0,
                'max_fee' => 0,
            ];
        }

        # Ensure all keys exist, including max_fee
        return [
            'fee_type' => $config['fee_type'] ?? 'fixed',
            'fixed_fee' => floatval($config['fixed_fee'] ?? 0),
            'percentage_fee' => floatval($config['percentage_fee'] ?? 0),
            'max_fee' => isset($config['max_fee']) ? floatval($config['max_fee']) : 0,
        ];
    }

    /**
     * Format fee for display
     *
     * @param string $settingType
     * @return string
     */
    public static function formatFeeDisplay($settingType)
    {
        $structure = self::getFeeStructure($settingType);

        if (!$structure) {
            return 'Not set';
        }

        $feeType = $structure['fee_type'] ?? 'fixed';
        $fixed = floatval($structure['fixed_fee'] ?? 0);
        $percentage = floatval($structure['percentage_fee'] ?? 0);
        $max = floatval($structure['max_fee'] ?? 0);

        // Handle percentage capped explicitly
        if ($feeType === 'percentage_capped') {
            if ($percentage > 0 && $max > 0) {
                return number_format($percentage, 2) . "% (Max $" . number_format($max, 2) . ")";
            } elseif ($percentage > 0) {
                return number_format($percentage, 2) . "%";
            }
            return 'Not set';
        }

        // Standard fee types
        if ($fixed > 0 && $percentage > 0) {
            return "$" . number_format($fixed, 2) . " + " . number_format($percentage, 2) . "%";
        } elseif ($fixed > 0) {
            return "$" . number_format($fixed, 2);
        } elseif ($percentage > 0) {
            return number_format($percentage, 2) . "%";
        }

        return 'Not set';
    }


    /**
     * Calculate fee based on amount and setting type
     *
     * @param float $amount
     * @param string $settingType
     * @return array
     */
    public static function calculateFee($amount, $settingType): array
    {
        $feeConfig = Settings::get($settingType);

        if (!$feeConfig) {
            return [
                'fee' => 0,
                'total' => $amount,
                'breakdown' => [
                    'fixed_fee' => 0,
                    'percentage_fee' => 0,
                    'percentage_amount' => 0,
                    'max_fee' => 0,
                ]
            ];
        }

        $config = json_decode($feeConfig, true);

        # Handle old format (just a number)
        if (!is_array($config)) {
            $fixedFee = floatval($feeConfig);
            return [
                'fee' => $fixedFee,
                'total' => $amount + $fixedFee,
                'breakdown' => [
                    'fixed_fee' => $fixedFee,
                    'percentage_fee' => 0,
                    'percentage_amount' => 0,
                    'max_fee' => 0,
                ]
            ];
        }

        $feeType = $config['fee_type'] ?? 'fixed';
        $fixedFee = floatval($config['fixed_fee'] ?? 0);
        $percentageFee = floatval($config['percentage_fee'] ?? 0);
        $maxFee = isset($config['max_fee']) ? floatval($config['max_fee']) : 0;

        $percentageAmount = 0.0;
        $totalFee = 0.0;

        switch ($feeType) {
            case 'fixed':
                $totalFee = $fixedFee;
                break;

            case 'percentage':
                $percentageAmount = ($amount * $percentageFee) / 100;
                $totalFee = $percentageAmount;
                break;

            case 'fixed_plus_percentage':
                $percentageAmount = ($amount * $percentageFee) / 100;
                $totalFee = $fixedFee + $percentageAmount;
                break;

            case 'percentage_capped':
                $percentageAmount = ($amount * $percentageFee) / 100;
                $calculatedFee = round($percentageAmount, 2);
                if ($maxFee > 0) {
                    $totalFee = min($calculatedFee, $maxFee);
                } else {
                    $totalFee = $calculatedFee;
                }
                break;

            default:
                $totalFee = 0.0;
                break;
        }

        return [
            'fee' => round($totalFee, 2),
            'total' => round($amount + $totalFee, 2),
            'breakdown' => [
                'fixed_fee' => round($fixedFee, 2),
                'percentage_fee' => $percentageFee,
                'percentage_amount' => round($percentageAmount, 2),
                'max_fee' => round($maxFee, 2),
            ]
        ];
    }

    public static function calculateVirtualPrices($amount, $settingKey): string
    {
        $amount = (string) $amount;
        $feeConfig = Settings::get($settingKey);

        if (!$feeConfig) {
            return '0.00';
        }

        $config = json_decode($feeConfig, true);

        if (!is_array($config)) {
            return number_format((float) $feeConfig, 2, '.', '');
        }

        $feeType = $config['fee_type'] ?? '';
        $fixedFee = '0';
        $percentageFee = '0';
        $maxFee = isset($config['max_fee']) ? (string) $config['max_fee'] : '0';

        switch ($feeType) {
            case 'fixed_plus_percentage':
                $fixedFee = (string) ($config['fixed_fee'] ?? 0);
                $percentageFee = (string) ($config['percentage_fee'] ?? 0);
                break;

            case 'fixed_only':
            case 'fixed':
                $fixedFee = (string) ($config['fixed_fee'] ?? 0);
                break;

            case 'percentage_only':
            case 'percentage':
                $percentageFee = (string) ($config['percentage_fee'] ?? $config['percentage'] ?? 0);
                break;

            case 'percentage_capped':
                $percentageFee = (string) ($config['percentage_fee'] ?? 0);
                break;
        }

        # ($amount * $percentageFee) / 100
        $percentageAmount = bcdiv(bcmul($amount, $percentageFee, 8), '100', 8);

        # $fixedFee + $percentageAmount
        $totalFee = bcadd($fixedFee, $percentageAmount, 8);

        # If percentage_capped, apply cap if totalFee exceeds maxFee
        if ($feeType === 'percentage_capped' &&  $maxFee > 0) {
            if (bccomp($totalFee, $maxFee, 8) === 1) {
                $totalFee = $maxFee;
            }
        }

        return number_format((float) $totalFee, 2, '.', '');
    }

    public static function safeDate($date, $format = 'M j, Y')
    {
        if (!$date || $date === '-' || $date === 'N/A') {
            return 'N/A';
        }

        try {
            return \Carbon\Carbon::parse($date)->format($format);
        } catch (\Exception $e) {
            return 'N/A';
        }
    }


    /**
     * Execute wallet operation with distributed lock protection
     *
     * @param callable $callback The operation to execute
     * @param string $operationType Type of operation for logging (e.g., 'transfer', 'vending', 'withdrawal')
     * @param $key
     * @return array
     * @throws LockTimeoutException
     */
    public static function executeWithWalletLock(callable $callback, string $operationType, ?string $correlationId = null): array
    {
        $user = Auth::user();
        if (!$user) {
            return [
                'success' => false,
                'status'  => false,
                'message' => 'Unauthenticated.',
                'data'    => []
            ];
        }

       # 2. Rate limiting — max 5 wallet ops per minute per user
        if (!RateLimiter::attempt("wallet_op_{$user->id}", 5, fn() => true, 60)) {
            FraudLogger::log("[$operationType] Rate limit exceeded for user {$user->id}", [
                'correlation_id' => $correlationId,
            ]);

            return [
                'success' => false,
                'status'  => false,
                'message' => 'Too many requests. Please wait before retrying.',
                'data'    => []
            ];
        }

       # 3. Operation-scoped lock key (not wallet-wide)
        $lockKey = "wallet_lock_{$operationType}_{$user->id}";
        $lock    = Cache::lock($lockKey, 30);

        FraudLogger::log("[$operationType] Attempting lock: {$lockKey}", [
            'correlation_id' => $correlationId,
        ]);

       # 4. Eager-load virtual_accounts to avoid N+1
        $user->loadMissing('virtual_accounts');
        $accountNumber = $user->virtual_accounts->first();

        if (!$accountNumber) {
            return [
                'success' => false,
                'status'  => false,
                'message' => 'Your account is not yet fully set up. Please contact support.',
                'data'    => []
            ];
        }

        try {
           # block(2) throws LockTimeoutException if lock not acquired within 2s
            $lock->block(2);

            FraudLogger::log("[$operationType] Lock acquired for user {$user->id}", [
                'correlation_id' => $correlationId,
            ]);

            $result = $callback();

            FraudLogger::log("[$operationType] Operation completed for user {$user->id}", [
                'correlation_id' => $correlationId,
            ]);

            return self::normalizeWalletResult($result);

        } catch (\Illuminate\Contracts\Cache\LockTimeoutException $e) {
            FraudLogger::log("[$operationType] Lock timeout for user {$user->id}", [
                'correlation_id' => $correlationId,
            ]);

            return [
                'success' => false,
                'status'  => false,
                'message' => 'Wallet is busy. Please try again shortly.',
                'data'    => []
            ];

        } catch (\Exception $e) {
            FraudLogger::error("[$operationType] Operation failed for user {$user->id}", [
                'error'          => $e->getMessage(),
                'correlation_id' => $correlationId,
            ]);

           # 5. Return sanitized error instead of re-throwing naked exception
            return [
                'success' => false,
                'status'  => false,
                'message' => $e->getMessage(),
                'data'    => []
            ];

        } finally {
            optional($lock)->release();

            FraudLogger::log("[$operationType] Lock released for user {$user->id}", [
                'correlation_id' => $correlationId,
            ]);
        }
    }

    /**
     * Normalize wallet operation results so callers can always
     * rely on the `success` key (legacy `status` key is kept for BC).
     */
    public static function normalizeWalletResult(mixed $result): array
    {
        if (!is_array($result)) {
            return [
                'success' => false,
                'status'  => false,
                'message' => 'Unexpected wallet operation result.',
                'data'    => [],
            ];
        }

        if (!array_key_exists('success', $result) && array_key_exists('status', $result)) {
            $result['success'] = (bool) $result['status'];
        }

        if (!array_key_exists('status', $result) && array_key_exists('success', $result)) {
            $result['status'] = (bool) $result['success'];
        }

        return $result;
    }



    public static function ensureIsNotRateLimited()
    {
        $user = Auth::user();

        if (!$user) {
            return;
        }

        $key = 'transfer-attempt:' . $user->id;

        $maxAttempts = 2;   # max transfers
        $decaySeconds = 60;  # per minute

        if (RateLimiter::tooManyAttempts($key, $maxAttempts)) {
            $seconds = RateLimiter::availableIn($key);

            return response()->json([
                'status' => false,
                'message' => "Too many transfer attempts. Please try again in {$seconds} seconds.",
                'data' => [
                    'retry_after' => $seconds
                ]
            ], 429);
        }

        # Record the attempt
        RateLimiter::hit($key, $decaySeconds);
    }

    public static function formatPhone($phone)
    {
        # Remove spaces, dashes, etc.
        $phone = preg_replace('/\D/', '', $phone);

        # If number starts with 0, remove it
        if (str_starts_with($phone, '0')) {
            $phone = substr($phone, 1);
        }

        # If number does not already start with 234, prepend it
        if (!str_starts_with($phone, '234')) {
            $phone = '234' . $phone;
        }

        return $phone;
    }

    public static function externalReference(string $prefix = 'SUBACC'): string
    {
        $date = Carbon::now()->format('Ymd');
        $sequence = str_pad(rand(1, 9999), 4, '0', STR_PAD_LEFT);
        return "{$prefix}-{$date}-{$sequence}";
    }


    /**
     * Buy Rate: Used when a user is converting NGN to USD/USDT (Top-up/Funding)
     * Logic: provider_rate * (1 + buy_markup / 100), preserving full decimal precision
     * (no premature integer truncation per docs/fx-pricing-spec.md).
     */
    public static function getAppBuyRate(?string $providerRateOverride = null, ?string $markupOverride = null): string
    {
        $baseRate = $providerRateOverride !== null ? (string) $providerRateOverride : (string) self::getConversionRate();
        $markup   = $markupOverride !== null ? (string) $markupOverride : (string) Settings::get('buy_rate_markup', '1.50');

        # ($baseRate * $markup) / 100
        $markupAmount = bcdiv(bcmul($baseRate, $markup, 8), '100', 8);

        # $baseRate + $markupAmount (full precision)
        $totalRate = bcadd($baseRate, $markupAmount, 8);

        return self::formatFullPrecisionRate($totalRate);
    }

    /**
     * Sell Rate: Used when a user is converting USD/USDT back to NGN (Withdrawal/Payout)
     * Logic: provider_rate * (1 - sell_markup / 100), preserving full decimal precision
     * (no premature integer truncation per docs/fx-pricing-spec.md).
     */
    public static function getAppSellRate(?string $providerRateOverride = null, ?string $markupOverride = null): string
    {
        $baseRate = $providerRateOverride !== null ? (string) $providerRateOverride : (string) self::getStrowalletSellRate();
        $markup   = $markupOverride !== null ? (string) $markupOverride : (string) Settings::get('sell_rate_markup', '1.20');

        # ($baseRate * $markup) / 100
        $markupAmount = bcdiv(bcmul($baseRate, $markup, 8), '100', 8);

        # $baseRate - $markupAmount (full precision)
        $totalRate = bcsub($baseRate, $markupAmount, 8);

        return self::formatFullPrecisionRate($totalRate);
    }

    /**
     * Trims insignificant trailing zeros while retaining at least 2 decimal places
     * (e.g. 1490.02000000 -> 1490.02, 1336.56640000 -> 1336.5664, 1400.00000000 -> 1400.00).
     */
    private static function formatFullPrecisionRate(string $rate): string
    {
        if (!str_contains($rate, '.')) {
            return $rate . '.00';
        }

        [$whole, $frac] = explode('.', $rate, 2);
        $trimmedFrac    = rtrim($frac, '0');

        if (strlen($trimmedFrac) < 2) {
            $trimmedFrac = str_pad($trimmedFrac, 2, '0', STR_PAD_RIGHT);
        }

        return $whole . '.' . $trimmedFrac;
    }


    // This fetches Strowallet actual market rate and buy rate
    public static function getConversionRate(): string
    {
        return Cache::remember('strowallet_base_rate_ngn_usd_', 60, function () {

            try {
                $response = Http::timeout(15)->get(
                    'https://strowallet.com/api/exchange-rate/NGN/USD/'
                );

                if ($response->successful()) {
                    $rate = data_get($response->json(), 'rate');

                    if (is_numeric($rate) && $rate > 0) {
                        return number_format((float) $rate, 2, '.', '');
                    }
                }

                return number_format(1400, 2, '.', '');

            } catch (\Throwable $e) {
                VirtualLogger::error('Strowallet API failed: ' . $e->getMessage());
                return number_format(1400, 2, '.', '');
            }
        });
    }

    # This fetches Strowallet Sell Rate
    public static function getStrowalletSellRate(): string
    {
        # Reduced to 30 or 60 seconds to stay close to live market volatility
        return Cache::remember('strowallet_base_rate_sell_usd_ngn_', 60, function () {
            try {
                $response = Http::timeout(10)->get('https://strowallet.com/api/exchange-rate/USD/NGN/');

                if ($response->successful()) {
                    # Adjust this key based on Strowallet's actual JSON response structure
                    $rate = data_get($response->json(), 'rate');

                    if (is_numeric($rate) && $rate > 0) {
                        return number_format((float) $rate, 2, '.', '');
                    }
                }

                # Fallback to the last known good rate in Settings if API fails
                $fallbackRate = Settings::get('last_known_market_rate', 1450);
                return number_format((float) $fallbackRate, 2, '.', '');

            } catch (\Throwable $e) {
                VirtualLogger::error('Strowallet API Error: ' . $e->getMessage());
                $fallbackRate = Settings::get('last_known_market_rate', 1450);
                return number_format((float) $fallbackRate, 2, '.', '');
            }
        });
    }

    public static function getIconForServiceType(string $serviceType): string
    {
        $fileName = match (strtolower(trim($serviceType))) {
            'stamp_duty' => 'stamp-duty.png',
            'vat'        => 'vat.png',
            default      => 'charges.png',
        };

        return url("assets/icons/transactions/{$fileName}");
    }


    /**
     * Format numbers cleanly without float precision artifacts.
     *
     * @param float|int|string|null $amount
     * @param string|null $currency
     * @param int|string|null $precision
     * @return float|int|string
     */
    public static function get_amount($amount, ?string $currency = null, $precision = 2)
    {
        if (!is_numeric($amount)) {
            return __("Not Number");
        }

        $decimals = is_numeric($precision) ? (int) $precision : 2;
        $formatted = number_format((float) $amount, $decimals, '.', '');

        if ($currency) {
            return $formatted . " " . $currency;
        }

        return $formatted;
    }

    /**
     * Validate that an external URL uses HTTP(S) and resolves exclusively to public, non-reserved IPs (SSRF protection).
     *
     * @throws \InvalidArgumentException
     */
    public static function assertSafeExternalUrl(string $url): void
    {
        $trimmed = trim($url);
        if ($trimmed === '' || !filter_var($trimmed, FILTER_VALIDATE_URL)) {
            throw new \InvalidArgumentException('Invalid URL provided.');
        }

        $parts = parse_url($trimmed);
        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        $host = strtolower(trim((string) ($parts['host'] ?? ''), '[]'));

        if (!in_array($scheme, ['http', 'https'], true) || $host === '') {
            throw new \InvalidArgumentException('Only valid HTTP/HTTPS URLs are permitted.');
        }

        $blockedHosts = ['localhost', 'metadata.google.internal', 'instance-data', 'ip6-localhost', 'ip6-loopback'];
        if (
            in_array($host, $blockedHosts, true) ||
            str_ends_with($host, '.local') ||
            str_ends_with($host, '.internal') ||
            str_ends_with($host, '.localhost')
        ) {
            throw new \InvalidArgumentException('URL points to a restricted host.');
        }

        $ips = [];
        if (filter_var($host, FILTER_VALIDATE_IP)) {
            $ips[] = $host;
        } else {
            $ipv4s = @gethostbynamel($host);
            if (is_array($ipv4s)) {
                $ips = array_merge($ips, $ipv4s);
            }
            $aaaaRecords = @dns_get_record($host, DNS_AAAA);
            if (is_array($aaaaRecords)) {
                foreach ($aaaaRecords as $record) {
                    if (!empty($record['ipv6'])) {
                        $ips[] = $record['ipv6'];
                    }
                }
            }
        }

        if (empty($ips)) {
            throw new \InvalidArgumentException('Unable to resolve external URL host.');
        }

        foreach ($ips as $ip) {
            if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) {
                throw new \InvalidArgumentException('URL resolves to a restricted or internal network address.');
            }
        }
    }

}
