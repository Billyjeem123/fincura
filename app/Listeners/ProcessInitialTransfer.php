<?php

namespace App\Listeners;

use App\Events\InitialBalanceTransferTriggered;
use App\Helpers\MigrationLogger;
use App\Helpers\Utility;
use App\Models\Admin;
use App\Models\FinancialDiscrepancy;
use App\Models\MigrationRefunds;
use App\Models\Settings;
use App\Notifications\AdminBalanceMigrationFailedNotification;
use App\Services\NombaService;
use App\Services\SafeHavenSettlementService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Throwable;

class ProcessInitialTransfer
{
    public $delay = 5;

    public $tries = 3;

    public $backoff = [30, 120, 300];

    private const MIGRATION_CATEGORY = 'initial_balance_migration';

    public function handle(InitialBalanceTransferTriggered $event): void
    {
        $user = $event->user;
        $account = $event->account;

        MigrationLogger::log('MIGRATION_JOB_EVENT_RECEIVED', [
            'user_id' => $user->id,
            'account_id' => $account->id,
            'description' => 'Initial balance transfer queue job triggered for user and account.',
        ]);

        // Guard 1: Check if user has already received migration
        $user->refresh();
        if ($user->has_received_migration_transfer) {
            MigrationLogger::log('EARLY_EXIT_USER_ALREADY_MIGRATED', [
                'user_id' => $user->id,
                'description' => 'User flag has_received_migration_transfer is true. Skipping early before hitting API.',
            ]);
            return;
        }

        $baseIdempotencyKey = 'initial-balance-migration-' . $user->id . '-' . $account->id;

        // Guard 2: Block if any migration attempt is already successful, pending, or processing
        // (failed attempts ARE retryable once Nomba is funded).
        $existingActiveOrDone = DB::table('transaction_logs')
            ->where('user_id', $user->id)
            ->where('category', self::MIGRATION_CATEGORY)
            ->whereIn('status', ['successful', 'pending', 'processing'])
            ->first();
        if ($existingActiveOrDone) {
            MigrationLogger::log('EARLY_EXIT_TRANSACTION_ALREADY_ACTIVE_OR_SUCCESSFUL', [
                'user_id' => $user->id,
                'account_id' => $account->id,
                'reference' => $existingActiveOrDone->transaction_reference,
                'status' => $existingActiveOrDone->status,
                'description' => 'Found an existing successful/pending/processing migration log for this user. Skipping execution.',
            ]);
            return;
        }

        $lock = Cache::lock(
            'transfer_init_user_' . $user->id,
            300
        );

        $lock->block(10);

        try {
            $user->refresh();
            $account->refresh();

            if ($user->has_received_migration_transfer) {
                MigrationLogger::log('LOCKED_CHECK_USER_ALREADY_MIGRATED', [
                    'user_id' => $user->id,
                    'description' => 'Confirmed inside lock: User has already received migration transfer.',
                ]);
                return;
            }

            if (empty($account->account_number) || empty($account->bank_name)) {
                throw new \RuntimeException(
                    'Destination account number or bank name is missing.'
                );
            }

            $nomba = app(NombaService::class);

            /*
             * STEP 1: Resolve the destination bank code.
             */
            MigrationLogger::log('BANK_CODE_RESOLUTION_STARTED', [
                'user_id' => $user->id,
                'bank_name' => $account->bank_name,
                'description' => 'Beginning bank code resolution for destination bank.',
            ]);

            $bankCode = $this->resolveBankCode(
                $nomba,
                $account->bank_name
            );

            if (!$bankCode) {
                MigrationLogger::error('BANK_CODE_RESOLUTION_FAILED', [
                    'user_id' => $user->id,
                    'bank_name' => $account->bank_name,
                    'description' => 'Could not map bank name to a valid Nomba bank code.',
                ]);
                throw new \RuntimeException(
                    "Could not resolve bank code for: {$account->bank_name}"
                );
            }

            MigrationLogger::log('BANK_CODE_RESOLUTION_SUCCESSFUL', [
                'user_id' => $user->id,
                'bank_name' => $account->bank_name,
                'bank_code' => $bankCode,
                'description' => 'Successfully resolved bank code.',
            ]);

            /*
             * STEP 2: Verify the destination account.
             */
            MigrationLogger::log('ACCOUNT_LOOKUP_API_REQUEST_SENDING', [
                'user_id' => $user->id,
                'account_number' => $account->account_number,
                'bank_code' => $bankCode,
                'description' => 'Sending account name lookup request to Nomba provider.',
            ]);

            $lookupResponse = $nomba->makeAuthenticatedRequest(
                'POST',
                '/transfers/bank/lookup',
                [
                    'accountNumber' => $account->account_number,
                    'bankCode' => $bankCode,
                ]
            );

            $lookupBody = $lookupResponse->json() ?? [];

            MigrationLogger::log('ACCOUNT_LOOKUP_API_RESPONSE_RECEIVED', [
                'user_id' => $user->id,
                'status' => $lookupResponse->status(),
                'body' => $lookupBody,
                'description' => 'Received response from Nomba account lookup endpoint.',
            ]);

            if (
                !$lookupResponse->successful()
                || (string) ($lookupBody['code'] ?? '') !== '00'
            ) {
                MigrationLogger::error('ACCOUNT_LOOKUP_FAILED_HTTP_OR_PROVIDER', [
                    'user_id' => $user->id,
                    'http_status' => $lookupResponse->status(),
                    'response_body' => $lookupResponse->body(),
                    'description' => 'Nomba account lookup returned error status or non-00 provider code.',
                ]);
                throw new \RuntimeException(
                    'Nomba account lookup failed: ' . $lookupResponse->body()
                );
            }

            $verifiedAccountName = data_get(
                $lookupBody,
                'data.accountName'
            );

            if (empty($verifiedAccountName)) {
                MigrationLogger::error('ACCOUNT_LOOKUP_EMPTY_NAME_RETURNED', [
                    'user_id' => $user->id,
                    'description' => 'Lookup succeeded but returned an empty account name.',
                ]);
                throw new \RuntimeException(
                    'Nomba did not return a verified account name.'
                );
            }

            MigrationLogger::log('ACCOUNT_LOOKUP_VERIFIED_SUCCESSFULLY', [
                'user_id' => $user->id,
                'verified_account_name' => $verifiedAccountName,
                'description' => 'Destination bank account name successfully verified.',
            ]);

            /*
             * STEP 3: Create or retrieve the persistent migration record.
             */
            $transfer = DB::transaction(function () use (
                $user,
                $account,
                $bankCode,
                $verifiedAccountName,
                $baseIdempotencyKey
            ) {
                MigrationLogger::log('DB_TRANSACTION_BLOCK_STARTED', [
                    'user_id' => $user->id,
                    'description' => 'Starting database transaction to fetch wallet balance and create transaction logs.',
                ]);

                // Lock any existing migration attempts for this user so concurrent runs cannot race
                $existingRows = DB::table('transaction_logs')
                    ->where('user_id', $user->id)
                    ->where('category', self::MIGRATION_CATEGORY)
                    ->lockForUpdate()
                    ->get();

                $blockingRow = $existingRows->first(fn ($row) => in_array($row->status, ['successful', 'pending', 'processing'], true));

                if ($blockingRow) {
                    MigrationLogger::log('DB_TRANSACTION_EXISTING_LOG_DETECTED_INSIDE_TX', [
                        'user_id' => $user->id,
                        'reference' => $blockingRow->transaction_reference,
                        'status' => $blockingRow->status,
                        'description' => 'Found existing active/successful migration log inside database transaction block.',
                    ]);
                    return [
                        'existing' => true,
                        'transaction' => $blockingRow,
                    ];
                }

                // Generate a distinct idempotency key on retries after a prior definitive failure
                $priorAttempts = $existingRows->count();
                $idempotencyKey = $priorAttempts === 0
                    ? $baseIdempotencyKey
                    : $baseIdempotencyKey . '-retry-' . ($priorAttempts + 1);

                $wallet = $user->wallet()
                    ->lockForUpdate()
                    ->first();

                if (!$wallet) {
                    MigrationLogger::error('DB_TRANSACTION_WALLET_RECORD_NOT_FOUND', [
                        'user_id' => $user->id,
                        'description' => 'Could not find active wallet record for user.',
                    ]);
                    throw new \RuntimeException(
                        "Wallet not found for user {$user->id}."
                    );
                }

                $amount = round((float) $wallet->amount, 2);

                MigrationLogger::log('WALLET_BALANCE_SUCCESSFULLY_FETCHED', [
                    'user_id' => $user->id,
                    'balance' => $amount,
                    'description' => 'Retrieved current wallet balance for migration transfer.',
                ]);

                if ($amount <= 0) {
                    MigrationLogger::log('WALLET_BALANCE_NON_POSITIVE_SKIPPING_TRANSFER', [
                        'user_id' => $user->id,
                        'balance' => $amount,
                        'description' => 'Wallet balance is zero or negative. Skipping transfer and marking user migrated.',
                    ]);

                    DB::table('transaction_logs')->insert([
                        'idempotency_key' => $idempotencyKey,
                        'category' => self::MIGRATION_CATEGORY,
                        'user_id' => $user->id,
                        'wallet_id' => $wallet->id,
                        'provider' => 'nomba',
                        'channel' => 'bank_transfer',
                        'type' => 'debit',
                        'transaction_reference' => Utility::txRef(
                            'INITIAL-MIGRATION-SKIPPED'
                        ),
                        'amount' => 0,
                        'currency' => 'NGN',
                        'amount_before' => $amount,
                        'amount_after' => $amount,
                        'description' => 'Balance Migration',
                        'status' => 'skipped',
                        'created_at' => now(),
                        'updated_at' => now(),
                    ]);

                    DB::table('users')
                        ->where('id', $user->id)
                        ->update([
                            'has_received_migration_transfer' => true,
                            'updated_at' => now(),
                        ]);

                    return [
                        'skipped' => true,
                    ];
                }

                $extra = strtoupper(
                    preg_replace(
                        '/[^A-Za-z0-9]/',
                        '',
                        $account->account_name ?? ''
                    )
                );

                $reference = $this->generateReference($extra);

                $payload = [
                    'amount' => $amount,
                    'accountNumber' => $account->account_number,
                    'accountName' => $verifiedAccountName,
                    'bankCode' => $bankCode,
                    'merchantTxRef' => $reference,
                    'senderName' => 'Billvault',
                    'narration' => 'Balance Migration',
                ];

                $now = now();

                $transactionLogId = DB::table('transaction_logs')
                    ->insertGetId([
                        'idempotency_key' => $idempotencyKey,
                        'category' => self::MIGRATION_CATEGORY,
                        'user_id' => $user->id,
                        'wallet_id' => $wallet->id,
                        'provider' => 'nomba',
                        'channel' => 'bank_transfer',
                        'type' => 'debit',
                        'transaction_reference' => $reference,
                        'amount' => $amount,
                        'currency' => 'NGN',
                        'charges' => 0,
                        'amount_before' => $amount,
                        'amount_after' => $amount,
                        'payload' => json_encode($payload),
                        'description' => 'Balance Migration',
                        'status' => 'pending',
                        'created_at' => $now,
                        'updated_at' => $now,
                    ]);

                DB::table('nomba_transactions')->insert([
                    'transaction_id' => $reference,
                    'reference' => $reference,
                    'merchant_tx_ref' => $reference,
                    'amount' => $amount,
                    'fee' => 0,
                    'currency' => 'NGN',
                    'channel' => 'bank_transfer',
                    'transaction_type' => 'payout',
                    'status' => 'pending',
                    'user_id' => $user->id,
                    'customer_email' => $user->email,
                    'metadata' => json_encode([
                        'transaction_log_id' => $transactionLogId,
                        'migration' => true,
                        'account_id' => $account->id,
                        'account_number' => $account->account_number,
                        'bank_code' => $bankCode,
                        'verified_account_name' => $verifiedAccountName,
                    ]),
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);

                MigrationLogger::log('DB_TRANSACTION_RECORDS_CREATED_SUCCESSFULLY', [
                    'user_id' => $user->id,
                    'reference' => $reference,
                    'amount' => $amount,
                    'description' => 'Inserted pending transaction log and Nomba transaction records.',
                ]);

                return [
                    'existing' => false,
                    'reference' => $reference,
                    'amount' => $amount,
                    'payload' => $payload,
                ];
            });

            if (!empty($transfer['skipped'])) {
                MigrationLogger::log('MIGRATION_FLOW_SKIPPED_DUE_TO_BALANCE', [
                    'user_id' => $user->id,
                    'description' => 'Job execution finished because wallet balance was non-positive.',
                ]);
                return;
            }

            if (!empty($transfer['existing'])) {
                $existing = $transfer['transaction'];

                if ($existing->status === 'successful') {
                    DB::table('users')
                        ->where('id', $user->id)
                        ->update([
                            'has_received_migration_transfer' => true,
                            'updated_at' => now(),
                        ]);

                    MigrationLogger::log('EXISTING_TRANSACTION_ALREADY_SUCCESSFUL_USER_MARKED', [
                        'user_id' => $user->id,
                        'description' => 'Existing transaction was already successful. Marked user as migrated.',
                    ]);
                    return;
                }

                MigrationLogger::log(
                    'EXISTING_TRANSACTION_PENDING_NOT_RESUBMITTING',
                    [
                        'user_id' => $user->id,
                        'reference' => $existing->transaction_reference,
                        'status' => $existing->status,
                        'description' => 'Existing transaction is pending/in-progress. Not resubmitting request to provider.',
                    ]
                );
                return;
            }

            /*
             * STEP 5: Submit to Nomba OUTSIDE the database transaction.
             */
            MigrationLogger::log('NOMBA_TRANSFER_API_REQUEST_SENDING', [
                'user_id' => $user->id,
                'reference' => $transfer['reference'],
                'amount' => $transfer['amount'],
                'account_number' => $account->account_number,
                'description' => 'Dispatching payout transfer request to Nomba transfer API.',
            ]);

            try {
                $response = $nomba->makeAuthenticatedRequest(
                    'POST',
                    '/transfers/bank',
                    $transfer['payload']
                );
            } catch (Throwable $e) {
                $this->updateTransferStatus(
                    $transfer['reference'],
                    'processing',
                    [
                        'exception' => $e->getMessage(),
                        'reason' => 'ambiguous_provider_request',
                    ],
                    $transfer['amount'],
                    false
                );

                MigrationLogger::error('NOMBA_TRANSFER_REQUEST_EXCEPTION_AMBIGUOUS', [
                    'user_id' => $user->id,
                    'reference' => $transfer['reference'],
                    'error' => $e->getMessage(),
                    'description' => 'Exception thrown while calling Nomba transfer API. Marked transaction as processing.',
                ]);
                return;
            }

            $responseBody = $response->json() ?? [];
            $httpStatus = $response->status();
            $providerCode = (string) ($responseBody['code'] ?? '');

            MigrationLogger::log('NOMBA_TRANSFER_API_RESPONSE_RECEIVED', [
                'user_id' => $user->id,
                'reference' => $transfer['reference'],
                'http_status' => $httpStatus,
                'provider_code' => $providerCode,
                'body' => $responseBody,
                'description' => 'Received HTTP response from Nomba transfer payout endpoint.',
            ]);

            /*
             * STEP 6: Acceptance Rule (Set to successful and mark user migrated).
             */
            $accepted = in_array($httpStatus, [200, 201], true)
                || in_array($providerCode, ['00', '200', '201'], true);

            if ($accepted) {
                $this->updateTransferStatus(
                    $transfer['reference'],
                    'successful',
                    $responseBody,
                    $transfer['amount'],
                    true // 💡 FIXED: Mark user as successfully migrated!
                );

                // Clear cached SafeHaven balance snapshot so the user can spend immediately
                SafeHavenSettlementService::invalidateAccountSnapshotForUser($user);

                MigrationLogger::log('MIGRATION_TRANSFER_SUCCESSFUL_COMPLETED', [
                    'user_id' => $user->id,
                    'amount' => $transfer['amount'],
                    'reference' => $transfer['reference'],
                    'description' => 'Transfer accepted by provider as successful. User migration flag updated to true.',
                ]);
                return;
            }

            /*
             * STEP 7: Handle definitive rejection & log into MigrationRefunds + alert admins.
             */
            $definitiveRejection = in_array($httpStatus, [400, 422], true);
            $status = $definitiveRejection ? 'failed' : 'processing';

            $this->updateTransferStatus(
                $transfer['reference'],
                $status,
                $responseBody,
                $transfer['amount'],
                false
            );

            if ($status === 'failed') {
                $this->notifyAdminsOfMigrationFailure(
                    $user,
                    (string) $account->account_number,
                    number_format((float) $transfer['amount'], 2, '.', ''),
                    $transfer['reference'],
                    $responseBody
                );
            }

            MigrationLogger::error('NOMBA_TRANSFER_REJECTED_OR_PROCESSING', [
                'user_id' => $user->id,
                'reference' => $transfer['reference'],
                'http_status' => $httpStatus,
                'provider_code' => $providerCode,
                'recorded_status' => $status,
                'description' => 'Transfer was not accepted as immediately successful. Recorded status accordingly.',
            ]);
        } finally {
            $lock->release();
            MigrationLogger::log('JOB_EXECUTION_LOCK_RELEASED', [
                'user_id' => $user->id,
                'description' => 'Redis cache lock successfully released for user.',
            ]);
        }
    }

    /**
     * Update transaction records and log failed migrations into MigrationRefunds.
     */
    private function updateTransferStatus(
        string $reference,
        string $status,
        array $providerResponse,
        float $amount,
        bool $markUserMigrated = false
    ): void {
        MigrationLogger::log('UPDATE_TRANSFER_STATUS_METHOD_STARTED', [
            'reference' => $reference,
            'status' => $status,
            'mark_user_migrated' => $markUserMigrated,
            'description' => 'Beginning database status update for transfer reference.',
        ]);

        DB::transaction(function () use (
            $reference,
            $status,
            $providerResponse,
            $amount,
            $markUserMigrated
        ) {
            $transaction = DB::table('transaction_logs')
                ->where('transaction_reference', $reference)
                ->lockForUpdate()
                ->first();

            if (!$transaction) {
                MigrationLogger::error('UPDATE_TRANSFER_TRANSACTION_RECORD_NOT_FOUND', [
                    'reference' => $reference,
                    'description' => 'Could not find transaction log record during status update.',
                ]);
                throw new \RuntimeException(
                    "Migration transaction not found: {$reference}"
                );
            }

            if ($transaction->status === 'successful') {
                MigrationLogger::log('UPDATE_TRANSFER_ALREADY_MARKED_SUCCESSFUL', [
                    'reference' => $reference,
                    'description' => 'Transaction was already marked successful in database. Skipping duplicate update.',
                ]);
                return;
            }

            $now = now();

            DB::table('transaction_logs')
                ->where('id', $transaction->id)
                ->update([
                    'status' => $status,
                    'provider_response' => json_encode($providerResponse),
                    'updated_at' => $now,
                ]);

            $nombaUpdate = [
                'status' => $status,
                'metadata' => json_encode([
                    'transaction_log_id' => $transaction->id,
                    'provider_response' => $providerResponse,
                ]),
                'updated_at' => $now,
            ];

            $orderId = data_get($providerResponse, 'data.id');

            if ($orderId) {
                $nombaUpdate['order_id'] = (string) $orderId;
            }

            if ($status === 'successful') {
                $nombaUpdate['paid_at'] = $now;
            }

            DB::table('nomba_transactions')
                ->where('transaction_id', $reference)
                ->update($nombaUpdate);

            if ($status === 'failed') {
                MigrationLogger::log('RECORDING_MIGRATION_REFUND_FAILURE_ENTRY', [
                    'reference' => $reference,
                    'description' => 'Transfer failed definitively. Recording entry in migration refunds table.',
                ]);
                MigrationRefunds::firstOrCreate(
                    ['nomba_ref' => $reference],
                    [
                        'user_id' => $transaction->user_id,
                        'amount' => $amount,
                        'status' => 'pending',
                        'raw_response' => $providerResponse,
                    ]
                );
            }

            if ($markUserMigrated) {
                MigrationLogger::log('MARKING_USER_MIGRATED_STATUS_TRUE_IN_DB', [
                    'user_id' => $transaction->user_id,
                    'description' => 'Updating users table: has_received_migration_transfer set to true.',
                ]);
                DB::table('users')
                    ->where('id', $transaction->user_id)
                    ->update([
                        'has_received_migration_transfer' => true,
                        'updated_at' => $now,
                    ]);

                // Close any pending MigrationRefunds rows and open discrepancy alerts for this user
                MigrationRefunds::where('user_id', $transaction->user_id)
                    ->where('status', 'pending')
                    ->update(['status' => 'completed']);

                FinancialDiscrepancy::where('user_id', $transaction->user_id)
                    ->where('discrepancy_type', 'balance_migration_failed')
                    ->where('status', 'open')
                    ->update([
                        'status'           => 'resolved',
                        'resolved_at'      => $now,
                        'resolution_notes' => "Auto-resolved: Balance migration completed via reference {$reference}.",
                    ]);
            }
        });

        MigrationLogger::log('UPDATE_TRANSFER_STATUS_METHOD_COMPLETED', [
            'reference' => $reference,
            'status' => $status,
            'description' => 'Successfully completed database status update transaction.',
        ]);
    }

    private function resolveBankCode(
        NombaService $nomba,
        string $bankName
    ): ?string {
        $bankName = trim($bankName);

        if ($bankName === '') {
            return null;
        }

        $overrides = [
            'Safe Haven MFB' => '090286',
        ];

        foreach ($overrides as $name => $code) {
            if (strcasecmp($name, $bankName) === 0) {
                MigrationLogger::log('BANK_CODE_RESOLVED_VIA_STATIC_OVERRIDE', [
                    'bank_name' => $bankName,
                    'bank_code' => $code,
                    'description' => 'Successfully resolved bank code using predefined static override.',
                ]);
                return $code;
            }
        }

        $banks = Cache::remember(
            'nomba_bank_codes',
            now()->addHours(24),
            function () use ($nomba) {
                MigrationLogger::log('FETCHING_NOMBA_BANKS_LIST_FROM_API', [
                    'description' => 'Cache expired or missing. Fetching fresh bank list from Nomba API endpoint.',
                ]);
                $response = $nomba->makeAuthenticatedRequest(
                    'GET',
                    '/transfers/banks'
                );

                if (!$response || !$response->successful()) {
                    MigrationLogger::error('FETCHING_NOMBA_BANKS_LIST_API_FAILED', [
                        'description' => 'Failed to retrieve bank list from Nomba API.',
                    ]);
                    throw new \RuntimeException(
                        'Unable to retrieve Nomba bank list.'
                    );
                }

                $banks = $response->json('data');

                if (!is_array($banks)) {
                    MigrationLogger::error('FETCHING_NOMBA_BANKS_INVALID_FORMAT_RECEIVED', [
                        'description' => 'Nomba API returned bank list in invalid format.',
                    ]);
                    throw new \RuntimeException(
                        'Nomba returned an invalid bank list.'
                    );
                }

                return $banks;
            }
        );

        foreach ($banks as $bank) {
            $name = trim($bank['name'] ?? '');
            $code = trim((string) ($bank['code'] ?? ''));

            if (
                $name !== ''
                && $code !== ''
                && strcasecmp($name, $bankName) === 0
            ) {
                MigrationLogger::log('BANK_CODE_RESOLVED_VIA_API_CACHED_LIST', [
                    'bank_name' => $bankName,
                    'bank_code' => $code,
                    'description' => 'Successfully matched and resolved bank code from cached Nomba bank list.',
                ]);
                return $code;
            }
        }

        MigrationLogger::error('BANK_CODE_NOT_FOUND_IN_ANY_LIST', [
            'bank_name' => $bankName,
            'description' => 'Bank name could not be found in overrides or Nomba bank list.',
        ]);

        return null;
    }

    private function generateReference(string $extra): string
    {
        return Utility::txRef(
            'bank-transfer',
            'nomba',
            false,
            $extra
        );
    }

    private function notifyAdminsOfMigrationFailure(
        $user,
        string $safeHavenAccountNumber,
        string $amount,
        string $reference,
        array $providerResponse
    ): void {
        try {
            $responseCode = (string) ($providerResponse['responseCode'] ?? $providerResponse['code'] ?? '');
            $errorReason = trim((string) (
                $providerResponse['message']
                ?? $providerResponse['description']
                ?? $providerResponse['error']
                ?? 'Provider rejected migration transfer'
            ));

            $isInsufficientFunds = $responseCode === '51'
                || stripos($errorReason, 'sufficient') !== false
                || stripos($errorReason, 'insufficient') !== false
                || stripos($errorReason, 'low balance') !== false;

            // Record/update open FinancialDiscrepancy so it is visible in the admin dashboard
            $existingDiscrepancy = FinancialDiscrepancy::where('user_id', $user->id)
                ->where('discrepancy_type', 'balance_migration_failed')
                ->where('status', 'open')
                ->first();

            if ($existingDiscrepancy) {
                $existingDiscrepancy->update([
                    'sweep_reference'        => $reference,
                    'required_amount'        => $amount,
                    'provider_error_message' => mb_substr($errorReason, 0, 500),
                    'context'                => [
                        'is_insufficient_funds' => $isInsufficientFunds,
                        'provider_response'     => $providerResponse,
                    ],
                ]);
            } else {
                FinancialDiscrepancy::create([
                    'user_id'                => $user->id,
                    'provider'               => 'nomba',
                    'discrepancy_type'       => 'balance_migration_failed',
                    'virtual_account_number' => $safeHavenAccountNumber,
                    'sweep_reference'        => $reference,
                    'local_wallet_balance'   => $amount,
                    'required_amount'        => $amount,
                    'status'                 => 'open',
                    'provider_error_message' => mb_substr($errorReason, 0, 500),
                    'context'                => [
                        'is_insufficient_funds' => $isInsufficientFunds,
                        'provider_response'     => $providerResponse,
                    ],
                ]);
            }

            // Throttle email/database alerts per user (30 mins) so scheduled retries don't spam admins
            $alertKey = "migration_fail_alert:{$user->id}";
            if (!Cache::add($alertKey, true, now()->addMinutes(30))) {
                return;
            }

            $notification = new AdminBalanceMigrationFailedNotification(
                $user,
                $safeHavenAccountNumber,
                $amount,
                $reference,
                $errorReason,
                $isInsufficientFunds
            );

            $alertEmail = trim((string) Settings::get('admin_alert_email', config('mail.admin_address', '')));
            if ($alertEmail !== '' && filter_var($alertEmail, FILTER_VALIDATE_EMAIL)) {
                Notification::route('mail', $alertEmail)->notify($notification);
            } else {
                $admins = Admin::getSuperAdmin();
                foreach ($admins as $admin) {
                    $admin->notify($notification);
                }
            }
        } catch (Throwable $e) {
            MigrationLogger::error('ADMIN_MIGRATION_ALERT_FAILED', [
                'user_id'   => $user->id ?? null,
                'reference' => $reference,
                'error'     => $e->getMessage(),
            ]);
        }
    }

    public function failed(Throwable $e): void
    {
        MigrationLogger::error('QUEUE_JOB_PERMANENTLY_FAILED', [
            'error' => $e->getMessage(),
            'trace' => $e->getTraceAsString(),
            'description' => 'Queue job exceeded maximum attempts or threw unhandled exception.',
        ]);
    }
}
