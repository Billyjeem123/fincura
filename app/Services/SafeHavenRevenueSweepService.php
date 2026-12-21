<?php


namespace App\Services;

use App\Helpers\PaymentLogger;
use App\Models\TransactionLog;
use App\Models\User;
use InvalidArgumentException;
use RuntimeException;

class SafeHavenRevenueSweepService
{
    public function __construct(
        private readonly SafeHavenSettlementService $settlementEngine
    ) {}

    /**
     * Delegates revenue sweeps from Flights, VTPass, Giftcards,
     * and other services to the central SafeHaven settlement engine.
     *
     * The sweep amount must equal TransactionLog.amount + charges.
     *
     * @throws InvalidArgumentException
     * @throws RuntimeException
     */
    public function executeTransfer(
        float|string $fee,
        array $data,
        User $user,
        TransactionLog $transaction
    ): void {
        $normalizedFee = $this->normalizeAmount($fee);

        if (bccomp($normalizedFee, '0.00', 2) <= 0) {
            $transaction->update([
                'fee_sweep_status' => 'skipped_no_fee',
            ]);

            PaymentLogger::log(
                '[SAFEHAVEN-REVENUE-TRANSFER] Skipped zero or negative sweep amount.',
                [
                    'transaction_id' => $transaction->getKey(),
                    'user_id' => $user->id,
                    'amount' => $normalizedFee,
                ]
            );

            return;
        }

        $serviceType = strtolower(trim((string) (
            $data['service_type'] ?? $data['source']
        )));

        if ($serviceType === '') {
            throw new InvalidArgumentException(
                'A valid revenue sweep service type is required.'
            );
        }

        $source = trim((string) (
            $data['source'] ?? $serviceType
        ));

        $settlementData = [
            'transaction_id' => $transaction->getKey(),
            'service_type' => $serviceType,
            'source' => $source,
            'reference_prefix' => strtoupper(trim((string) (
                $data['reference_prefix'] ?? ''
            ))),
            'narration' => trim((string) (
                $data['narration'] ?? "Revenue Sweep - TX #{$transaction->getKey()}"
            )),
        ];

     # Pass the selected source account when the caller explicitly supplies one.
        if (!empty($data['sub_account_number'])) {
            $settlementData['sub_account_number'] = trim(
                (string) $data['sub_account_number']
            );
        }

        $result = $this->settlementEngine->settle(
            data: $settlementData,
            sweepAmount: $normalizedFee
        );

        $status = $result['status'] ?? 'failed';

        PaymentLogger::log(
            '[SAFEHAVEN-REVENUE-TRANSFER] Delegated sweep outcome.',
            [
                'transaction_id' => $transaction->getKey(),
                'user_id' => $user->id,
                'service_type' => $serviceType,
                'amount' => $normalizedFee,
                'status' => $status,
                'reference' => $result['reference'] ?? null,
            ]
        );

     # An uncertain provider outcome must not trigger another transfer.
        $acceptedStatuses = [
            'completed',
            'skipped_auto_sweep',
            'skipped_zero_amount',
            'skipped_no_fee',
            'needs_review',
            'already_completed',
        ];

        if (!in_array($status, $acceptedStatuses, true)) {
            throw new RuntimeException(
                'SafeHaven revenue sweep failed: '
                . ($result['message'] ?? 'Unknown settlement error.')
            );
        }
    }

    /**
     * Normalize a monetary amount to two decimal places without
     * silently converting invalid input to zero.
     */
    private function normalizeAmount(float|string $value): string
    {
        if (is_float($value)) {
            if (!is_finite($value)) {
                throw new InvalidArgumentException(
                    'Sweep amount must be a finite monetary value.'
                );
            }

            $value = number_format($value, 2, '.', '');
        }

        $value = trim($value);

        if (!preg_match('/^\d+(?:\.\d{1,2})?$/', $value)) {
            throw new InvalidArgumentException(
                'Invalid sweep amount. Expected a positive decimal amount with up to two decimal places.'
            );
        }

        return bcadd($value, '0', 2);
    }
}
