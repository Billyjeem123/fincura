<?php

namespace App\Console\Commands;

use App\Helpers\Utility;
use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

class MigrateOldUsers extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'app:migrate-old-users';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Migrate active users to main tables and restricted/banned users to isolated restricted tables';

    /**
     * Execute the console command.
     */
    public function handle(): void
    {
        $oldUsers = DB::connection('mysql_old')->table('users')->get();

        $activeCount = 0;
        $restrictedCount = 0;

        foreach ($oldUsers as $old) {
            $isRestricted = !empty($old->is_account_restricted);
            $isBanned = !empty($old->is_ban);

            if ($isRestricted || $isBanned) {
                // 🔒 ROUTE TO RESTRICTED USERS SCHEMA
                DB::connection('mysql')->table('restricted_users')->insert([
                    'id' => $old->id,
                    'first_name' => $old->first_name ?? '',
                    'last_name' => $old->surname ?? '',
                    'maiden' => $old->other_name ?? null,
                    'email' => $old->email,
                    'image' => $old->profile ?? null,
                    'email_verified_at' => null,
                    'password' => $old->password ?? Hash::make('default123'),
                    'phone' => $old->phone_number ?? '',
                    'pin' => $old->transaction_pin ?? '',
                    'referral_code' => User::generateUniqueReferralCode($old->first_name ?? 'User'),
                    'username' => $old->username,
                    'role' => 'user',
                    'kyc_status' => 'pending',
                    'kyc_type' => 'none',
                    'account_level' => 'tier_1',
                    'is_account_restricted' => 1,
                    'is_ban' => $isBanned ? 1 : 0,
                    'view' => $old->view ?? 1,
                    'reason_restriction' => $isBanned ? 'Banned from old app' : 'Restricted account',
                    'restriction_date' => now(),
                    'is_active' => 0,
                    'remember_token' => $old->remember_token,
                    'created_at' => $old->created_at,
                    'updated_at' => $old->updated_at,
                ]);

                DB::connection('mysql')->table('restricted_users_balances')->insert([
                    'restricted_user_id' => $old->id,
                    'amount' => $old->balance ?? 0.00,
                    'locked_amount' => 0.00,
                    'status' => 'frozen',
                    'has_exceeded_limit' => 0,
                    'created_at' => $old->created_at,
                    'updated_at' => $old->updated_at,
                ]);

                $restrictedCount++;
            } else {
                // ✅ ROUTE TO ACTIVE APP SCHEMA
                DB::connection('mysql')->table('users')->insert([
                    'id' => $old->id,
                    'first_name' => $old->first_name ?? '',
                    'last_name' => $old->surname ?? '',
                    'maiden' => $old->other_name ?? null,
                    'email' => $old->email,
                    'image' => $old->profile ?? null,
                    'email_verified_at' => null,
                    'password' => $old->password ?? Hash::make('default123'),
                    'phone' => $old->phone_number ?? '',
                    'pin' => $old->transaction_pin ?? '',
                    'referral_code' => User::generateUniqueReferralCode($old->first_name ?? 'User'),
                    'username' => $old->username,
                    'role' => 'user',
                    'kyc_status' => 'pending',
                    'kyc_type' => 'none',
                    'account_level' => 'tier_1',
                    'is_account_restricted' => 0,
                    'is_ban' => 0,
                    'view' => $old->view ?? 1,
                    'remember_token' => $old->remember_token,
                    'created_at' => $old->created_at,
                    'updated_at' => $old->updated_at,
                ]);

                $walletId = DB::connection('mysql')->table('wallets')->insertGetId([
                    'user_id' => $old->id,
                    'amount' => $old->balance ?? 0.00,
                    'status' => 'active',
                    'created_at' => $old->created_at,
                    'updated_at' => $old->updated_at,
                ]);

                if (!empty($old->account_number)) {
                    DB::connection('mysql')->table('virtual_accounts')->insert([
                        'user_id' => $old->id,
                        'wallet_id' => $walletId,
                        'account_number' => $old->account_number,
                        'account_name' => $old->account_name,
                        'bank_name' => $old->bank_name,
                        'provider' => ($old->is_nomba ?? 0) ? 'nomba' : 'paystack',
                        'created_at' => $old->created_at,
                        'updated_at' => $old->updated_at,
                    ]);
                }

                $activeCount++;
            }
        }

        $this->info("✅ User migration completed successfully!");
        $this->info("Active Users Migrated: {$activeCount}");
        $this->info("Restricted/Banned Users Isolated: {$restrictedCount}");
    }
}
