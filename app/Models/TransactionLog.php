<?php

namespace App\Models;

use App\Helpers\PaymentLogger;
use App\Helpers\Utility;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class TransactionLog extends Model
{
    use HasFactory;

    public const SENSITIVE_PAYLOAD_KEYS = [
        'transaction_pin',
        'pin',
        'new_pin',
        'old_pin',
        'confirm_pin',
        'card_pin',
        'password',
        'password_confirmation',
        'current_password',
        'new_password',
        'cvv',
        'cvc',
        'security_code',
        'secret',
        'secret_key',
        'private_key',
    ];

    protected static function booted(): void
    {
        static::saving(function (self $log): void {
            if (!array_key_exists('payload', $log->attributes) || $log->attributes['payload'] === null) {
                return;
            }

            $raw = $log->attributes['payload'];
            $sanitized = self::stripSensitiveData($raw);

            $log->attributes['payload'] = is_array($sanitized)
                ? json_encode($sanitized)
                : $sanitized;
        });
    }

    /**
     * Recursively strip sensitive user secrets from transaction_logs.payload
     * (arrays, JSON strings, and double-encoded JSON strings).
     * Never call this on provider_response or webhook columns.
     */
    public static function stripSensitiveData(mixed $value): mixed
    {
        if (is_array($value)) {
            $cleaned = [];
            foreach ($value as $key => $item) {
                if (is_string($key) && in_array(strtolower($key), self::SENSITIVE_PAYLOAD_KEYS, true)) {
                    continue;
                }
                $cleaned[$key] = self::stripSensitiveData($item);
            }
            return $cleaned;
        }

        if (is_string($value)) {
            $trimmed = trim($value);
            if ($trimmed === '') {
                return $value;
            }

            $decoded = json_decode($trimmed, true);
            if (json_last_error() === JSON_ERROR_NONE) {
                if (is_array($decoded)) {
                    return json_encode(self::stripSensitiveData($decoded));
                }

                // Handle double-encoded JSON string
                if (is_string($decoded)) {
                    $innerDecoded = json_decode(trim($decoded), true);
                    if (json_last_error() === JSON_ERROR_NONE && is_array($innerDecoded)) {
                        return json_encode(self::stripSensitiveData($innerDecoded));
                    }
                }
            }
        }

        return $value;
    }

    protected $fillable = [
        'user_id',
        'transaction_reference',
        'service_type',
        'amount',
        'charges',
        'amount_after',
        'payload',
        'provider_response',
        'status',
        'vtpass_transaction_id',
        'vtpass_webhook_data',
        'wallet_id',
        'provider',
        'channel',
        'type',
        'amount_before',
        'description',
        'category',
        'idempotency_key',
        'image',
        'currency',
        'fee_sweep_status',
        'fee_swept_at',
        'fee_sweep_reference',
        'fee_sweep_error',
        'fee_sweep_attempts',
        'fee_sweep_meta',
        'disbursement_status',
        'disbursement_reference',
        'disbursement_attempts',
        'disbursement_error',
        'disbursement_meta',
        'disbursed_at',
        'subsidy_status',
        'subsidy_reference',
        'subsidy_amount',
        'subsidy_error',
        'subsidy_meta',
        'subsidized_at',
    ];

    protected $casts = [
        'vtpass_webhook_data' => 'array',
        'payload' => 'array',
        'provider_response' => 'array',
         'fee_sweep_meta' => 'array',
        'disbursement_attempts' => 'integer',
        'disbursement_meta'     => 'array',
        'disbursed_at'          => 'datetime',
        'subsidy_meta'  => 'array',
        'subsidized_at' => 'datetime',
    ];


    public function user()
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public static function create_transaction($data): array
    {

        $ref = Utility::txRef("bills", "system", true);
        $transaction = TransactionLog::create([
            'user_id' => $data['user_id'] ?? auth()->id(), // Use user_id from data if available
            'transaction_reference' => $ref,
            'service_type' => $data['service_type'] ?? null,
            'amount' => self::amount($data, $data['amount']),
            'charges' => $data['charges'] ?? 0,
            'amount_before' => $data['amount_before'] ?? null,
            'amount_after' => $data['amount_after'] ?? 0,
            'payload' => ($data),
            'status' => $data['status'] ?? 'pending',
            'wallet_id' => $data['wallet_id'] ?? null,
            'provider' => $data['provider'],
            'category' => $data['category'] ?? $data['service_type'],
            'image' => request()->image,
            'idempotency_key' => $data['idempotency_key'] ?? request()->attributes->get('idempotency_key'),
            'currency' => $data['currency'] ?? 'NGN',
            'fee_sweep_status' => $data['fee_sweep_status'] ?? 'pending',
            'channel' => 'Internal',
            'type' => $data['type'],
            'description' => $data['description'] ?? null,
        ]);
        return [
            'transaction_id' => $transaction->id,
            'transaction'  => $transaction
        ];
    }

    private static function amount(array $data, float $amount): float
    {
        if (($data['vending_type'] ?? null) === 'giftcard') {
            $dollarRate =  Utility::getConversionRate();
            $amount *= $dollarRate;
            $data['amount'] = $amount; # Optional: remove if not needed here
        }

        return $amount;
    }



    public static function update_info(string $transactionId, array $data): ?TransactionLog
    {
        $providerResponse = $data['provider_response'] ?? [];

        $providerData = is_array($providerResponse)
            ? $providerResponse
            : json_decode($providerResponse, true);

        $query = TransactionLog::where('id', $transactionId)
            ->orWhere('transaction_reference', $transactionId);

        $transaction = $query->first();

        if (!$transaction) {
            return null;
        }

        if (isset($providerData['content']['transactions']['transactionId'])) {
            $data['vtpass_transaction_id'] =
                $providerData['content']['transactions']['transactionId'];
        }

        $transaction->update([
            'status' => $data['status'],
            'vtpass_transaction_id' => $data['vtpass_transaction_id']
                ?? $transaction->vtpass_transaction_id,
            'provider_response' => $providerResponse,
            'transaction_reference' => $providerData['requestId']
                ?? $transaction->transaction_reference,
            'image' => $data['image'] ?? $transaction->image,
            'response_code' => $data['response_code']
                ?? $transaction->response_code,
        ]);

        return $transaction->fresh();
    }



    public static function update_9psb_info(string $transactionId, array $data, $reference): void
    {

        # $providerData = json_decode($data['provider_response'] ?? '{}', true);
        $providerResponse = $data['provider_response'] ?? [];

        $providerData = is_array($providerResponse)
            ? $providerResponse
            : json_decode($providerResponse, true);

        TransactionLog::where('id', $transactionId)
            ->orWhere('transaction_reference', $transactionId)
            ->update([
                'status' => $data['status'],
                "provider_response" => ($providerResponse),
                'transaction_reference' => $reference,
            ]);
    }


    public function wallet()
    {

        return $this->belongsTo(Wallet::class);
    }


    /**
     * Check user limits (must be called inside a DB::transaction with wallet locked).
     *
     * @param User $user
     * @param string|float $amount
     * @param Wallet|null $lockedWallet
     * @return array{0: bool, 1: string|null, 2?: array}
     */
    public static function checkLimits(User $user, $amount, ?Wallet $lockedWallet = null): array
    {
        $amountStr = number_format((float) $amount, 2, '.', '');

        // 1. Fail-closed amount validation
        if (bccomp($amountStr, '0.00', 2) <= 0) {
            return [false, 'Transaction amount must be greater than zero.'];
        }

        // 2. Account status checks
        if (!$user->is_active || $user->is_account_restricted || $user->is_ban) {
            $reason = $user->is_ban
                ? 'Your account is currently banned.'
                : ($user->is_account_restricted ? 'Your account is currently restricted.' : 'Your account is inactive.');
            PaymentLogger::log("User ID {$user->id} account blocked: {$reason}");
            return [false, $reason];
        }

        // 3. Wallet existence & lock check
        $wallet = $lockedWallet ?? $user->wallet;
        if (!$wallet) {
            PaymentLogger::log("Wallet not found for user ID {$user->id}");
            return [false, 'Wallet not found for your account.'];
        }

        if ($wallet->status === 'locked') {
            $reason = $wallet->has_exceeded_limit
                ? 'Your account is locked due to limit breach. Please contact support or upgrade your tier.'
                : 'Your account is locked. Please contact support to resolve this issue.';
            PaymentLogger::log("User ID {$user->id} wallet locked: {$reason}");
            return [false, $reason];
        }

        // 4. Tier & live wallet balance cap check
        $tier = $user->tier;
        if (!$tier) {
            PaymentLogger::log("Tier not found for user ID {$user->id}");
            return [false, 'No tier limits found for your account.'];
        }

        $isTopTier = self::isTopTier($tier);
        $tierLabel = self::formatTierLabel($tier);

        // Tier 3 users (and any tier with wallet_balance === null) have infinite wallet balance.
        if (!$isTopTier && $tier->wallet_balance !== null) {
            $walletBalanceStr = number_format((float) $wallet->amount, 2, '.', '');
            $maxWalletBalanceStr = number_format((float) $tier->wallet_balance, 2, '.', '');

            if (bccomp($walletBalanceStr, $maxWalletBalanceStr, 2) > 0) {
                PaymentLogger::log("User ID {$user->id} exceeded {$tierLabel} wallet balance cap. Balance: ₦{$walletBalanceStr}, Max: ₦{$maxWalletBalanceStr}");

                return [
                    false,
                    "Your wallet balance (₦" . number_format((float) $walletBalanceStr, 2)
                        . ") exceeds the maximum allowed for your {$tierLabel} account (₦"
                        . number_format((float) $maxWalletBalanceStr, 2)
                        . "). Please upgrade your account tier to continue transacting.",
                    [
                        'error_code'         => 'WALLET_BALANCE_LIMIT_EXCEEDED',
                        'current_tier'       => $tier->name,
                        'wallet_balance'     => (float) $walletBalanceStr,
                        'max_wallet_balance' => (float) $maxWalletBalanceStr,
                        'upgrade_required'   => true,
                    ],
                ];
            }
        }

        // 5. New device temporary limit (most restrictive cap)
        $newDeviceLimitCheck = self::checkNewDeviceLimit($user, (float) $amountStr);
        if (!$newDeviceLimitCheck[0]) {
            return $newDeviceLimitCheck;
        }

        // 6. Daily cumulative debit limit check (using bcmath; null daily_limit = unlimited)
        if ($tier->daily_limit !== null) {
            $todayTotalStr = number_format((float) $user->sumTodayTransactionAmount(), 2, '.', '');
            $dailyLimitStr = number_format((float) $tier->daily_limit, 2, '.', '');
            $projectedTotalStr = bcadd($todayTotalStr, $amountStr, 2);

            if (bccomp($projectedTotalStr, $dailyLimitStr, 2) > 0) {
                $remainingRaw = bcsub($dailyLimitStr, $todayTotalStr, 2);
                $remainingQuota = bccomp($remainingRaw, '0.00', 2) > 0 ? $remainingRaw : '0.00';

                PaymentLogger::log("User ID {$user->id} exceeded {$tierLabel} daily limit. Attempted: ₦{$projectedTotalStr}, Max: ₦{$dailyLimitStr}");

                $actionHint = $isTopTier
                    ? 'Please try again tomorrow.'
                    : 'Please upgrade your account tier for higher daily limits.';

                return [
                    false,
                    "You have exceeded your {$tierLabel} daily transaction limit of ₦"
                        . number_format((float) $dailyLimitStr, 2)
                        . '. Your remaining daily limit is ₦'
                        . number_format((float) $remainingQuota, 2)
                        . ". {$actionHint}",
                    [
                        'error_code'            => 'DAILY_LIMIT_EXCEEDED',
                        'current_tier'          => $tier->name,
                        'amount_used_today'     => (float) $todayTotalStr,
                        'attempted_transaction' => (float) $amountStr,
                        'max_allowed'           => (float) $dailyLimitStr,
                        'remaining_quota'       => (float) $remainingQuota,
                        'upgrade_required'      => !$isTopTier,
                    ],
                ];
            }
        }

        return [true, null];
    }

    private static function isTopTier(Tier $tier): bool
    {
        return strtolower(trim((string) $tier->name)) === 'tier_3';
    }

    private static function formatTierLabel(Tier $tier): string
    {
        return ucwords(str_replace('_', ' ', trim((string) $tier->name)));
    }



    private static function checkNewDeviceLimit(User $user, float $amount): array
    {
        $policyEnabled = filter_var(Settings::get('new_device_policy_enabled', false), FILTER_VALIDATE_BOOLEAN);
        if (!$policyEnabled) {
            return [true, null];
        }

        $newDeviceLimit = number_format((float) Settings::get('new_device_limit', 10000), 2, '.', '');

       #  Get the most recent new device
        $recentDevice = $user->getRecentNewDevice();

        if (!$recentDevice) {
           #  No new device restriction applies
            return [true, null];
        }

       #  Check if restriction period has passed
        if (!$recentDevice->isUnderRestriction()) {
           #  Restriction period has passed, lift it
            $recentDevice->liftRestriction();
            return [true, null];
        }

       #  Get total NGN debit transactions since device was verified (excluding failed/reversed/non-spend rows)
        $transactionsSinceVerification = number_format((float) $user->transactions()
            ->where('created_at', '>=', $recentDevice->verified_at)
            ->where('type', 'debit')
            ->whereIn('status', ['success', 'successful', 'pending', 'processing'])
            ->where(function ($q) {
                $q->whereNull('currency')
                    ->orWhere('currency', 'NGN');
            })
            ->whereNotIn('category', [
                'external_bank_deposit',
                'admin_reversal',
                'fee_reversal',
                'initial_balance_migration',
                'charges',
            ])
            ->sum('amount'), 2, '.', '');

        $amountStr = number_format($amount, 2, '.', '');
        $totalWithCurrentTransaction = bcadd($transactionsSinceVerification, $amountStr, 2);

        if (bccomp($totalWithCurrentTransaction, $newDeviceLimit, 2) > 0) {
            PaymentLogger::log("User ID {$user->id} exceeded new device limit. Attempted: ₦{$totalWithCurrentTransaction}, Max: ₦{$newDeviceLimit}");

            return [
                false,
                "New device limit: ₦" . number_format((float) $newDeviceLimit) . " for 24hrs",#  Short message
                [
                    'error_code' => 'NEW_DEVICE_LIMIT_EXCEEDED',
                ]
            ];
        }

       #  Within limit, allow transaction
        return [true, null];
    }



    public function scopeWithStatus($query, string $status)
    {
        return $query->where('status', $status);
    }

    public function scopeCashInflow($query)
    {
        return $query->where('type', 'credit')
            ->whereIn('status', ['successful', 'success'])
            ->whereIn('category', ['deposit', 'external_bank_deposit','top_up']);
    }


    public static function totalCashInflow(): float
    {
        return static::cashInflow()->sum('amount');
    }


    public function scopeCashOutflow($query)
    {
        return $query->where('type', 'debit')
            ->whereIn('status', ['successful', 'success'])
            ->whereIn('category', [
                'external_bank_transfer',      // Withdrawals to bank
                'virtual_card_withdrawal',     // If this is off-platform withdrawal
            ]);
    }


    public static function totalCashOutflow(): float
    {
        return static::cashOutflow()->sum('amount');
    }


    public function scopeInternalPlatformCredits($query)
    {
        return $query->where('type', 'credit')
            ->where('status', 'successful')
            ->whereIn('category', ['wallet_transfer_in', 'referral', 'refund']);
    }


    public function scopeReferralCredits($query)
    {
        return $query->where('type', 'credit')
            ->where('status', 'successful')
            ->where('category', 'referral');
    }


    public static function totalReferralCredits(): float
    {
        return static::referralCredits()->sum('amount');
    }

    public static function countSuccessfulBankTransfersToday(): int
    {
        return static::where('category', 'external_bank_transfer')
            ->whereIn('status', ['successful', 'success'])
            ->whereDate('created_at', now()->toDateString())
            ->count();
    }


    public static function countFailedTransferRefundsToday(): int
    {
#        Transfer Refunds (Failed Transfers Today):
        return static::where('type', 'credit')
            ->where('category', 'refund')
            ->whereIn('service_type', ['bank_transfer_failed', 'bank_transfer_reversed'])
            ->where('status', 'successful')
            ->whereDate('created_at', now()->toDateString())
            ->count();
    }


    public static function countFailedBankTransfersToday(): int
    {
        return static::whereIn('category', [
            'bank_transfer_failed',
            'bank_transfer_reversed',
        ])
            ->whereIn('status', ['failed', 'reversed'])
            ->whereDate('created_at', today())
            ->count();
    }


    public static function countSuccessfulBillTransactionsToday(): int
    {
        return static::where('provider', "vtpass")
            ->where('status', 'successful')
            ->whereDate('created_at', now()->toDateString())
            ->count();
    }


    public function paystackTransaction()
    {
        return $this->hasOne(PaystackTransaction::class, 'reference', 'transaction_reference');
    }

    public function feeTransaction()
    {
        return $this->hasOne(TransactionLog::class, 'transaction_reference', 'transaction_reference')
            ->where('category', 'charges');
    }


}
