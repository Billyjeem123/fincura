<?php

namespace App\Http\Controllers\v1\Payment;

use App\Events\PushNotificationEvent;
use App\Helpers\Utility;
use App\Http\Controllers\Controller;
use App\Models\KoraPayTransaction;
use App\Models\TransactionLog;
use App\Models\Wallet;
use App\Services\KoraPayService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

class KoraPayController extends Controller
{
    public function __construct(private readonly KoraPayService $koraPayService)
    {
    }

    public function getBanks(): JsonResponse
    {
        $result = $this->koraPayService->listBanks('NG');

        return response()->json([
            'status'  => $result['status'],
            'message' => $result['message'],
            'data'    => $result['data'],
        ], $result['status'] ? 200 : 502);
    }

    public function resolveAccount(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'bank_code'      => ['required', 'string', 'max:20'],
            'account_number' => ['required', 'string', 'digits:10'],
        ]);

        $result = $this->koraPayService->resolveBankAccount(
            $validated['bank_code'],
            $validated['account_number'],
            'NGN'
        );

        return response()->json([
            'status'  => $result['status'],
            'message' => $result['message'],
            'data'    => $result['data'],
        ], $result['status'] ? 200 : 422);
    }

    public function transferToBank(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'amount'         => ['required', 'numeric', 'min:100'],
            'bank_code'      => ['required', 'string', 'max:20'],
            'account_number' => ['required', 'string', 'digits:10'],
            'account_name'   => ['nullable', 'string', 'max:150'],
            'narration'      => ['nullable', 'string', 'max:150'],
            'pin'            => ['required', 'string'],
        ]);

        $user = Auth::user();
        if (!$user || !Hash::check($validated['pin'], (string) $user->pin)) {
            return response()->json([
                'status'  => false,
                'message' => 'Invalid transaction PIN.',
            ], 403);
        }

        $amount = number_format((float) $validated['amount'], 2, '.', '');
        $reference = 'FNC-KPY-' . strtoupper(Str::ulid()->toBase32());

        // Atomic debit inside lockForUpdate()
        $debitResult = DB::transaction(function () use ($user, $amount, $reference, $validated) {
            $wallet = Wallet::where('user_id', $user->id)->lockForUpdate()->first();
            if (!$wallet) {
                return ['ok' => false, 'message' => 'Wallet not found.', 'code' => 404];
            }

            $balanceBefore = number_format((float) $wallet->amount, 2, '.', '');
            if (bccomp($balanceBefore, $amount, 2) < 0) {
                return ['ok' => false, 'message' => 'Insufficient wallet balance.', 'code' => 422];
            }

            $balanceAfter = bcsub($balanceBefore, $amount, 2);
            $wallet->amount = $balanceAfter;
            $wallet->save();

            $koraTx = KoraPayTransaction::create([
                'user_id'        => $user->id,
                'reference'      => $reference,
                'type'           => 'payout',
                'status'         => 'processing',
                'amount'         => $amount,
                'fee'            => '0.00',
                'currency'       => 'NGN',
                'account_number' => $validated['account_number'],
                'account_name'   => $validated['account_name'] ?? null,
                'bank_code'      => $validated['bank_code'],
                'narration'      => $validated['narration'] ?? 'Fincura Bank Transfer',
            ]);

            TransactionLog::create([
                'user_id'               => $user->id,
                'wallet_id'             => $wallet->id,
                'type'                  => 'debit',
                'amount'                => $amount,
                'amount_before'         => $balanceBefore,
                'amount_after'          => $balanceAfter,
                'category'              => 'external_bank_transfer',
                'service_type'          => 'external_bank_transfer',
                'provider'              => 'korapay',
                'channel'               => 'korapay_transfer',
                'status'                => 'processing',
                'idempotency_key'       => $request->header('Idempotency-Key'),
                'transaction_reference' => $reference,
                'description'           => 'Sent to ' . ($validated['account_name'] ?: $validated['account_number']),
                'currency'              => 'NGN',
            ]);

            return ['ok' => true, 'tx_id' => $koraTx->id];
        });

        if (!$debitResult['ok']) {
            return response()->json([
                'status'  => false,
                'message' => $debitResult['message'],
            ], $debitResult['code']);
        }

        // Submit payout to KoraPay outside the DB lock
        $payout = $this->koraPayService->disburseToBank([
            'reference'      => $reference,
            'amount'         => $amount,
            'currency'       => 'NGN',
            'bank_code'      => $validated['bank_code'],
            'account_number' => $validated['account_number'],
            'narration'      => $validated['narration'] ?? 'Fincura Bank Transfer',
            'customer_name'  => trim(($user->first_name ?? '') . ' ' . ($user->last_name ?? '')) ?: $user->email,
            'customer_email' => $user->email,
        ]);

        if ($payout['status']) {
            try {
                $recipient = $validated['account_name'] ?: $validated['account_number'];
                event(new PushNotificationEvent(
                    $user,
                    'Transfer Initiated',
                    "Your transfer of ₦" . number_format((float) $amount, 2) . " to {$recipient} is being processed.",
                    ['type' => 'bank_transfer', 'reference' => $reference, 'amount' => $amount]
                ));
            } catch (\Throwable $e) {
                // Never fail a submitted transfer because of a push notification error
            }

            return response()->json([
                'status'  => true,
                'message' => $payout['message'],
                'data'    => [
                    'reference' => $reference,
                    'status'    => $payout['data']['status'] ?? 'processing',
                    'amount'    => $amount,
                    'currency'  => 'NGN',
                ],
            ]);
        }

        // Only refund on a DEFINITIVE pre-initiation rejection.
        // On timeout / 5xx / ambiguous response, fail closed and leave 'processing' for reconciliation.
        if ($payout['definitive_failure']) {
            DB::transaction(function () use ($user, $amount, $reference, $payout) {
                $koraTx = KoraPayTransaction::where('reference', $reference)->lockForUpdate()->first();
                if ($koraTx && $koraTx->status === 'processing') {
                    $koraTx->status = 'failed';
                    $koraTx->metadata = ['rejection_reason' => $payout['message']];
                    $koraTx->save();

                    $originalLog = TransactionLog::where('transaction_reference', $reference)->lockForUpdate()->first();
                    if ($originalLog) {
                        $originalLog->update(['status' => 'failed']);
                    }

                    $wallet = Wallet::where('user_id', $user->id)->lockForUpdate()->first();
                    if ($wallet) {
                        $refundBefore = number_format((float) $wallet->amount, 2, '.', '');
                        $refundAfter = bcadd($refundBefore, $amount, 2);
                        $wallet->amount = $refundAfter;
                        $wallet->save();

                        TransactionLog::create([
                            'user_id'               => $user->id,
                            'wallet_id'             => $wallet->id,
                            'type'                  => 'credit',
                            'category'              => 'refund',
                            'service_type'          => 'payout_refund',
                            'image'                 => method_exists(Utility::class, 'getAppLogo') ? Utility::getAppLogo() : null,
                            'amount'                => $amount,
                            'amount_before'         => $refundBefore,
                            'amount_after'          => $refundAfter,
                            'status'                => 'successful',
                            'provider'              => 'korapay',
                            'channel'               => 'internal',
                            'currency'              => 'NGN',
                            'transaction_reference' => 'payout_refund:' . $reference,
                            'description'           => 'Payout refund',
                            'payload'               => json_encode([
                                'source'                  => 'korapay_pre_initiation_rejection',
                                'original_transaction_id' => $originalLog?->id,
                                'reason'                  => $payout['message'],
                            ]),
                        ]);
                    }
                }
            });

            return response()->json([
                'status'  => false,
                'message' => $payout['message'],
            ], 422);
        }

        return response()->json([
            'status'  => true,
            'message' => 'Transfer submitted and is currently processing.',
            'data'    => [
                'reference' => $reference,
                'status'    => 'processing',
                'amount'    => $amount,
                'currency'  => 'NGN',
            ],
        ], 202);
    }
}
