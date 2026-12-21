<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Cache;

class MigrateOldTransaction_logs extends Command
{
    protected $signature = 'app:migrate-old-transaction_logs';

    protected $description = 'Migrate old transaction logs, bifurcating active and restricted users into appropriate tables';

    public function handle(): void
    {
        $oldLogs = DB::connection('mysql_old')->table('transaction_logs')->get();
        $bar = $this->output->createProgressBar(count($oldLogs));
        $bar->start();

        // Get all valid active user IDs
        $existingUserIds = DB::connection('mysql')
            ->table('users')
            ->pluck('id')
            ->flip()
            ->toArray();

        // Get all restricted user IDs for fast lookup
        $restrictedUserIds = DB::connection('mysql')
            ->table('restricted_users')
            ->pluck('id')
            ->flip()
            ->toArray();

        $activeMigrated = 0;
        $restrictedMigrated = 0;

        foreach ($oldLogs as $old) {
            $isRestrictedUser = isset($restrictedUserIds[$old->user_id]);
            $isActiveUser = isset($existingUserIds[$old->user_id]);

            // Skip if user exists in neither table
            if (!$isActiveUser && !$isRestrictedUser) {
                $bar->advance();
                continue;
            }

            // Define type categories
            $creditTypes = ['Deposit', 'Referral Bonus', 'Top-up'];
            $debitTypes = ['Airtime', 'Betting', 'Cable TV', 'Data', 'Electricity', 'Transfer'];

            $type = 'unknown';
            if (in_array($old->type, $creditTypes)) {
                $type = 'credit';
            } elseif (in_array($old->type, $debitTypes)) {
                $type = 'debit';
            }

            $status = 'unknown';
            if (in_array(strtolower($old->status ?? ''), ['successful', 'success'])) {
                $status = 'successful';
            } elseif (in_array(strtolower($old->status ?? ''), ['failed'])) {
                $status = 'failed';
            } elseif (in_array(strtolower($old->status ?? ''), ['pending'])) {
                $status = 'pending';
            }

            $provider = null;
            if (in_array($old->type, ['Airtime', 'Cable TV', 'Data', 'Electricity'])) {
                $provider = 'vtpass';
            } elseif (in_array($old->type, ['Referral Bonus', 'Top-up'])) {
                $provider = 'system';
            } elseif (in_array($old->type, ['Transfer', 'Deposit'])) {
                $provider = 'nomba';
            } elseif (in_array($old->type, ['Betting'])) {
                $provider = 'redbiller';
            }

            $category = null;
            $serviceTypes = ['Airtime', 'Betting', 'Cable TV', 'Data', 'Electricity', 'Referral Bonus', 'Transfer', 'Deposit', 'Top-up'];

            if (in_array($old->type, $serviceTypes)) {
                $category = strtolower($old->type);

                if ($old->type === 'Referral Bonus') {
                    $category = 'referral';
                } elseif ($old->type === 'Transfer') {
                    $category = 'external_bank_transfer';
                } elseif ($old->type === 'Deposit') {
                    $category = 'external_bank_deposit';
                } elseif ($old->type === 'Cable TV') {
                    $category = 'tv';
                } elseif ($old->type === 'Betting') {
                    $category = 'betting_fund';
                } elseif ($old->type === 'Top-up') {
                    $category = 'wallet_topup';
                }
            }

            // Safe JSON decoding for payload
            $payloadData = is_array($old->data ?? null)
                ? $old->data
                : (json_decode($old->data ?? '', true) ?? []);

            $description = $old->recipient ?? null;

            $imageUrl = $payloadData['image']
                ?? $payloadData['logo']
                ?? $payloadData['biller_logo']
                ?? $payloadData['bank_logo']
                ?? null;

            switch (strtolower($old->type ?? '')) {
                case 'deposit':
                    // 🛡️ Safe resolution for authorization whether it's already an array or a string
                    $rawAuth = $payloadData['authorization'] ?? [];
                    $auth = is_array($rawAuth) ? $rawAuth : (json_decode($rawAuth, true) ?? []);

                    $senderName = $auth['sourceAccountName'] ?? $payloadData['message'] ?? 'External Bank';
                    $bankName = $auth['sourceBankName'] ?? '';
                    $description = "Deposit from {$senderName}" . ($bankName ? " ({$bankName})" : '');

                    if (!$imageUrl) {
                        $bankCode = $auth['sourceBankCode'] ?? $payloadData['bank_code'] ?? null;
                        $imageUrl = $bankCode ? $this->getBankLogoByCode($bankCode) : ($auth['bank_logo'] ?? null);
                    }
                    break;

                case 'airtime':
                    $serviceName = $payloadData['service_name'] ?? 'Airtime Recharge';
                    $phone = $payloadData['phone'] ?? '';
                    $description = trim("{$serviceName} for {$phone}");
                    break;

                case 'data':
                    $serviceName = $payloadData['service_name'] ?? 'Data Bundle';
                    $phone = $payloadData['phone'] ?? '';
                    $package = $payloadData['package'] ?? '';
                    $description = trim("{$serviceName} ({$package}) for {$phone}");
                    break;

                case 'transfer':
                    $recipientName = $payloadData['account_name'] ?? $payloadData['recipient'] ?? 'Bank Account';
                    $bank = $payloadData['bank'] ?? '';
                    $description = trim("Transfer to {$recipientName}" . ($bank ? " ({$bank})" : ''));

                    if (!$imageUrl) {
                        $bankCode = $payloadData['bank_code'] ?? $payloadData['bankCode'] ?? null;
                        $imageUrl = $bankCode ? $this->getBankLogoByCode($bankCode) : null;
                    }
                    break;

                case 'betting':
                    $company = $payloadData['betsite_company'] ?? 'Betting Wallet';
                    $betNumber = $payloadData['betting_number'] ?? '';
                    $description = trim("Funding {$company} account ({$betNumber})");
                    break;

                case 'electricity':
                    $serviceName = $payloadData['service_name'] ?? 'Electricity Bill';
                    $meter = $payloadData['metreNo'] ?? '';
                    $customer = $payloadData['customer_name'] ?? '';
                    $description = trim("{$serviceName} Meter: {$meter} ({$customer})");
                    break;

                case 'cable tv':
                    $serviceName = $payloadData['service_name'] ?? 'TV Subscription';
                    $phone = $payloadData['phone'] ?? '';
                    $description = trim("{$serviceName} subscription for {$phone}");
                    break;

                case 'top-up':
                    $bank = $payloadData['bank'] ?? 'System';
                    $description = "Wallet Top-up via {$bank}";
                    break;

                default:
                    if (empty($description)) {
                        $description = "Migrated {$old->type} transaction";
                    }
                    break;
            }

            try {
                if ($isRestrictedUser) {
                    // 🔒 INSERT INTO RESTRICTED TRANSACTION LOGS
                    DB::connection('mysql')->table('restricted_transaction_logs')->insert([
                        'id'                    => $old->id,
                        'transaction_reference' => $old->reference ?? $payloadData['reference'] ?? null,
                        'vtpass_transaction_id' => $old->transaction_id ?? null,
                        'restricted_user_id'    => $old->user_id,
                        'wallet_id'             => null,
                        'type'                  => $type,
                        'amount'                => $old->amount ?? 0.00,
                        'charges'               => 0.00,
                        'amount_before'         => $old->balance_before ?? 0.00,
                        'amount_after'          => $old->balance_after ?? 0.00,
                        'payload'               => is_string($old->data) ? $old->data : json_encode($old->data),
                        'description'           => $description,
                        'image'                 => $imageUrl,
                        'status'                => $status,
                        'provider'              => $provider ?? null,
                        'channel'               => null,
                        'category'              => $category ?? null,
                        'idempotency_key'       => null,
                        'service_type'          => $category ?? null,
                        'fee_sweep_status'      => 'skipped_no_fee',
                        'created_at'            => $old->created_at ?? now(),
                        'updated_at'            => $old->updated_at ?? now(),
                    ]);
                    $restrictedMigrated++;
                } else {
                    // ✅ INSERT INTO ACTIVE TRANSACTION LOGS
                    DB::connection('mysql')->table('transaction_logs')->insert([
                        'id'                    => $old->id,
                        'transaction_reference' => $old->reference ?? $payloadData['reference'] ?? null,
                        'vtpass_transaction_id' => $old->transaction_id ?? null,
                        'user_id'               => $old->user_id,
                        'wallet_id'             => null,
                        'type'                  => $type,
                        'amount'                => $old->amount ?? 0.00,
                        'charges'               => 0.00,
                        'amount_before'         => $old->balance_before ?? 0.00,
                        'amount_after'          => $old->balance_after ?? 0.00,
                        'payload'               => is_string($old->data) ? $old->data : json_encode($old->data),
                        'description'           => $description,
                        'image'                 => $imageUrl,
                        'status'                => $status,
                        'provider'              => $provider ?? null,
                        'channel'               => null,
                        'category'              => $category ?? null,
                        'idempotency_key'       => null,
                        'service_type'          => $category ?? null,
                        'fee_sweep_status'      => 'skipped_no_fee',
                        'created_at'            => $old->created_at ?? now(),
                        'updated_at'            => $old->updated_at ?? now(),
                    ]);
                    $activeMigrated++;
                }
            } catch (\Throwable $e) {
                $this->warn("\n⚠️ Skipped ID {$old->id}: {$e->getMessage()}");
            }

            $bar->advance();
        }

        $bar->finish();
        $this->newLine();
        $this->info("✅ Transaction logs migration completed successfully.");
        $this->info("Active Logs Migrated: {$activeMigrated}");
        $this->info("Restricted Logs Isolated: {$restrictedMigrated}");
    }

    private function getBankLogoByCode($code)
    {
        $banks = Cache::remember('banks_json', 3600, fn() => json_decode(file_get_contents(public_path('banks.json')), true) ?: []);

        foreach ($banks as $bank) {
            if (($bank['code'] ?? null) === $code) {
                return $bank['logo'];
            }
        }

        return null;
    }
}
