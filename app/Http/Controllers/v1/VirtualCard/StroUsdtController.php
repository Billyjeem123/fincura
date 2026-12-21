<?php

namespace App\Http\Controllers\v1\VirtualCard;

use App\Exceptions\StroUsdtException;
use App\Helpers\Utility;
use App\Helpers\UsdtLogger;
use App\Http\Controllers\Controller;
use App\Models\EpinProvider;
use App\Models\EpinRate;
use App\Models\UsdtTransaction;
use App\Models\UsdtWallet;
use App\Services\StroUsdtService;
use App\Services\UsdtConversionService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class StroUsdtController extends Controller
{
    protected StroUsdtService $strowallet;
    private UsdtConversionService $conversionService;

    public function __construct(StroUsdtService $strowallet, UsdtConversionService $conversionService)
    {
        $this->strowallet = $strowallet;
        $this->conversionService = $conversionService;
    }


    /**
     * Generate a new USDT address for the authenticated user.
     * @param Request $request
     * @return JsonResponse
     */
    public function generateUsdtAddress(Request $request): JsonResponse
    {
        try {
            $userId = $request->user()->id;
            $addressResponse = $this->strowallet->createUsdtAddress($userId);

            UsdtLogger::log("Strowallet API Response", ['response' => $addressResponse]);

            if (!is_array($addressResponse)) {
                return Utility::outputData(false, 'Invalid response from payment provider', [], 500);
            }

            $message = $addressResponse['message'] ?? 'Address generated successfully';
            $data = $addressResponse['data'] ?? $addressResponse;
            $isSuccess = $this->isResponseSuccessful($addressResponse);

            if (!$isSuccess) {
                return Utility::outputData(false, $message, [], 400);
            }

            return Utility::outputData(true, $message, $data, 200);

        } catch (StroUsdtException $e) {
            UsdtLogger::log("StroUsdt Exception", [
                'error' => $e->getMessage(),
                'context' => $e->getContext()
            ]);
            return Utility::outputData(false, $e->getMessage(), [], $e->getCode() ?: 500);

        } catch (\Exception $e) {
            UsdtLogger::log("Error creating USDT address", ['error' => $e->getMessage()]);
            return Utility::outputData(false, 'Unable to process request, please try again later', [], 500);
        }
    }


    /**
     * Get USDT transaction history for the authenticated user.
     * @param Request $request
     * @return JsonResponse
     */
    public function getUsdtHistory(Request $request): JsonResponse
    {
        try {
            $userId = $request->user()->id;
            $historyResponse = $this->strowallet->getUsdtHistory($userId);

            $message = $historyResponse['message'] ?? 'History retrieved successfully';
            $data = $historyResponse['data'] ?? [];
            $isSuccess = $historyResponse['success'] ?? false;

            if (!$isSuccess) {
                return Utility::outputData(false, $message, [], 400);
            }

            return Utility::outputData(true, $message, $data, 200);

        } catch (StroUsdtException $e) {
            UsdtLogger::log("StroUsdt Exception", [
                'error' => $e->getMessage(),
                'context' => $e->getContext()
            ]);
            return Utility::outputData(false, $e->getMessage(), [], $e->getCode() ?: 500);

        } catch (\Exception $e) {
            UsdtLogger::log("Error fetching USDT history", ['error' => $e->getMessage()]);
            return Utility::outputData(false, 'Unable to fetch USDT history, please try again later', [], 500);
        }
    }

    /**
     * Send USDT to a specified address with idempotency protection.
     */
    public function sendUsdt(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'to_address' => 'required|string',
            'amount'     => 'required|numeric|min:0.0001',
        ]);

        $idempotencyKey = $request->attributes->get('idempotency_key');

        try {

            if ($idempotencyKey) {
                $existing = UsdtTransaction::where('idempotency_key', $idempotencyKey)->first();

                if ($existing) {
                    $data = $this->normalizeTransactionResponse($existing);

                    return Utility::outputData(
                        $existing->status === 'completed',
                        $existing->status === 'completed'
                            ? 'USDT sent successfully'
                            : 'USDT transaction failed',
                        $data,
                        $existing->status === 'completed' ? 200 : 400
                    );
                }
            }

            $result = Utility::executeWithWalletLock(function () use ($validated, $request, $idempotencyKey) {

                return DB::transaction(function () use ($validated, $request, $idempotencyKey) {

                    $user      = $request->user();
                    $userId    = $user->id;
                    $amount    = (float) $validated['amount'];
                    $toAddress = $validated['to_address'];

                    $transaction = null;

                    if ($idempotencyKey) {
                        $existing = UsdtTransaction::where('idempotency_key', $idempotencyKey)
                            ->lockForUpdate()
                            ->first();

                        if ($existing) {
                            return [
                                'success'     => $existing->status === 'completed',
                                'message'     => 'USDT sent successfully',
                                'data'        => $this->normalizeTransactionResponse($existing),
                                'status_code' => $existing->status === 'completed' ? 200 : 400,
                            ];
                        }
                    }

                    $debit = UsdtWallet::debit($userId, $amount);

                    $transaction = UsdtTransaction::create([
                        'usdt_wallet_id' => $debit['wallet']->id,
                        'to_address'     => $toAddress,
                        'type'           => 'debit',
                        'action'         => 'send',
                        'amount'         => $amount,
                        'amount_before'  => $debit['before'],
                        'amount_after'   => $debit['after'],
                        'status'         => 'pending',
                        'idempotency_key'=> $idempotencyKey,
                        'channel'        => 'strowallet',
                        'description'    => "USDT send to {$toAddress}",
                    ]);

                    $sendResponse = $this->strowallet->sendUsdt($toAddress, $amount);

                    if (!is_array($sendResponse)) {
                        throw new \Exception('Invalid response from payment provider');
                    }

                    $message   = $sendResponse['message'] ?? 'USDT sent successfully';
                    $data      = $sendResponse['data'] ?? $sendResponse;
                    $isSuccess = $this->isResponseSuccessful($sendResponse);

                    if ($isSuccess) {
                        $transaction->update([
                            'status'          => 'completed',
                            'response_data'   => $data,
                            'hash'            => $data['hash'] ?? $data['transaction_id'] ?? null,
                            'chain'           => $data['chain'] ?? 'TRC20',
                            'fees'            => $data['fees'] ?? 0,
                            'confirmations'   => $data['confirmations'] ?? 0,
                        ]);

                        return [
                            'success'     => true,
                            'message'     => $message,
                            'data'        => $data,
                            'status_code' => 200,
                        ];
                    }

                    $credit = UsdtWallet::credit($userId, $amount);

                    $transaction->update([
                        'status'         => 'failed',
                        'response_data'  => $data,
                        'failure_reason' => $message,
                        'amount_after'   => $credit['after'],
                    ]);

                    return [
                        'success'     => false,
                        'message'     => $message,
                        'data'        => [],
                        'status_code' => 400,
                    ];
                });

            }, 'send_usdt', $idempotencyKey);

            return Utility::outputData(
                (bool) ($result['success'] ?? false),
                (string) ($result['message'] ?? 'Unable to process USDT transaction'),
                (array) ($result['data'] ?? []),
                (int) ($result['status_code'] ?? 500)
            );

        } catch (StroUsdtException $e) {

            return Utility::outputData(
                false,
                $e->getMessage(),
                [],
                $e->getCode() ?: 500
            );

        } catch (\Throwable $e) {

            UsdtLogger::error('USDT send fatal error', [
                'error' => $e->getMessage(),
            ]);

            return Utility::outputData(
                false,
                'Unable to process USDT transaction, please try again later',
                [],
                500
            );
        }
    }

    /**
     * Normalize transaction response for backward compatibility.
     */
    private function normalizeTransactionResponse(UsdtTransaction $tx): array
    {
        return $tx->response_data ?? [
            'hash'           => $tx->hash,
            'transaction_id' => $tx->hash,
            'amount'         => $tx->amount,
            'to_address'     => $tx->to_address,
            'chain'          => $tx->chain ?? 'TRC20',
            'fees'           => $tx->fees ?? 0,
            'confirmations'  => $tx->confirmations ?? 0,
        ];
    }

    public function handle(Request $request): JsonResponse
    {
        try {
            $result = $this->strowallet->process($request->all());

            return Utility::outputData(
                $result['success'],
                $result['message'],
                $result['data'] ?? [],
                $result['success'] ? 200 : 400
            );

        } catch (StroUsdtException $e) {
            UsdtLogger::log("Handle Request Exception", [
                'error' => $e->getMessage(),
                'context' => $e->getContext()
            ]);
            return Utility::outputData(false, $e->getMessage(), [], $e->getCode() ?: 500);

        } catch (\Exception $e) {
            UsdtLogger::log("Error handling request", ['error' => $e->getMessage()]);
            return Utility::outputData(false, 'Unable to process request, please try again later', [], 500);
        }
    }


    /**
     * Get exchange rate between USDT and NGN.
     * @param Request $request
     * @return JsonResponse
     */
    public function getExchangeRate(Request $request): JsonResponse
    {
        try {
            $from = strtoupper($request->input('from', 'USD'));
            $to   = strtoupper($request->input('to', 'NGN'));

            if (!$from || !$to) {
                $payload = json_decode($request->getContent(), true);
                if (is_array($payload)) {
                    $from = strtoupper($payload['from'] ?? 'USD');
                    $to   = strtoupper($payload['to'] ?? 'NGN');
                }
            }

            $rateResponse = $this->conversionService->getExchangeRate($from, $to);

            if ($rateResponse['success'] && isset($rateResponse['data']['customer_rate'])) {
                $rateResponse['data']['rate'] = (string) $rateResponse['data']['customer_rate'];
            }

            return Utility::outputData(
                $rateResponse['success'],
                $rateResponse['message'],
                $rateResponse['data'],
                $rateResponse['success'] ? 200 : 400
            );

        } catch (\Exception $e) {
            UsdtLogger::log("Unexpected Exchange Rate Error", ['error' => $e->getMessage()]);
            return Utility::outputData(false, 'Unable to fetch exchange rate', [], 500);
        }
    }


    /**
     * Convert currency between USDT and NGN.
     * @param Request $request
     * @return JsonResponse
     */
    public function convert(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'amount'          => 'required|numeric|min:0.01',
            'direction'       => 'required|in:USDT_TO_NGN,NGN_TO_USDT',
            'transaction_pin' => 'nullable|string',
        ]);

        $user = $request->user();

        if (!empty($validated['transaction_pin']) && !password_verify($validated['transaction_pin'], (string) $user->pin)) {
            return Utility::outputData(false, 'Invalid transaction PIN', [], 403);
        }

        if ($validated['direction'] === 'NGN_TO_USDT' && !preg_match('/^\d+(\.\d{1,2})?$/', trim((string) $validated['amount']))) {
            return Utility::outputData(false, 'NGN conversion amount may have at most 2 decimal places.', [], 422);
        }

        $idempotencyKey = request()->attributes->get('idempotency_key');

        try {
            $result = $this->conversionService->convertCurrency(
                $user->id,
                $validated['amount'],
                $validated['direction'],
                $idempotencyKey
            );

            $isSuccess  = $result['success'] ?? $result['status'] ?? false;
            $message    = $result['message'] ?? ($isSuccess ? 'Conversion successful' : 'Conversion failed');
            $data       = $result['data'] ?? [];
            $statusCode = $result['status_code'] ?? ($isSuccess ? 200 : 400);

            return Utility::outputData(
                $isSuccess,
                $message,
                $data,
                $statusCode
            );

        } catch (StroUsdtException $e) {
            UsdtLogger::log("Currency Conversion Exception", [
                'error' => $e->getMessage(),
                'context' => $e->getContext()
            ]);
            // For specific, safe-to-display messages from StroUsdtException
            return Utility::outputData(false, $e->getMessage(), [], 400);

        } catch (\Exception $e) {
            UsdtLogger::log("Error converting currency", ['error' => Utility::getExceptionDetails($e)]);
            return Utility::outputData(false, 'An unexpected error occurred during conversion. Please try again later.', [], 500);
        }
    }


    /**
     * Fund virtual card from USDT balance.
     * @param Request $request
     * @return JsonResponse
     * @throws \Throwable
     */
    public function fundFromUsdt(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'amount' => 'required|numeric|min:0.01',
        ]);

        $idempotencyKey = request()->attributes->get('idempotency_key');

        try {
            $result = $this->strowallet->fundFromUsdt(
                $validated['amount'],
                $idempotencyKey
            );

            return Utility::outputData(
                $result['success'],
                $result['message'],
                $result['data'],
                $result['success'] ? 200 : 400
            );

        } catch (StroUsdtException $e) {
            UsdtLogger::log("Fund From USDT Exception", [
                'error' => $e->getMessage(),
                'context' => $e->getContext()
            ]);
            return Utility::outputData(false, $e->getMessage(), [], $e->getCode() ?: 500);

        } catch (\Exception $e) {
            UsdtLogger::log("Error funding from USDT", ['error' => $e->getMessage()]);
            return Utility::outputData(false, 'Unable to fund virtual card, please try again later', [], 500);
        }
    }

    public function buy(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'card_network' => 'required|string|in:MTN,Glo,Airtel,9mobile',
            'value'        => 'required|numeric|min:50',
            'quantity'     => 'required|integer|min:1|max:50',
            'charges'      => 'nullable|numeric|min:0',
        ]);

        $user     = $request->user();
        $network  = $validated['card_network'];
        $value    = $validated['value'];
        $quantity = $validated['quantity'];
        $charges  = $validated['charges'] ?? 0;

        $rate = EpinRate::getRate($network, $value, $quantity);

        if (!$rate) {
            return response()->json([
                'success' => false,
                'message' => "No rate configured for {$network} {$value} with quantity {$quantity}",
            ], 400);
        }

        $amountToDebit = ($rate * $quantity) + $charges;

        $trxid = (string) Str::uuid();

        # Atomically pre-debit wallet BEFORE vending E-PINs to prevent race conditions
        $walletResult = $this->strowallet->debitWalletAndCreateLog(
            $user->id,
            $amountToDebit,
            $trxid,
            $charges
        );

        if (!($walletResult['success'] ?? $walletResult['status'] ?? false)) {
            return response()->json([
                'success' => false,
                'message' => $walletResult['message'] ?? 'Insufficient wallet balance',
                'data' => $walletResult['data'] ?? [],
            ], 400);
        }

        try {
            $response = $this->strowallet->buyEpin($network, $value, $quantity);

            if (!($response['success'] ?? true) || empty($response['data']['cards'])) {
                # Refund pre-debited wallet atomically on vending failure
                \Illuminate\Support\Facades\DB::transaction(function () use ($user, $amountToDebit) {
                    $lockedWallet = \App\Models\Wallet::where('user_id', $user->id)->lockForUpdate()->first();
                    if ($lockedWallet) {
                        $lockedWallet->increment('amount', $amountToDebit);
                    }
                });

                return response()->json([
                    'success' => false,
                    'message' => $response['message'] ?? 'Epin purchase failed, please try again later',
                ], !($response['success'] ?? true) ? 503 : 400);
            }

            $trxid = $response['data']['trxid'] ?? $trxid;

            $emailSent = $this->strowallet->sendEpinEmail($user, $response['data']);

            return response()->json([
                'success' => true,
                'message' => 'Epin purchased successfully',
                'details' => [
                    'transaction_id' => $trxid,
                    'rate_per_unit'  => $rate,
                    'total_amount'   => $amountToDebit,
                    'charges'        => $charges,
                    'cards_count'    => count($response['data']['cards']),
                    'email_sent'     => $emailSent,
                    'is_sandbox'     => !($response['success'] ?? false),
                ],
                'data' => $response['data'],
            ], 200);

        } catch (\Throwable $e) {
            # Refund pre-debited wallet on unexpected exception
            \Illuminate\Support\Facades\DB::transaction(function () use ($user, $amountToDebit) {
                $lockedWallet = \App\Models\Wallet::where('user_id', $user->id)->lockForUpdate()->first();
                if ($lockedWallet) {
                    $lockedWallet->increment('amount', $amountToDebit);
                }
            });

            Log::error('Error Buying Epin', [
                'user_id' => $user->id,
                'error'   => $e->getMessage(),
                'trace'   => $e->getTraceAsString(),
            ]);

            return response()->json([
                'success' => false,
                'message' => 'Unable to buy Epin, please try again later',
            ], 500);
        }
    }



    /**
     * Get all PDF files for the authenticated user
     */
    public function getMyPdfs(Request $request): JsonResponse
    {
        $user = $request->user();

        try {
            $pdfs = $this->strowallet->getUserPdfFiles($user->id);

            return response()->json([
                'success' => true,
                'message' => count($pdfs) > 0 ? 'PDFs found' : 'No PDFs found for this user',
                'data' => $pdfs,
                'count' => count($pdfs)
            ]);

        } catch (\Throwable $e) {
            Log::error("Error getting user PDFs", [
                'user_id' => $user->id,
                'error' => $e->getMessage(),
            ]);

            return response()->json([
                'success' => false,
                'message' => 'Unable to fetch PDF files',
            ], 500);
        }
    }

    /**
     * Download PDF by filename (user must own the file)
     */
    public function downloadByFilename(Request $request, string $filename): mixed
    {
        $user = $request->user();

        try {
            if (!preg_match("/^epin_receipt_{$user->id}_(.+)\.pdf$/", $filename)) {
                return response()->json([
                    'success' => false,
                    'message' => 'File not found or access denied'
                ], 404);
            }

            $filePath = "epins/{$filename}";

            if (!Storage::exists($filePath)) {
                return response()->json([
                    'success' => false,
                    'message' => 'File not found'
                ], 404);
            }

            return Storage::download($filePath, $filename, [
                'Content-Type' => 'application/pdf'
            ]);

        } catch (\Throwable $e) {
            Log::error("Error downloading PDF by filename", [
                'user_id' => $user->id,
                'filename' => $filename,
                'error' => $e->getMessage(),
            ]);

            return response()->json([
                'success' => false,
                'message' => 'Unable to download file',
            ], 500);
        }
    }


    /**
     * Get all providers
     */
    public function getProviders(Request $request): JsonResponse
    {
        $user = $request->user();

        try {
            $providers = EpinProvider::all();

            return response()->json([
                'success' => true,
                'message' => 'Providers fetched successfully',
                'data' => $providers,
            ]);

        } catch (\Throwable $e) {
            Log::error("Error getting providers", [
                'user_id' => $user?->id,
                'error' => $e->getMessage(),
            ]);

            return response()->json([
                'success' => false,
                'message' => 'Unable to fetch providers',
            ], 500);
        }
    }


    /**
     * Determine if the API response indicates success
     */
    private function isResponseSuccessful(array $response): bool
    {
        if (isset($response['success'])) {
            return (bool)$response['success'];
        }

        if (isset($response['status'])) {
            return $response['status'] === 'success' || $response['status'] === true;
        }

        if (isset($response['error'])) {
            return !$response['error'];
        }

        return true;
    }
}
