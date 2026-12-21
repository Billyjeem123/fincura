<?php

namespace App\Services;

use App\Events\UsdtSoldEvent;
use App\Helpers\UsdtLogger;
use App\Exceptions\StroUsdtException;
use App\Helpers\Utility;
use App\Jobs\ProcessSafeHavenNgnRevenueSweepJob;
use App\Jobs\ProcessStrowalletUsdRevenueSweepJob;
use App\Models\Settings;
use App\Models\TransactionLog;
use App\Models\UsdtTransaction;
use App\Models\UsdtWallet;
use App\Models\User;
use App\Models\VirtualCard;
use App\Models\Wallet;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;

class StroUsdtService
{
    protected string $baseUrl;
    protected string $apiKey;
    protected string $publicKey;
    protected string $mode;

    public function __construct()
    {
        $this->baseUrl = rtrim(config('services.strollwallet.base_url', 'https://strowallet.com/api'), '/');
        $this->apiKey = config('services.strollwallet.secret');
        $this->publicKey = config('services.strollwallet.public_key');
        $this->mode = config('services.strollwallet.mode');
    }


    public function request(string $method, string $endpoint, array $data = [], bool $useAuth = true)
    {
        $headers = [
            'accept'       => 'application/json',
            'content-type' => 'application/json',
        ];

        if ($useAuth) {
            $headers['Authorization'] = "Bearer {$this->apiKey}";
        }

        $response = Http::withHeaders($headers)
            ->timeout(30)
            ->retry(3, 200)
            ->{$method}($this->baseUrl . $endpoint, $data);

        $responseData = $response->json();

        if (!$response->successful()) {
            UsdtLogger::log('Strowallet API error', [
                'endpoint' => $endpoint,
                'status'   => $response->status(),
                'body'     => $response->body(),
                'payload'  => $data,
            ]);

            if (
                $response->status() === 400 &&
                is_array($responseData) &&
                isset($responseData['message']) &&
                str_contains(strtolower($responseData['message']), 'insufficient')
            ) {
                return [
                    'success' => false,
                    'code'    => 'SERVICE_UNAVAILABLE',
                    'message' => 'Service is unavailable, please try again later',
                ];
            }

            return [
                'success' => false,
                'code'    => 'PROVIDER_ERROR',
                'message' => 'Unable to process request at the moment',
            ];
        }

        if ($responseData === null && $response->body() !== 'null') {
            throw new StroUsdtException(
                'Invalid JSON response from Strowallet API',
                500,
                ['raw_response' => $response->body()]
            );
        }

        return $responseData;
    }




    public function createUsdtAddress(int $userId)
    {
        $mode = $this->mode;

       # Check if the user already has a USDT wallet for the given mode
        $existingWallet = UsdtWallet::where('user_id', $userId)
            ->where('mode', $mode)
            ->first();

        if ($existingWallet) {
            return [
                'success' => true,
                'message' => 'Wallet already exists',
                'data'    => $existingWallet->toArray(),
            ];
        }
        $userEmail =  User::where('id', $userId)->value('email');

        $webhookUrl = config('services.strollwallet.webhook_url');
        if (empty($webhookUrl)) {
            throw new StroUsdtException('Strowallet webhook URL is not configured');
        }

        $data = [
            'public_key'   => $this->publicKey,
            'webhook_url'  => $webhookUrl,
            'email'        => $userEmail,
        ];

        $response = $this->request(
            'post',
            "/generate-address/?mode={$mode}",
            $data,
            false
        );

        UsdtLogger::log("Strowallet API Raw Response", ['response' => $response]);

        $address = null;
        $network = 'TRC20';

        if (isset($response['data']['address'])) {
            $address = $response['data']['address'];
            $network = $response['data']['network'] ?? 'TRC20';
        } elseif (isset($response['data']['data']['address'])) {
            $address = $response['data']['data']['address'];
            $network = $response['data']['data']['network'] ?? 'TRC20';
        } elseif (isset($response['address'])) {
            $address = $response['address'];
            $network = $response['network'] ?? 'TRC20';
        }

        if (!$address) {
            UsdtLogger::log("No address found in Strowallet response", ['response' => $response]);
            throw new StroUsdtException('No address returned from Strowallet API');
        }

        $wallet = UsdtWallet::create(
            [
                'user_id' => $userId,
                'mode'    => $mode,
                'address' => $address,
                'network' => $network,
            ]
        );

        $response['data'] = array_merge($response['data'] ?? [], $wallet->toArray());

        return [
            'success' => true,
            'message' => 'Wallet created successfully',
            'data'    => $wallet->toArray(),
        ];
    }


    public function getUsdtHistory(int $userId): array
    {
        $mode = $this->mode;

        $wallet = UsdtWallet::where('user_id', $userId)
            ->where('mode', $mode)
            ->lockForUpdate()->first();

        if (!$wallet) {
            throw new StroUsdtException("No USDT wallet found for this user");
        }

        $transactions = UsdtTransaction::where('usdt_wallet_id', $wallet->id)
            ->orderBy('created_at', 'desc')
            ->get();

        return [
            'success' => true,
            'message' => 'History retrieved successfully',
            'data' => [
                'wallet' => $wallet,
                'transactions' => $transactions,
            ],
        ];
    }


    public function sendUsdt(string $toAddress, float $amount)
    {
        $mode = $this->mode;

        $data = [
            'to_address' => $toAddress,
            'amount' => $amount,
            'public_key' => $this->publicKey,
            'vip_key' => $mode === 'sandbox' ? 'test-vip-key' : config('services.ziropay.vip_key'),
        ];

        return $this->request(
            'post',
            "/send-usdt/?mode={$mode}",
            $data,
            true
        );
    }

    /**
     * Process webhook payload from Strowallet.
     *
     * @param array $payload
     * @return array
     */
    public function process(array $payload): array
    {
        UsdtLogger::log('Processing Strowallet Webhook:', $payload);

        if (
            ($payload['type'] ?? null) !== 'credit' ||
            ($payload['action'] ?? null) !== 'receive_usdt'
        ) {
            return [
                'success' => false,
                'message' => 'Not a credit transaction',
                'data' => []
            ];
        }

        $address = $payload['address'] ?? null;
        $amount = $payload['amount'] ?? null;

        if (!$address || !$amount) {
            return [
                'success' => false,
                'message' => 'Invalid payload: missing address or amount',
                'data' => []
            ];
        }

        $wallet = UsdtWallet::where('address', $address)->lockForUpdate()->first();

        if (!$wallet) {
            return [
                'success' => false,
                'message' => 'Wallet not found for address',
                'data' => []
            ];
        }

        $amountBefore = $wallet->balance;
        $wallet->balance = bcadd($wallet->balance, $amount, 8);
        $wallet->last_synced_at = now();
        $wallet->save();
        $amountAfter = $wallet->balance;

        $payload['amount_before'] = $amountBefore;
        $payload['amount_after'] = $amountAfter;

        UsdtTransaction::log($wallet, $payload);

        return [
            'success' => true,
            'message' => 'Wallet credited successfully',
            'data' => [
                'wallet_id' => $wallet->id,
                'new_balance' => $wallet->balance,
            ]
        ];
    }
    public function getExchangeRate(string $from, string $to): array
    {
        try {
            if ($from === 'USD' && $to === 'NGN') {

                return [
                    'success' => true,
                    'message' => "Exchange rate USD to NGN retrieved successfully",
                    'data'    => [
                        'from' => 'USD',
                        'to'   => 'NGN',
                        'rate' => Utility::getAppSellRate(),
                    ],
                ];
            }

            if ($from === 'NGN' && $to === 'USD') {

                return [
                    'success' => true,
                    'message' => "Exchange rate NGN to USD retrieved successfully",
                    'data'    => [
                        'from' => 'NGN',
                        'to'   => 'USD',
                        'rate' => Utility::getAppBuyRate(),
                    ],
                ];
            }

            return [
                'success' => false,
                'message' => "Unsupported currency pair",
                'data'    => [],
            ];

        } catch (\Exception $e) {
            UsdtLogger::log("Exchange Rate API Error", [
                'error' => $e->getMessage(),
                'from'  => $from,
                'to'    => $to,
            ]);

            return [
                'success' => false,
                'message' => 'Failed to fetch exchange rate',
                'data'    => []
            ];
        }
    }



    /**
     * Fund a virtual card using the authenticated user's USDT balance.
     * @throws \Throwable
     */
    public function fundFromUsdt(float $amount, string $idempotencyKey): array
    {
        $user = Auth::user();

        UsdtLogger::log('fundFromUsdt: started', [
            'user_id' => $user->id,
            'amount' => $amount,
            'idempotency_key' => $idempotencyKey,
        ]);

        return Utility::executeWithWalletLock(function () use ($user, $amount) {
            return DB::transaction(function () use ($user, $amount) {
                $usdtWallet = UsdtWallet::where('user_id', $user->id)->lockForUpdate()->first();
                $card       = VirtualCard::where('user_id', $user->id)->lockForUpdate()->first();

                if (!$usdtWallet || !$card) {
                    UsdtLogger::log('fundFromUsdt: wallet or card not found', [
                        'user_id' => $user->id,
                        'usdt_wallet_found' => (bool) $usdtWallet,
                        'card_found' => (bool) $card,
                    ]);
                    throw new StroUsdtException('USDT wallet or Virtual Card not found for user.');
                }

                $debitResult = UsdtWallet::debit($usdtWallet->user_id, $amount);

                UsdtLogger::log('fundFromUsdt: USDT debited', [
                    'user_id' => $user->id,
                    'usdt_wallet_id' => $usdtWallet->id,
                    'amount' => $amount,
                    'balance_before' => $debitResult['before'],
                    'balance_after' => $debitResult['after'],
                ]);

                $cardBalanceBefore = $card->balance;
                $usdtBalanceBefore = $debitResult['before'];
                $usdtBalanceAfter = $debitResult['after'];

                $card->balance = bcadd($card->balance, $amount, 8);
                $card->save();

                UsdtLogger::log('fundFromUsdt: virtual card credited', [
                    'user_id' => $user->id,
                    'card_id' => $card->id,
                    'amount' => $amount,
                    'balance_before' => $cardBalanceBefore,
                    'balance_after' => $card->balance,
                ]);

                UsdtTransaction::logTransaction(
                    $usdtWallet->id,
                    [
                        'type'        => 'debit',
                        'action'      => 'fund_virtual_card',
                        'amount'      => $amount,
                        'amount_before' => $usdtBalanceBefore,
                        'amount_after' => $usdtBalanceAfter,
                        'description' => "Funded virtual card #{$card->id} with {$amount} USDT",
                    ]
                );

                TransactionLog::create_transaction([
                    'service_type'   => 'fund_virtual_card',
                    'amount'         => $amount,
                    'amount_before'  => $cardBalanceBefore,
                    'amount_after'   => $card->balance,
                    'status'         => 'success',
                    'wallet_id'      => $card->id,
                    'provider'       => 'Strowallet',
                    'type'           => 'credit',
                    'description'    => "Funded from USDT wallet #{$usdtWallet->id}",
                ]);

                UsdtLogger::log('fundFromUsdt: completed successfully', [
                    'user_id' => $user->id,
                    'usdt_wallet_id' => $usdtWallet->id,
                    'card_id' => $card->id,
                    'funded_amount' => $amount,
                    'usdt_balance_after' => $usdtBalanceAfter,
                    'card_balance_after' => $card->balance,
                ]);

                return [
                    'success' => true,
                    'message' => 'Virtual card funded successfully',
                    'data'    => [
                        'usdt_balance'  => $usdtBalanceAfter,
                        'card_balance'  => $card->balance,
                        'funded_amount' => $amount,
                        'card_id'       => $card->id,
                    ],
                ];
            });
        }, 'fund_from_usdt', $idempotencyKey);
    }

    /**
     * Safely dispatches the revenue sweep job without throwing exceptions.
     */
    protected function safelyDispatchRevenueSweep(string $amountToDebit, User $user, TransactionLog $transaction, string $currency): void {
        $currency = strtoupper($currency);

        try {
            switch ($currency) {
                case 'NGN':
                    ProcessSafeHavenNgnRevenueSweepJob::dispatch(
                        $amountToDebit,
                        $user,
                        $transaction
                    );
                    break;

                case 'USD':
                    ProcessStrowalletUsdRevenueSweepJob::dispatch(
                        $amountToDebit,
                        $user,
                        $transaction
                    );
                    break;

                default:
                    UsdtLogger::log("Unsupported revenue sweep currency: {$currency}", [
                        'user_id'        => $user->id,
                        'transaction_id' => $transaction->id ?? null,
                        'amount'         => $amountToDebit,
                    ]);
                    break;
            }
        } catch (\Throwable $e) {
            UsdtLogger::log("Failed to dispatch {$currency} revenue sweep job: " . $e->getMessage(), [
                'user_id'        => $user->id,
                'transaction_id' => $transaction->id ?? null,
                'amount'         => $amountToDebit,
            ]);
        }
    }

}
